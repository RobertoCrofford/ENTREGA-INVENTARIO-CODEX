<?php

namespace App\Services\Panol;

use App\Models\Asset;
use App\Models\Panol;
use App\Models\PanolImport;
use App\Models\PanolImportRow;
use App\Models\PanolLocation;
use App\Models\PanolMaterial;
use App\Models\PanolStock;
use App\Models\PanolStockCondition;
use App\Models\PanolUnit;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

class CatalogImportService
{
    public const MAX_FILE_KB = 10_240;

    private const MAX_DATA_ROWS = 10_000;

    public function __construct(private readonly WorkbookReader $reader, private readonly AuditService $audit) {}

    public function preview(Panol $panol, UploadedFile $file, User $actor): PanolImport
    {
        Gate::forUser($actor)->authorize('panol.importar', $panol);
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx' || ! $file->isValid()) {
            throw new DomainException('Selecciona un archivo XLSX válido.');
        }
        if ($file->getSize() > self::MAX_FILE_KB * 1024) {
            throw new DomainException('El archivo supera el límite de 10 MB.');
        }

        $workbook = $this->reader->read($file->getRealPath());
        if (count($workbook['rows']) > self::MAX_DATA_ROWS) {
            throw new DomainException('El libro supera el límite de filas permitido.');
        }
        if ($workbook['rows'] === []) {
            throw new DomainException('El libro no contiene filas para revisar.');
        }

        $uuid = (string) Str::uuid();
        $safeName = $this->safeOriginalName($file->getClientOriginalName());
        $directory = 'panol/'.$panol->id.'/imports';
        $path = Storage::disk('local')->putFileAs($directory, $file, $uuid.'.xlsx');
        if (! is_string($path)) {
            throw new DomainException('No se pudo guardar el archivo en almacenamiento privado.');
        }

        try {
            return DB::transaction(function () use ($panol, $actor, $uuid, $safeName, $path, $workbook): PanolImport {
                $panol = $this->lockAuthorizedPanol($panol->id, $actor, 'panol.importar');
                $import = PanolImport::query()->create([
                    'uuid' => $uuid,
                    'panol_id' => $panol->id,
                    'archivo_nombre' => $safeName,
                    'archivo_ruta' => $path,
                    'estado' => 'needs_review',
                    'filas_total' => count($workbook['rows']),
                    'hojas_json' => $workbook['sheets'],
                    'contenido_revision' => $this->fingerprint($workbook['rows']),
                    'creado_por' => $actor->id,
                ]);

                $classified = $this->classify($panol, $workbook['rows'], []);
                $this->saveRows($import, $classified);
                $this->updateSummary($import);

                return $import->refresh();
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    public function resolve(PanolImport $import, PanolImportRow $row, string $action, User $actor, ?int $assetId = null): PanolImport
    {
        DB::transaction(function () use ($import, $row, $action, $actor, $assetId): void {
            $this->lockAuthorizedPanol($import->panol_id, $actor, 'panol.confirmar');
            $lockedImport = PanolImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            if ($lockedImport->estado === 'confirmed') {
                throw new DomainException('La importación ya fue confirmada.');
            }
            if ($lockedImport->estado === 'blocked') {
                throw new DomainException('La importación tiene incidencias bloqueantes.');
            }
            $locked = $lockedImport->rows()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $review = $locked->revision_json ?? [];
            $resolution = $review['resolution'] ?? [];

            if ($action === 'confirm_numeric_identifier') {
                if (! $this->hasReason($review, 'numeric_identifier')) {
                    throw new DomainException('Esta fila no requiere confirmar un identificador numérico.');
                }
                $locked->identificador_numerico_confirmado = true;
            } elseif ($action === 'acknowledge_repeated_serial') {
                if (! $this->hasReason($review, 'serial_repeated_with_code')) {
                    throw new DomainException('Esta fila no requiere revisar un serial repetido con código institucional.');
                }
                $resolution['serial_acknowledged'] = true;
            } elseif ($action === 'confirm_distinct_units') {
                throw new DomainException('Un serial repetido sin código no identifica una unidad. Corrige el libro y asígnale un identificador explícito.');
            } elseif ($action === 'link_asset') {
                $candidateIds = array_map('intval', $locked->activos_candidatos_json ?? []);
                if (! $assetId || ! in_array($assetId, $candidateIds, true)) {
                    throw new DomainException('Selecciona un activo entre las coincidencias encontradas.');
                }
                $existingLink = PanolUnit::query()->where('activo_institucional_id', $assetId)->first();
                if ($existingLink && ($existingLink->panol_id !== $lockedImport->panol_id || $existingLink->identidad_origen !== $locked->clave_fila)) {
                    throw new DomainException('El activo ya está vinculado y requiere una decisión de conciliación.');
                }
                if ($lockedImport->rows()->where('id', '<>', $locked->id)->where('activo_resuelto_id', $assetId)->exists()) {
                    throw new DomainException('Ese activo ya está seleccionado en otra fila de este lote.');
                }
                $locked->activo_resuelto_id = $assetId;
                $resolution['asset_decided'] = true;
            } elseif ($action === 'not_same_asset') {
                if (($locked->activos_candidatos_json ?? []) === []) {
                    throw new DomainException('Esta fila no tiene coincidencias institucionales pendientes.');
                }
                $locked->activo_resuelto_id = null;
                $resolution['asset_decided'] = true;
                $resolution['not_same_asset'] = true;
            } elseif ($action === 'approve_unit_update') {
                if (! $this->hasReason($review, 'existing_unit_change')) {
                    throw new DomainException('Esta fila no tiene cambios de unidad pendientes de aprobación.');
                }
                $unit = PanolUnit::query()->where('panol_id', $lockedImport->panol_id)
                    ->where('identidad_origen', $locked->clave_fila)->first();
                if (! $unit) {
                    throw new DomainException('La unidad cambió desde la vista previa. Vuelve a revisar el lote.');
                }
                $resolution['unit_update_approved'] = true;
                $resolution['unit_update_fingerprint'] = $this->unitStateFingerprint($unit);
            } elseif ($action === 'preserve_existing_stock') {
                if (! $this->hasReason($review, 'existing_stock_change')) {
                    throw new DomainException('Esta fila no tiene un saldo existente pendiente de decisión.');
                }
                $resolution['preserve_existing_stock'] = true;
            } else {
                throw new DomainException('La acción de revisión no es válida.');
            }

            $review['resolution'] = $resolution;
            $locked->revision_json = $review;
            $locked->save();

            if ($action === 'preserve_existing_stock' && $locked->clave_grupo !== null) {
                foreach ($lockedImport->rows()->where('clave_grupo', $locked->clave_grupo)->where('id', '<>', $locked->id)->get() as $peer) {
                    $peerReview = $peer->revision_json ?? [];
                    $peerReview['resolution']['preserve_existing_stock'] = true;
                    $peer->forceFill(['revision_json' => $peerReview])->save();
                }
            }

            $allRows = $lockedImport->rows()->get()->map(fn (PanolImportRow $candidate) => $candidate->id === $locked->id ? $locked : $candidate)->all();
            $currentData = array_map(fn (PanolImportRow $candidate) => $this->rowForClassification($candidate), $allRows);
            $classified = $this->classify($lockedImport->panol, $currentData, collect($allRows)->keyBy(fn ($candidate) => $candidate->hoja.'|'.$candidate->fila)->all());
            $this->saveRows($lockedImport, $classified);
            $this->updateSummary($lockedImport);
            $this->audit->record($actor, 'resolver', 'panol_importacion', $lockedImport->id, after: ['fila' => $locked->fila, 'accion' => $action], reason: 'Resolución manual de una fila de importación.', notify: false, panolId: $lockedImport->panol_id);
        });

        return $import->refresh();
    }

    public function confirm(PanolImport $import, User $actor): array
    {
        try {
            return DB::transaction(function () use ($import, $actor): array {
                $this->lockAuthorizedPanol($import->panol_id, $actor, 'panol.confirmar');
                $locked = PanolImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
                if ($locked->estado === 'confirmed') {
                    return ['status' => 'confirmed', 'idempotent' => true];
                }
                if ($locked->estado !== 'ready') {
                    return ['status' => $locked->estado, 'idempotent' => false];
                }

                $this->assertPrivatePath($locked);
                $workbook = $this->reader->read(Storage::disk('local')->path($locked->archivo_ruta));
                if (! hash_equals($locked->contenido_revision, $this->fingerprint($workbook['rows']))) {
                    $locked->forceFill(['estado' => 'needs_review'])->save();
                    $this->audit->record($actor, 'confirmar', 'panol_importacion', $locked->id, before: ['estado' => 'ready'], after: ['estado' => 'needs_review'], reason: 'El contenido del archivo requiere una nueva revisión.', notify: false, panolId: $locked->panol_id);

                    return ['status' => 'needs_review', 'idempotent' => false];
                }

                $existingRows = $locked->rows()->orderBy('id')->get();
                $saved = $existingRows->keyBy(fn (PanolImportRow $row) => $row->hoja.'|'.$row->fila)->all();
                $classified = $this->classify($locked->panol, $workbook['rows'], $saved);
                $before = $existingRows->map(fn (PanolImportRow $row) => $this->canonicalize([$row->hoja, $row->fila, $row->resultado, $row->revision_json, $row->activos_candidatos_json, $row->activo_resuelto_id]))->all();
                $after = array_map(fn (array $row) => $this->canonicalize([$row['sheet'], $row['row'], $row['result'], $row['review'], $row['asset_candidates'], $row['resolved_asset_id']]), $classified);

                if ($before !== $after) {
                    $this->saveRows($locked, $classified);
                    $this->updateSummary($locked);

                    return ['status' => 'needs_review', 'idempotent' => false];
                }
                if (collect($classified)->contains(fn (array $row) => $row['result'] !== 'accepted')) {
                    $locked->forceFill(['estado' => 'needs_review'])->save();

                    return ['status' => 'needs_review', 'idempotent' => false];
                }

                $groups = [];
                foreach ($classified as $source) {
                    if ($source['clave_grupo'] !== null) {
                        $groups[$source['clave_grupo']][] = $source;
                    }
                }
                foreach ($groups as $groupRows) {
                    $this->applyQuantityGroup($locked, $groupRows, $actor);
                }
                foreach ($classified as $source) {
                    if ($source['clave_grupo'] === null) {
                        $this->applyUnit($locked, $source, $actor);
                    }
                }

                $locked->forceFill([
                    'estado' => 'confirmed',
                    'confirmado_por' => $actor->id,
                    'confirmado_at' => now(),
                ])->save();

                $this->audit->record($actor, 'confirmar', 'panol_importacion', $locked->id, before: ['estado' => 'ready'], after: ['estado' => 'confirmed', 'filas' => count($classified)], reason: 'Importación de catálogo confirmada.', notify: false, panolId: $locked->panol_id);

                return ['status' => 'confirmed', 'idempotent' => false];
            }, attempts: 3);
        } catch (QueryException $exception) {
            $message = mb_strtolower($exception->getMessage());
            $assetConstraint = str_contains($message, 'panol_unidades.activo_institucional_id') || str_contains($message, 'panol_unidades_activo_institucional_id_unique');
            $codeConstraint = str_contains($message, 'panol_unidades.codigo_instituto_canonico') || str_contains($message, 'panol_unidades_codigo_instituto_canonico_unique');
            if (! $assetConstraint && ! $codeConstraint) {
                throw $exception;
            }

            DB::transaction(function () use ($import, $actor, $assetConstraint, $codeConstraint): void {
                $this->lockAuthorizedPanol($import->panol_id, $actor, 'panol.confirmar');
                $locked = PanolImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
                if ($locked->estado === 'confirmed') {
                    return;
                }
                if ($assetConstraint) {
                    foreach ($locked->rows()->whereNotNull('activo_resuelto_id')->get() as $row) {
                        $review = $row->revision_json ?? [];
                        $review['reasons'] = array_values(array_unique([...(array) ($review['reasons'] ?? []), 'asset_link_collision']));
                        $row->forceFill(['revision_json' => $review, 'resultado' => 'review'])->save();
                    }
                }
                if ($codeConstraint) {
                    foreach ($locked->rows()->get() as $row) {
                        $code = $this->optionalIdentifier(($row->datos_json ?? [])['Codigo Instituto'] ?? null);
                        $canonical = CatalogText::canonicalInstitutionCode($code);
                        if ($canonical === null) {
                            continue;
                        }
                        $conflict = PanolUnit::query()->where('codigo_instituto_canonico', $canonical)
                            ->where(fn ($query) => $query->where('panol_id', '<>', $locked->panol_id)->orWhere('identidad_origen', '<>', (string) $row->clave_fila))->exists();
                        if (! $conflict) {
                            continue;
                        }
                        $review = $row->revision_json ?? [];
                        $review['errors'] = array_values(array_unique([...(array) ($review['errors'] ?? []), 'duplicate_catalog_code']));
                        $row->forceFill(['revision_json' => $review, 'resultado' => 'blocked'])->save();
                    }
                }
                $this->updateSummary($locked);
                $reason = $codeConstraint ? 'Un código institucional quedó ocupado por otra operación; el lote requiere corrección.' : 'La coincidencia institucional requiere conciliación.';
                $this->audit->record($actor, 'confirmar', 'panol_importacion', $locked->id, before: ['estado' => 'ready'], after: ['estado' => $locked->estado], reason: $reason, notify: false, panolId: $locked->panol_id);
            });

            return ['status' => 'needs_review', 'idempotent' => false];
        }
    }

    private function lockAuthorizedPanol(int $panolId, User $actor, string $ability): Panol
    {
        $panol = Panol::query()->whereKey($panolId)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize($ability, $panol);

        return $panol;
    }

    private function classify(Panol $panol, array $rows, array $stored): array
    {
        $classified = [];
        $seenCodes = [];
        $serialOccurrences = [];
        $groupCounts = [];

        foreach ($rows as $source) {
            $serial = $this->optionalIdentifier($source['data']['Serial'] ?? null);
            if ($serial !== null) {
                $serialKey = $this->canonicalIdentifier($serial);
                $serialOccurrences[$serialKey] ??= [];
                $serialOccurrences[$serialKey][] = $this->canonicalIdentifier($this->optionalIdentifier($source['data']['Codigo Instituto'] ?? null));
            }
        }
        $assignedAssetRows = [];
        foreach ($rows as $source) {
            $saved = $stored[$source['sheet'].'|'.$source['row']] ?? null;
            $assetId = $saved?->activo_resuelto_id;
            if ($assetId !== null) {
                $assignedAssetRows[$assetId][] = $source['sheet'].'|'.$source['row'];
            }
        }

        foreach ($rows as $source) {
            $data = $source['data'];
            $types = $source['cell_types'] ?? [];
            $code = $this->optionalIdentifier($data['Codigo Instituto'] ?? null);
            $serial = $this->optionalIdentifier($data['Serial'] ?? null);
            $location = trim((string) ($data['Bodega'] ?? ''));
            $category = trim((string) ($data['Categoria'] ?? ''));
            $brand = trim((string) ($data['Marca'] ?? ''));
            $model = trim((string) ($data['Modelo'] ?? ''));
            $itemKey = $this->materialKey($category, $brand, $model);
            $locationKey = $this->normalizedKey($location);
            $groupKey = ($code === null && $serial === null && $location !== '' && $category !== '' && $model !== '')
                ? hash('sha256', 'stock|'.$locationKey.'|'.$itemKey)
                : null;
            if ($groupKey !== null) {
                $groupCounts[$groupKey] = ($groupCounts[$groupKey] ?? 0) + 1;
            }

            $reasons = [];
            $storedRow = $stored[$source['sheet'].'|'.$source['row']] ?? null;
            $review = $storedRow?->revision_json ?? [];
            $resolution = $review['resolution'] ?? [];
            $errors = [];
            if ($location === '') {
                $errors[] = 'missing_location';
            }
            if ($category === '' || $model === '') {
                $errors[] = 'missing_material';
            }
            if ($code !== null && ! CatalogText::hasPortableInstitutionCode($code)) {
                $errors[] = 'invalid_institutional_code';
            }
            foreach (['Bodega' => 120, 'Codigo Instituto' => 100, 'Categoria' => 120, 'Marca' => 120, 'Modelo' => 180, 'Serial' => 180, 'Estado' => 120, 'Comentario' => 10_000] as $field => $maxLength) {
                if (mb_strlen((string) ($data[$field] ?? '')) > $maxLength) {
                    $errors[] = 'field_too_long';
                }
            }
            foreach ($types as $field => $meta) {
                if (($meta['formula'] ?? false) === true) {
                    $errors[] = in_array($field, ['Codigo Instituto', 'Serial'], true) ? 'formula_identifier' : 'formula_data';
                }
                if (in_array($field, ['Codigo Instituto', 'Serial'], true)) {
                    if (($meta['precision_doubt'] ?? false) === true) {
                        $errors[] = 'precision_doubt';
                    } elseif (($meta['numeric_identifier'] ?? false) === true && ! ($storedRow?->identificador_numerico_confirmado ?? false)) {
                        $reasons[] = 'numeric_identifier';
                    }
                }
            }

            $rowKey = null;
            $canonicalCode = $this->canonicalIdentifier($code);
            if ($canonicalCode !== null && isset($seenCodes[$canonicalCode])) {
                $errors[] = 'duplicate_institution_code';
            } elseif ($canonicalCode !== null) {
                $seenCodes[$canonicalCode] = true;
            }
            $unit = $code !== null || $serial !== null;
            $rowKey = null;
            $existingUnit = null;
            $resolvedAssetId = $storedRow?->activo_resuelto_id;
            if ($unit) {
                $serialKey = $serial === null ? null : $this->canonicalIdentifier($serial);
                $sameSerialCodes = $serialKey === null ? [] : ($serialOccurrences[$serialKey] ?? []);
                $serialCollision = count($sameSerialCodes) > 1;
                $rowKey = $this->sourceIdentity($code, $serial, $serialCollision);
                if ($serialCollision) {
                    if ($code !== null) {
                        $knownIdentity = $rowKey === null ? null : PanolUnit::query()->where('panol_id', $panol->id)->where('identidad_origen', $rowKey)->first();
                        if (! $knownIdentity || $this->canonicalIdentifier($knownIdentity->serial) !== $serialKey) {
                            $reasons[] = 'serial_repeated_with_code';
                        }
                    } else {
                        $reasons[] = 'serial_collision_without_code';
                    }
                }

                $existing = $this->existingUnitConflict($panol, $code, $serial, $rowKey);
                if ($existing === 'serial' && ! in_array('serial_repeated_with_code', $reasons, true) && ! in_array('serial_collision_without_code', $reasons, true)) {
                    $reasons[] = $code !== null ? 'serial_repeated_with_code' : 'serial_collision_without_code';
                } elseif ($existing === 'code') {
                    $errors[] = 'duplicate_catalog_code';
                }

                if ($rowKey !== null) {
                    $existingUnit = PanolUnit::query()->where('panol_id', $panol->id)->where('identidad_origen', $rowKey)->first();
                }
            }

            $assetCandidates = $this->assetCandidates($code, $serial);
            $assetResolutionDone = (bool) ($resolution['asset_decided'] ?? false);
            if (! $assetResolutionDone && $resolvedAssetId === null && $existingUnit?->activo_institucional_id !== null
                && in_array((int) $existingUnit->activo_institucional_id, $assetCandidates, true)) {
                $resolvedAssetId = (int) $existingUnit->activo_institucional_id;
                $assetResolutionDone = true;
            }
            if ($resolvedAssetId !== null && ! in_array((int) $resolvedAssetId, $assetCandidates, true)) {
                $resolvedAssetId = null;
                $assetResolutionDone = false;
            }
            if ($existingUnit && $this->unitDiffers($existingUnit, $data, $code, $serial, $locationKey, $itemKey, $resolvedAssetId)) {
                $reasons[] = 'existing_unit_change';
            }
            $unitUpdateApproved = false;
            if ($existingUnit && ($resolution['unit_update_approved'] ?? false)) {
                $approvedFingerprint = $resolution['unit_update_fingerprint'] ?? null;
                $unitUpdateApproved = is_string($approvedFingerprint)
                    && hash_equals($approvedFingerprint, $this->unitStateFingerprint($existingUnit));
                $resolution['unit_update_approved'] = $unitUpdateApproved;
            }
            if ($assetCandidates !== [] && ! $assetResolutionDone) {
                $reasons[] = count($assetCandidates) === 1 ? 'institutional_match_review' : 'ambiguous_asset_match';
            }
            if ($resolvedAssetId !== null) {
                $linkedElsewhere = PanolUnit::query()->where('activo_institucional_id', $resolvedAssetId)
                    ->when($rowKey !== null, fn ($query) => $query->where('identidad_origen', '<>', $rowKey))->exists();
                $sameBatchCollision = count($assignedAssetRows[$resolvedAssetId] ?? []) > 1;
                if ($linkedElsewhere || $sameBatchCollision) {
                    $reasons[] = 'asset_link_collision';
                }
            }

            $numericConfirmed = (bool) ($storedRow?->identificador_numerico_confirmado ?? false);
            $reasons = array_values(array_unique($reasons));
            $errors = array_values(array_unique($errors));
            $unresolvedReasons = array_values(array_filter($reasons, function (string $reason) use ($resolution, $numericConfirmed, $assetResolutionDone, $unitUpdateApproved): bool {
                return match ($reason) {
                    'numeric_identifier' => ! $numericConfirmed,
                    'serial_repeated_with_code' => ! ($resolution['serial_acknowledged'] ?? false),
                    'serial_collision_without_code' => true,
                    'institutional_match_review', 'ambiguous_asset_match' => ! $assetResolutionDone,
                    'asset_link_collision' => ! ($resolution['not_same_asset'] ?? false),
                    'existing_unit_change' => ! $unitUpdateApproved,
                    'existing_stock_change' => ! ($resolution['preserve_existing_stock'] ?? false),
                    default => true,
                };
            }));

            $result = $errors !== [] ? 'blocked' : ($unresolvedReasons === [] ? 'accepted' : (in_array('ambiguous_asset_match', $unresolvedReasons, true) || in_array('serial_collision_without_code', $unresolvedReasons, true) ? 'match_pending' : 'review'));
            $classified[] = [
                'sheet' => $source['sheet'],
                'row' => $source['row'],
                'data' => $data,
                'cell_types' => $types,
                'result' => $result,
                'review' => ['reasons' => $reasons, 'errors' => $errors, 'resolution' => $resolution],
                'asset_candidates' => $assetCandidates,
                'resolved_asset_id' => $resolvedAssetId,
                'clave_fila' => $rowKey,
                'clave_grupo' => $groupKey,
                'filas_grupo' => 1,
                'numeric_confirmed' => $numericConfirmed,
                'stored_stock_id' => $storedRow?->saldo_creado_id,
                'stored_unit_id' => $storedRow?->unidad_creada_id,
                'resolution' => $resolution,
                'code' => $code,
                'serial' => $serial,
                'location_key' => $locationKey,
                'material_key' => $itemKey,
            ];
        }

        $classifiedGroups = [];
        foreach ($classified as $index => $row) {
            if ($row['clave_grupo'] !== null) {
                $classifiedGroups[$row['clave_grupo']][] = $index;
            }
        }
        foreach ($classifiedGroups as $identity => $indices) {
            $first = $classified[$indices[0]];
            $stock = PanolStock::query()->where('panol_id', $panol->id)->where('identidad_origen', $identity)->first();
            if (! $stock) {
                $storedIds = array_values(array_unique(array_filter(array_map(fn (int $index) => $classified[$index]['stored_stock_id'], $indices))));
                if (count($storedIds) === 1) {
                    $stock = PanolStock::query()->where('panol_id', $panol->id)->whereKey($storedIds[0])->first();
                }
            }
            if (! $stock) {
                continue;
            }

            $expectedConditions = [];
            $hasInUse = false;
            foreach ($indices as $index) {
                $condition = $this->nullableText($classified[$index]['data']['Estado'] ?? null);
                $conditionKey = $this->normalizedKey($condition ?? '');
                $expectedConditions[$conditionKey] = ($expectedConditions[$conditionKey] ?? 0) + 1;
                $hasInUse = $hasInUse || $this->isInUse($condition);
            }
            ksort($expectedConditions);
            $actualConditions = $stock->conditions()->get()->mapWithKeys(fn (PanolStockCondition $condition) => [$condition->condicion_clave => $condition->cantidad])->all();
            ksort($actualConditions);
            $different = $stock->cantidad !== count($indices)
                || $this->normalizedKey((string) $stock->location()->value('nombre')) !== $first['location_key']
                || $stock->material()->value('clave_normalizada') !== $first['material_key']
                || $actualConditions !== $expectedConditions
                || $stock->disponibilidad !== ($hasInUse ? 'no_disponible' : 'disponible');

            foreach ($indices as $index) {
                $classified[$index]['existing_stock_id'] = $stock->id;
                if ($different) {
                    $classified[$index]['review']['reasons'][] = 'existing_stock_change';
                    $classified[$index]['review']['reasons'] = array_values(array_unique($classified[$index]['review']['reasons']));
                    $resolution = $classified[$index]['resolution'];
                }
                $classified[$index]['result'] = $this->rowResult($classified[$index]);
            }
        }

        foreach ($classified as &$row) {
            if ($row['clave_grupo'] !== null) {
                $row['filas_grupo'] = $groupCounts[$row['clave_grupo']];
            }
        }
        unset($row);

        return $classified;
    }

    private function applyQuantityGroup(PanolImport $import, array $rows, User $actor): void
    {
        $first = $rows[0];
        $data = $first['data'];
        $panol = $import->panol;
        $existing = isset($first['existing_stock_id'])
            ? PanolStock::query()->where('panol_id', $panol->id)->whereKey($first['existing_stock_id'])->first()
            : null;
        $existing ??= PanolStock::query()->where('panol_id', $panol->id)->where('identidad_origen', $first['clave_grupo'])->first();
        if ($existing) {
            foreach ($rows as $row) {
                PanolImportRow::query()->where('importacion_id', $import->id)->where('hoja', $row['sheet'])->where('fila', $row['row'])->update(['saldo_creado_id' => $existing->id]);
            }

            return;
        }
        $location = $this->location($panol, $data['Bodega']);
        $material = $this->material($panol, $data, $actor);
        $stock = new PanolStock;
        $stock->fill([
            'material_id' => $material->id,
            'ubicacion_id' => $location->id,
            'cantidad' => count($rows),
            'disponibilidad' => collect($rows)->contains(fn (array $row) => $this->isInUse($this->nullableText($row['data']['Estado'] ?? null))) ? 'no_disponible' : 'disponible',
            'identidad_origen' => $first['clave_grupo'],
            'panol_id' => $panol->id,
            'importacion_origen_id' => $import->id,
        ])->save();

        $stock->conditions()->delete();
        $conditionCounts = [];
        foreach ($rows as $row) {
            $condition = trim((string) ($row['data']['Estado'] ?? ''));
            $key = $this->normalizedKey($condition);
            $conditionCounts[$key] ??= ['estado' => $condition !== '' ? $condition : null, 'cantidad' => 0];
            $conditionCounts[$key]['cantidad']++;
        }
        foreach ($conditionCounts as $key => $condition) {
            PanolStockCondition::query()->create([
                'saldo_id' => $stock->id,
                'condicion_clave' => $key,
                'estado_material' => $condition['estado'],
                'cantidad' => $condition['cantidad'],
            ]);
        }

        foreach ($rows as $row) {
            PanolImportRow::query()->where('importacion_id', $import->id)->where('hoja', $row['sheet'])->where('fila', $row['row'])->update(['saldo_creado_id' => $stock->id]);
        }
    }

    private function applyUnit(PanolImport $import, array $source, User $actor): void
    {
        if (! is_string($source['clave_fila']) || $source['clave_fila'] === '') {
            throw new DomainException('No se puede confirmar una unidad sin una identidad canónica resuelta.');
        }
        $data = $source['data'];
        $panol = $import->panol;
        $unit = PanolUnit::query()->where('panol_id', $panol->id)->where('identidad_origen', $source['clave_fila'])->first();
        if ($unit && ! ($source['resolution']['unit_update_approved'] ?? false)) {
            PanolImportRow::query()->where('importacion_id', $import->id)->where('hoja', $source['sheet'])->where('fila', $source['row'])->update(['unidad_creada_id' => $unit->id]);

            return;
        }
        $location = $this->location($panol, $data['Bodega']);
        $material = $this->material($panol, $data, $actor);
        $unit ??= new PanolUnit;
        $state = $this->nullableText($data['Estado'] ?? null);
        $unit->fill([
            'panol_id' => $panol->id,
            'material_id' => $material->id,
            'ubicacion_id' => $location->id,
            'activo_institucional_id' => $source['resolved_asset_id'],
            'codigo_instituto' => $unit->exists && $this->canonicalIdentifier($unit->codigo_instituto) === $this->canonicalIdentifier($source['code']) ? $unit->codigo_instituto : $source['code'],
            'serial' => $unit->exists && $this->canonicalIdentifier($unit->serial) === $this->canonicalIdentifier($source['serial']) ? $unit->serial : $source['serial'],
            'estado_material' => $this->nullableText($data['Estado'] ?? null),
            'comentario' => $this->nullableText($data['Comentario'] ?? null),
            'disponibilidad' => $this->unitAvailability($state, $source['resolved_asset_id']),
            'identidad_origen' => $source['clave_fila'],
            'importacion_origen_id' => $import->id,
        ])->save();

        PanolImportRow::query()->where('importacion_id', $import->id)->where('hoja', $source['sheet'])->where('fila', $source['row'])->update(['unidad_creada_id' => $unit->id]);
    }

    private function material(Panol $panol, array $data, User $actor): PanolMaterial
    {
        $key = $this->materialKey((string) $data['Categoria'], (string) ($data['Marca'] ?? ''), (string) $data['Modelo']);

        return PanolMaterial::query()->firstOrCreate(
            ['panol_id' => $panol->id, 'clave_normalizada' => $key],
            [
                'nombre_visible' => trim((string) $data['Categoria']),
                'categoria' => trim((string) $data['Categoria']),
                'marca' => $this->nullableText($data['Marca'] ?? null),
                'modelo' => trim((string) $data['Modelo']),
                'creado_por' => $actor->id,
            ],
        );
    }

    private function location(Panol $panol, string $name): PanolLocation
    {
        $name = trim($name);

        return PanolLocation::query()->firstOrCreate(
            ['panol_id' => $panol->id, 'clave_normalizada' => $this->normalizedKey($name)],
            ['nombre' => $name, 'activo' => true],
        );
    }

    private function existingUnitConflict(Panol $panol, ?string $code, ?string $serial, ?string $identity): ?string
    {
        $canonicalCode = CatalogText::canonicalInstitutionCode($code);
        $byCode = $canonicalCode === null ? null : PanolUnit::query()->where('codigo_instituto_canonico', $canonicalCode)->first();
        if ($byCode && ($byCode->panol_id !== $panol->id || $identity === null || $byCode->identidad_origen !== $identity)) {
            return 'code';
        }
        $bySerial = $serial === null ? null : PanolUnit::query()->where('panol_id', $panol->id)->whereRaw('LOWER(serial) = ?', [$this->canonicalIdentifier($serial)])->get();
        if ($bySerial?->isNotEmpty() && ! $bySerial->contains(fn (PanolUnit $unit) => $unit->identidad_origen === $identity)) {
            return 'serial';
        }

        return null;
    }

    private function unitDiffers(PanolUnit $unit, array $data, ?string $code, ?string $serial, string $locationKey, string $materialKey, ?int $resolvedAssetId): bool
    {
        $state = $this->nullableText($data['Estado'] ?? null);
        $expectedAvailability = $this->unitAvailability($state, $resolvedAssetId);

        return $this->canonicalIdentifier($unit->codigo_instituto) !== $this->canonicalIdentifier($code)
            || $this->canonicalIdentifier($unit->serial) !== $this->canonicalIdentifier($serial)
            || $this->normalizedKey((string) $unit->location()->value('nombre')) !== $locationKey
            || $unit->material()->value('clave_normalizada') !== $materialKey
            || $unit->estado_material !== $state
            || $unit->comentario !== $this->nullableText($data['Comentario'] ?? null)
            || (int) ($unit->activo_institucional_id ?? 0) !== (int) ($resolvedAssetId ?? 0)
            || $unit->disponibilidad !== $expectedAvailability;
    }

    private function unitStateFingerprint(PanolUnit $unit): string
    {
        $state = [
            'codigo' => $this->canonicalIdentifier($unit->codigo_instituto),
            'serial' => $this->canonicalIdentifier($unit->serial),
            'ubicacion' => $this->normalizedKey((string) $unit->location()->value('nombre')),
            'material' => $unit->material()->value('clave_normalizada'),
            'estado' => $unit->estado_material,
            'comentario' => $unit->comentario,
            'activo_institucional_id' => $unit->activo_institucional_id === null ? null : (int) $unit->activo_institucional_id,
            'disponibilidad' => $unit->disponibilidad,
        ];

        return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function isInUse(?string $condition): bool
    {
        return Str::lower(trim((string) $condition)) === 'en uso';
    }

    private function unitAvailability(?string $condition, ?int $assetId): string
    {
        return $assetId !== null || $this->isInUse($condition) ? 'no_disponible' : 'disponible';
    }

    private function canonicalIdentifier(?string $value): ?string
    {
        if ($value === null || trim($value) === '' || strtoupper(trim($value)) === 'N/A') {
            return null;
        }

        return mb_strtolower(trim($value));
    }

    private function assetCandidates(?string $code, ?string $serial): array
    {
        $ids = [];
        if ($code !== null) {
            $ids = [...$ids, ...Asset::query()->whereRaw('LOWER(activo_fijo) = ?', [$this->canonicalIdentifier($code)])->pluck('id')->map(fn ($id) => (int) $id)->all()];
        }
        if ($serial !== null) {
            $ids = [...$ids, ...Asset::query()->whereRaw('LOWER(numero_serie) = ?', [$this->canonicalIdentifier($serial)])->pluck('id')->map(fn ($id) => (int) $id)->all()];
        }

        return array_values(array_unique($ids));
    }

    private function saveRows(PanolImport $import, array $rows): void
    {
        foreach ($rows as $row) {
            PanolImportRow::query()->updateOrCreate(
                ['importacion_id' => $import->id, 'hoja' => $row['sheet'], 'fila' => $row['row']],
                [
                    'datos_json' => $row['data'],
                    'tipos_celda_json' => $row['cell_types'],
                    'revision_json' => $row['review'],
                    'resultado' => $row['result'],
                    'identificador_numerico_confirmado' => $row['numeric_confirmed'],
                    'clave_fila' => $row['clave_fila'],
                    'clave_grupo' => $row['clave_grupo'],
                    'filas_grupo' => $row['filas_grupo'],
                    'activos_candidatos_json' => $row['asset_candidates'],
                    'activo_resuelto_id' => $row['resolved_asset_id'],
                ],
            );
        }
    }

    private function updateSummary(PanolImport $import): void
    {
        $counts = $import->rows()->selectRaw('resultado, COUNT(*) as total')->groupBy('resultado')->pluck('total', 'resultado');
        $accepted = (int) ($counts['accepted'] ?? 0);
        $review = (int) ($counts['review'] ?? 0) + (int) ($counts['match_pending'] ?? 0);
        $blocked = (int) ($counts['blocked'] ?? 0);
        $status = $blocked > 0 ? 'blocked' : ($review > 0 ? 'needs_review' : 'ready');
        $import->forceFill([
            'estado' => $status,
            'filas_total' => $import->rows()->count(),
            'filas_aceptadas' => $accepted,
            'filas_revision' => $review,
            'filas_bloqueadas' => $blocked,
        ])->save();
    }

    private function rowResult(array $row): string
    {
        $review = $row['review'] ?? [];
        if (($review['errors'] ?? []) !== []) {
            return 'blocked';
        }
        $resolution = $review['resolution'] ?? [];
        $unresolved = array_filter($review['reasons'] ?? [], function (string $reason) use ($resolution, $row): bool {
            return match ($reason) {
                'numeric_identifier' => ! ($row['numeric_confirmed'] ?? false),
                'serial_repeated_with_code' => ! ($resolution['serial_acknowledged'] ?? false),
                'serial_collision_without_code' => true,
                'institutional_match_review', 'ambiguous_asset_match' => ! ($resolution['asset_decided'] ?? false),
                'asset_link_collision' => ! ($resolution['not_same_asset'] ?? false),
                'existing_unit_change' => ! ($resolution['unit_update_approved'] ?? false),
                'existing_stock_change' => ! ($resolution['preserve_existing_stock'] ?? false),
                default => true,
            };
        });

        if ($unresolved === []) {
            return 'accepted';
        }

        return in_array('ambiguous_asset_match', $unresolved, true) || in_array('serial_collision_without_code', $unresolved, true)
            ? 'match_pending'
            : 'review';
    }

    private function rowForClassification(PanolImportRow $row): array
    {
        return [
            'sheet' => $row->hoja,
            'row' => $row->fila,
            'data' => $row->datos_json,
            'cell_types' => $row->tipos_celda_json ?? [],
        ];
    }

    private function sourceIdentity(?string $code, ?string $serial, bool $serialCollision): ?string
    {
        if ($code !== null) {
            return hash('sha256', 'code|'.$this->canonicalIdentifier($code));
        }
        if ($serial !== null && ! $serialCollision) {
            return hash('sha256', 'serial|'.$this->canonicalIdentifier($serial));
        }

        return null;
    }

    private function optionalIdentifier(mixed $value): ?string
    {
        $value = (string) ($value ?? '');
        if (trim($value) === '' || strtoupper(trim($value)) === 'N/A') {
            return null;
        }

        return trim($value);
    }

    private function nullableText(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function normalizedKey(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = Str::ascii($value);

        return hash('sha256', (string) preg_replace('/\s+/', ' ', $ascii));
    }

    private function materialKey(string $category, string $brand, string $model): string
    {
        return $this->normalizedKey(json_encode([$category, $brand, $model], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function hasReason(array $review, string $reason): bool
    {
        return in_array($reason, $review['reasons'] ?? [], true);
    }

    private function safeOriginalName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);

        return mb_substr($name !== '' ? $name : 'importacion.xlsx', 0, 255);
    }

    private function fingerprint(array $rows): string
    {
        try {
            return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (JsonException $exception) {
            throw new DomainException('No se pudo verificar el contenido del libro.', previous: $exception);
        }
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    private function assertPrivatePath(PanolImport $import): void
    {
        $expectedPrefix = 'panol/'.$import->panol_id.'/imports/';
        if (! str_starts_with($import->archivo_ruta, $expectedPrefix) || ! str_ends_with($import->archivo_ruta, '.xlsx') || ! Storage::disk('local')->exists($import->archivo_ruta)) {
            throw new DomainException('No se encontró el archivo privado de la importación.');
        }
    }
}
