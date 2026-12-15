<?php

namespace App\Services\Panol;

use App\Models\Panol;
use App\Models\PanolCatalogOperation;
use App\Models\PanolMaterial;
use App\Models\PanolStock;
use App\Models\PanolStockCondition;
use App\Models\PanolUnit;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class CatalogManagementService
{
    private const MATERIAL_FIELDS = ['nombre_visible', 'categoria', 'marca', 'modelo'];

    private const UNIT_FIELDS = ['estado_material', 'comentario', 'codigo_instituto', 'serial'];

    public function __construct(private readonly AuditService $audit) {}

    public function preview(Panol $panol, User $actor, string $action, array $targets, array $changes, string $reason): PanolCatalogOperation
    {
        Gate::forUser($actor)->authorize('panol.gestionar_catalogo', $panol);
        [$action, $targets, $changes, $reason] = $this->normalizeRequest($action, $targets, $changes, $reason);

        return DB::transaction(function () use ($panol, $actor, $action, $targets, $changes, $reason): PanolCatalogOperation {
            $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('panol.gestionar_catalogo', $lockedPanol);
            $records = $this->loadTargets($lockedPanol, $targets, true);
            $this->assertCompatible($action, $targets, $changes);
            $snapshot = $this->snapshot($lockedPanol, $targets, $records);
            $blockers = $this->blockers($lockedPanol, $action, $targets, $changes, $records, $snapshot);
            $scope = $this->scope($action, $targets, $records, $changes, $snapshot, $blockers);

            return PanolCatalogOperation::query()->create([
                'uuid' => (string) Str::uuid(),
                'panol_id' => $lockedPanol->id,
                'creado_por' => $actor->id,
                'accion' => $action,
                'estado' => $blockers === [] ? 'previewed' : 'blocked',
                'motivo' => $reason,
                'objetivos_json' => $targets,
                'cambios_json' => $changes,
                'alcance_json' => $scope,
                'huella_estado' => $this->fingerprint($snapshot),
            ]);
        }, attempts: 3);
    }

    /** @return array{status:string,operation:PanolCatalogOperation,idempotent:bool} */
    public function confirm(Panol $panol, PanolCatalogOperation $operation, User $actor): array
    {
        Gate::forUser($actor)->authorize('panol.gestionar_catalogo', $panol);

        try {
            return DB::transaction(function () use ($panol, $operation, $actor): array {
                $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('panol.gestionar_catalogo', $lockedPanol);
                $lockedOperation = PanolCatalogOperation::query()->where('panol_id', $lockedPanol->id)
                    ->whereKey($operation->id)->lockForUpdate()->firstOrFail();

                if ($lockedOperation->estado === 'confirmed') {
                    return ['status' => 'confirmed', 'operation' => $lockedOperation, 'idempotent' => true];
                }
                if ($lockedOperation->estado !== 'previewed') {
                    return ['status' => $lockedOperation->estado, 'operation' => $lockedOperation, 'idempotent' => false];
                }

                $targets = $lockedOperation->objetivos_json ?? [];
                $changes = $lockedOperation->cambios_json ?? [];
                $records = $this->loadTargets($lockedPanol, $targets, true);
                $this->lockMaterials($targets, $records);
                $this->assertCompatible($lockedOperation->accion, $targets, $changes);
                $snapshot = $this->snapshot($lockedPanol, $targets, $records);
                $blockers = $this->blockers($lockedPanol, $lockedOperation->accion, $targets, $changes, $records, $snapshot);
                $scope = $this->scope($lockedOperation->accion, $targets, $records, $changes, $snapshot, $blockers);

                if (! hash_equals($lockedOperation->huella_estado, $this->fingerprint($snapshot))) {
                    $lockedOperation->forceFill(['estado' => 'needs_review', 'alcance_json' => $scope])->save();

                    return ['status' => 'needs_review', 'operation' => $lockedOperation->refresh(), 'idempotent' => false];
                }
                if ($blockers !== []) {
                    $lockedOperation->forceFill(['estado' => 'blocked', 'alcance_json' => $scope])->save();

                    return ['status' => 'blocked', 'operation' => $lockedOperation->refresh(), 'idempotent' => false];
                }

                $this->apply($lockedPanol, $lockedOperation, $actor, $targets, $changes, $records, $snapshot);
                $lockedOperation->forceFill([
                    'estado' => 'confirmed',
                    'confirmado_por' => $actor->id,
                    'confirmado_at' => now(),
                ])->save();

                return ['status' => 'confirmed', 'operation' => $lockedOperation->refresh(), 'idempotent' => false];
            }, attempts: 3);
        } catch (QueryException $exception) {
            if (! $this->isCodeCollision($exception)) {
                throw $exception;
            }

            return DB::transaction(function () use ($panol, $operation, $actor): array {
                $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('panol.gestionar_catalogo', $lockedPanol);
                $lockedOperation = PanolCatalogOperation::query()->where('panol_id', $panol->id)
                    ->whereKey($operation->id)->lockForUpdate()->firstOrFail();
                if ($lockedOperation->estado === 'confirmed') {
                    return ['status' => 'confirmed', 'operation' => $lockedOperation, 'idempotent' => true];
                }
                $scope = $lockedOperation->alcance_json ?? [];
                $scope['blockers'] = [['reason' => 'institutional_code_conflict', 'message' => 'El código institucional quedó ocupado por otra operación. Vuelve a previsualizar el cambio.']];
                $lockedOperation->forceFill(['estado' => 'needs_review', 'alcance_json' => $scope])->save();

                return ['status' => 'needs_review', 'operation' => $lockedOperation->refresh(), 'idempotent' => false];
            });
        }
    }

    private function normalizeRequest(string $action, array $targets, array $changes, string $reason): array
    {
        $action = match ($action) {
            'edit', 'rename' => $action === 'rename' ? 'renombrar' : 'editar',
            'adjust_quantity' => 'ajustar_cantidad',
            'retire' => 'dar_baja',
            default => $action,
        };
        if (! in_array($action, ['editar', 'renombrar', 'ajustar_cantidad', 'dar_baja'], true)) {
            throw new DomainException('La operación de catálogo no es válida.');
        }

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new DomainException('Indica un motivo de hasta 1000 caracteres.');
        }
        if ($targets === [] || count($targets) > 200) {
            throw new DomainException('Selecciona entre 1 y 200 filas para la operación.');
        }

        $normalizedTargets = [];
        foreach ($targets as $target) {
            if (! is_array($target) || ! isset($target['type'], $target['id'])) {
                throw new DomainException('Cada fila seleccionada debe incluir tipo e identificador.');
            }
            $type = match ((string) $target['type']) {
                'unit', 'unidad' => 'unidad',
                'stock', 'saldo' => 'saldo',
                default => null,
            };
            $id = filter_var($target['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($type === null || $id === false) {
                throw new DomainException('Una de las filas seleccionadas no es válida.');
            }
            $key = $type.':'.$id;
            if (isset($normalizedTargets[$key])) {
                throw new DomainException('La selección contiene una fila repetida.');
            }
            $normalizedTargets[$key] = ['type' => $type, 'id' => (int) $id];
        }
        $targets = array_values($normalizedTargets);
        usort($targets, fn (array $left, array $right): int => [$left['type'], $left['id']] <=> [$right['type'], $right['id']]);

        if (in_array($action, ['editar', 'renombrar'], true)) {
            $changes = $this->normalizeEditChanges($changes, $action);
        } elseif ($action === 'ajustar_cantidad') {
            $delta = filter_var($changes['delta'] ?? null, FILTER_VALIDATE_INT);
            if ($delta === false || $delta === 0 || abs($delta) > 1_000_000) {
                throw new DomainException('El ajuste requiere una diferencia entera distinta de cero.');
            }
            $condition = $this->textValue($changes['estado_material'] ?? null, 120, false);
            $changes = ['delta' => $delta, 'estado_material' => $condition];
        } else {
            if ($changes !== []) {
                throw new DomainException('La baja lógica no admite cambios adicionales.');
            }
            $changes = [];
        }

        if ($action === 'renombrar' && (array_keys($changes) !== ['nombre_visible'])) {
            throw new DomainException('El renombre solo cambia el nombre visible del material.');
        }

        return [$action, $targets, $changes, $reason];
    }

    private function normalizeEditChanges(array $changes, string $action): array
    {
        $allowed = [...self::MATERIAL_FIELDS, ...self::UNIT_FIELDS, 'ubicacion_id'];
        if ($changes === [] || array_diff(array_keys($changes), $allowed) !== []) {
            throw new DomainException('La edición incluye campos vacíos o no permitidos.');
        }
        if ($action === 'renombrar' && ! array_key_exists('nombre_visible', $changes)) {
            throw new DomainException('Indica el nuevo nombre visible.');
        }

        $normalized = [];
        foreach ($changes as $field => $value) {
            if ($field === 'ubicacion_id') {
                $locationId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($locationId === false) {
                    throw new DomainException('La ubicación de destino no es válida.');
                }
                $normalized[$field] = (int) $locationId;

                continue;
            }

            $max = match ($field) {
                'nombre_visible', 'modelo', 'serial' => 180,
                'categoria', 'marca', 'estado_material', 'codigo_instituto' => $field === 'codigo_instituto' ? 100 : 120,
                'comentario' => 10_000,
                default => 0,
            };
            $allowEmpty = in_array($field, ['marca', 'estado_material', 'comentario', 'codigo_instituto', 'serial'], true);
            $normalized[$field] = $this->textValue($value, $max, ! $allowEmpty);
            if ($field === 'codigo_instituto' && $normalized[$field] !== null && ! CatalogText::hasPortableInstitutionCode($normalized[$field])) {
                throw new DomainException('El código institucional debe usar caracteres ASCII imprimibles para conservar la misma unicidad en ambos motores.');
            }
        }

        return $normalized;
    }

    private function textValue(mixed $value, int $maxLength, bool $required): ?string
    {
        if ($value !== null && ! is_scalar($value)) {
            throw new DomainException('El valor de un campo no tiene el formato esperado.');
        }
        $text = trim((string) ($value ?? ''));
        if ($text === '' && $required) {
            throw new DomainException('Completa los campos requeridos de la edición.');
        }
        if (mb_strlen($text) > $maxLength) {
            throw new DomainException('Uno de los campos supera su longitud permitida.');
        }

        return $text === '' || mb_strtoupper($text) === 'N/A' ? null : $text;
    }

    private function assertCompatible(string $action, array $targets, array $changes): void
    {
        $types = array_unique(array_column($targets, 'type'));
        if ($action === 'ajustar_cantidad' && $types !== ['saldo']) {
            throw new DomainException('Los ajustes de cantidad solo se aplican a saldos por material y ubicación.');
        }
        if ($action === 'editar' || $action === 'renombrar') {
            $unitFields = array_intersect(array_keys($changes), self::UNIT_FIELDS);
            if ($unitFields !== [] && in_array('saldo', $types, true)) {
                throw new DomainException('La selección mezcla filas incompatibles con los campos elegidos.');
            }
            if (in_array('codigo_instituto', array_keys($changes), true) || in_array('serial', array_keys($changes), true)) {
                if ($types !== ['unidad']) {
                    throw new DomainException('Código institucional y serial solo se editan en unidades identificadas.');
                }
            }
        }
    }

    private function loadTargets(Panol $panol, array $targets, bool $lock): array
    {
        $unitIds = collect($targets)->where('type', 'unidad')->pluck('id')->sort()->values()->all();
        $stockIds = collect($targets)->where('type', 'saldo')->pluck('id')->sort()->values()->all();

        $units = PanolUnit::query()->where('panol_id', $panol->id)->whereIn('id', $unitIds)->with(['material', 'location'])
            ->when($lock, fn ($query) => $query->orderBy('id')->lockForUpdate())->get()->keyBy('id');
        $stocks = PanolStock::query()->where('panol_id', $panol->id)->whereIn('id', $stockIds)->with(['material', 'location', 'conditions'])
            ->when($lock, fn ($query) => $query->orderBy('id')->lockForUpdate())->get()->keyBy('id');

        if ($units->count() + $stocks->count() !== count($targets)) {
            throw new DomainException('Una o más filas seleccionadas ya no pertenecen al pañol activo.');
        }

        $records = [];
        foreach ($targets as $target) {
            $record = $target['type'] === 'unidad' ? $units->get($target['id']) : $stocks->get($target['id']);
            $records[$target['type'].':'.$target['id']] = $record;
        }

        return $records;
    }

    private function lockMaterials(array $targets, array $records): void
    {
        $materialIds = collect($targets)->map(fn (array $target) => (int) $records[$target['type'].':'.$target['id']]->material_id)->unique()->sort()->values()->all();
        PanolMaterial::query()->whereIn('id', $materialIds)->orderBy('id')->lockForUpdate()->get();
    }

    private function snapshot(Panol $panol, array $targets, array $records): array
    {
        $commitments = $this->commitmentMap($targets);
        $targetSnapshots = [];
        $materialIds = [];
        foreach ($targets as $target) {
            $key = $target['type'].':'.$target['id'];
            $record = $records[$key];
            $materialIds[(int) $record->material_id] = true;
            $material = $record->material;
            $base = [
                'id' => (int) $record->id,
                'type' => $target['type'],
                'material_id' => (int) $record->material_id,
                'material' => $this->materialValues($material),
                'ubicacion_id' => (int) $record->ubicacion_id,
                'ubicacion' => $record->location->nombre,
                'disponibilidad' => $record->disponibilidad,
                'retirado_at' => $record->retirado_at,
                'retirado_por' => $record->retirado_por === null ? null : (int) $record->retirado_por,
                'motivo_baja' => $record->motivo_baja,
                'compromisos' => $commitments[$key] ?? ['prestado' => 0, 'incidencias' => 0],
            ];
            if ($target['type'] === 'unidad') {
                $base += [
                    'codigo_instituto' => $record->codigo_instituto,
                    'serial' => $record->serial,
                    'estado_material' => $record->estado_material,
                    'comentario' => $record->comentario,
                    'activo_institucional_id' => $record->activo_institucional_id === null ? null : (int) $record->activo_institucional_id,
                    'identidad_origen' => $record->identidad_origen,
                ];
            } else {
                $base += [
                    'cantidad' => (int) $record->cantidad,
                    'identidad_origen' => $record->identidad_origen,
                    'condiciones' => $record->conditions->sortBy('condicion_clave')->map(fn (PanolStockCondition $condition) => [
                        'clave' => $condition->condicion_clave,
                        'estado' => $condition->estado_material,
                        'cantidad' => (int) $condition->cantidad,
                    ])->values()->all(),
                ];
            }
            $targetSnapshots[$key] = $base;
        }

        ksort($targetSnapshots, SORT_STRING);
        $sharedMaterials = [];
        foreach (array_keys($materialIds) as $materialId) {
            $material = PanolMaterial::query()->where('panol_id', $panol->id)->whereKey($materialId)->firstOrFail();
            $sharedMaterials[(string) $materialId] = [
                'values' => $this->materialValues($material),
                'unidad_ids' => DB::table('panol_unidades')->where('panol_id', $panol->id)->where('material_id', $materialId)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'saldo_ids' => DB::table('panol_saldos')->where('panol_id', $panol->id)->where('material_id', $materialId)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ];
        }
        ksort($sharedMaterials, SORT_STRING);

        return ['targets' => $targetSnapshots, 'materials' => $sharedMaterials];
    }

    private function commitmentMap(array $targets): array
    {
        $unitIds = collect($targets)->where('type', 'unidad')->pluck('id')->all();
        $stockIds = collect($targets)->where('type', 'saldo')->pluck('id')->all();
        $map = [];

        if ($unitIds !== []) {
            $loans = DB::table('panol_prestamo_items')->whereIn('unidad_id', $unitIds)->whereColumn('devuelta', '<', 'cantidad')
                ->selectRaw('unidad_id, COUNT(*) as total')->groupBy('unidad_id')->pluck('total', 'unidad_id');
            $incidents = DB::table('panol_incidencias')->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
                ->whereIn('panol_prestamo_items.unidad_id', $unitIds)->where('panol_incidencias.estado', 'open')
                ->selectRaw('panol_prestamo_items.unidad_id, COUNT(*) as total')->groupBy('panol_prestamo_items.unidad_id')->pluck('total', 'panol_prestamo_items.unidad_id');
            foreach ($unitIds as $id) {
                $map['unidad:'.$id] = ['prestado' => (int) ($loans[$id] ?? 0), 'incidencias' => (int) ($incidents[$id] ?? 0)];
            }
        }

        if ($stockIds !== []) {
            $loans = DB::table('panol_prestamo_items')->whereIn('saldo_id', $stockIds)->whereColumn('devuelta', '<', 'cantidad')
                ->selectRaw('saldo_id, SUM(cantidad - devuelta) as total')->groupBy('saldo_id')->pluck('total', 'saldo_id');
            $incidents = DB::table('panol_incidencias')->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
                ->whereIn('panol_prestamo_items.saldo_id', $stockIds)->where('panol_incidencias.estado', 'open')
                ->selectRaw('panol_prestamo_items.saldo_id, SUM(panol_prestamo_items.cantidad) as total')->groupBy('panol_prestamo_items.saldo_id')->pluck('total', 'panol_prestamo_items.saldo_id');
            foreach ($stockIds as $id) {
                $map['saldo:'.$id] = ['prestado' => (int) ($loans[$id] ?? 0), 'incidencias' => (int) ($incidents[$id] ?? 0)];
            }
        }

        return $map;
    }

    private function blockers(Panol $panol, string $action, array $targets, array $changes, array $records, array $snapshot): array
    {
        $blockers = [];
        foreach ($targets as $target) {
            $key = $target['type'].':'.$target['id'];
            $current = $snapshot['targets'][$key];
            if ($current['retirado_at'] !== null) {
                $blockers[] = ['type' => $target['type'], 'id' => $target['id'], 'reason' => 'already_retired', 'message' => 'La fila seleccionada ya está dada de baja.'];
            }
            if ($action === 'dar_baja') {
                if ($target['type'] === 'unidad' && $current['compromisos']['prestado'] > 0) {
                    $blockers[] = ['type' => 'unidad', 'id' => $target['id'], 'reason' => 'active_loan', 'message' => 'La unidad mantiene un préstamo pendiente.'];
                }
                if ($current['compromisos']['incidencias'] > 0) {
                    $blockers[] = ['type' => $target['type'], 'id' => $target['id'], 'reason' => 'open_incident', 'message' => 'La fila tiene una incidencia abierta.'];
                }
                if ($target['type'] === 'saldo' && ($current['compromisos']['prestado'] + $current['compromisos']['incidencias']) > 0) {
                    $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'committed_quantity', 'message' => 'El saldo tiene cantidades comprometidas.'];
                }
            }
            if ($action === 'ajustar_cantidad') {
                $stock = $records[$key];
                $delta = (int) $changes['delta'];
                $newQuantity = (int) $stock->cantidad + $delta;
                $committed = $current['compromisos']['prestado'] + $current['compromisos']['incidencias'];
                if ($newQuantity < 0) {
                    $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'negative_quantity', 'message' => 'El ajuste no puede dejar una cantidad negativa.'];
                } elseif ($newQuantity < $committed) {
                    $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'quantity_below_committed', 'message' => 'La cantidad resultante queda bajo lo prestado o retenido por incidencias.'];
                }
                if ($this->conditionTotal($stock) !== (int) $stock->cantidad) {
                    $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'condition_distribution_invalid', 'message' => 'La distribución de estados no coincide con la cantidad actual; requiere conciliación.'];
                } else {
                    $conditionError = $this->conditionAdjustmentError($stock, $changes);
                    if ($conditionError !== null) {
                        $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'condition_adjustment_required', 'message' => $conditionError];
                    }
                }
            }
        }

        if (in_array($action, ['editar', 'renombrar'], true)) {
            if (isset($changes['ubicacion_id'])) {
                $location = DB::table('panol_ubicaciones')->where('panol_id', $panol->id)->where('activo', true)->where('id', $changes['ubicacion_id'])->exists();
                if (! $location) {
                    $blockers[] = ['reason' => 'invalid_location', 'message' => 'La ubicación destino no está activa en el pañol.'];
                }
                foreach ($targets as $target) {
                    if ($target['type'] !== 'saldo') {
                        continue;
                    }
                    $record = $records['saldo:'.$target['id']];
                    $exists = PanolStock::query()->where('panol_id', $panol->id)->where('material_id', $record->material_id)
                        ->where('ubicacion_id', $changes['ubicacion_id'])->where('id', '<>', $record->id)->exists();
                    if ($exists) {
                        $blockers[] = ['type' => 'saldo', 'id' => $target['id'], 'reason' => 'stock_location_collision', 'message' => 'Ya existe un saldo de ese material en la ubicación destino.'];
                    }
                }
            }

            if (array_key_exists('codigo_instituto', $changes)) {
                $blockers = [...$blockers, ...$this->codeBlockers($targets, $changes, $records)];
            }
        }

        return $this->uniqueBlockers($blockers);
    }

    private function codeBlockers(array $targets, array $changes, array $records): array
    {
        $unitTargets = collect($targets)->where('type', 'unidad')->values();
        $targetIds = $unitTargets->pluck('id')->all();
        $proposed = [];
        foreach ($unitTargets as $target) {
            $record = $records['unidad:'.$target['id']];
            $raw = array_key_exists('codigo_instituto', $changes) ? $changes['codigo_instituto'] : $record->codigo_instituto;
            $code = CatalogText::canonicalInstitutionCode($raw);
            if ($code === null) {
                continue;
            }
            $proposed[$target['id']] = $code;
        }

        $blockers = [];
        $counts = array_count_values($proposed);
        foreach ($proposed as $id => $code) {
            if (($counts[$code] ?? 0) > 1) {
                $blockers[] = ['type' => 'unidad', 'id' => $id, 'reason' => 'duplicate_batch_code', 'message' => 'El lote asigna el mismo código institucional a más de una unidad.'];
            }
        }
        if ($proposed === []) {
            return $blockers;
        }
        $occupied = PanolUnit::query()->whereIn('codigo_instituto_canonico', array_values(array_unique($proposed)))
            ->whereNotIn('id', $targetIds)->pluck('id', 'codigo_instituto_canonico');
        foreach ($proposed as $id => $code) {
            if (isset($occupied[$code])) {
                $blockers[] = ['type' => 'unidad', 'id' => $id, 'reason' => 'institutional_code_conflict', 'message' => 'El código institucional ya está en uso.'];
            }
        }

        return $blockers;
    }

    private function conditionAdjustmentError(PanolStock $stock, array $changes): ?string
    {
        $delta = (int) $changes['delta'];
        $conditions = $stock->conditions->values();
        $explicit = $changes['estado_material'];
        if ($explicit !== null) {
            $key = $this->conditionKey($explicit);
            $bucket = $conditions->first(fn (PanolStockCondition $condition) => $condition->condicion_clave === $key);
            if ($delta < 0 && (! $bucket || (int) $bucket->cantidad < abs($delta))) {
                return 'Selecciona un estado con cantidad suficiente para retirar existencias.';
            }

            return null;
        }
        if ($conditions->count() !== 1) {
            return 'Indica el estado del material que agrega o retira el ajuste.';
        }

        return $delta < 0 && (int) $conditions->first()->cantidad < abs($delta)
            ? 'El ajuste supera la cantidad registrada en ese estado.'
            : null;
    }

    private function conditionTotal(PanolStock $stock): int
    {
        return (int) $stock->conditions->sum('cantidad');
    }

    private function scope(string $action, array $targets, array $records, array $changes, array $snapshot, array $blockers): array
    {
        $items = [];
        foreach ($targets as $target) {
            $key = $target['type'].':'.$target['id'];
            $record = $records[$key];
            $base = $snapshot['targets'][$key];
            $after = $base;
            foreach (self::MATERIAL_FIELDS as $field) {
                if (array_key_exists($field, $changes)) {
                    $after['material'][$field] = $changes[$field];
                }
            }
            if (array_key_exists('ubicacion_id', $changes)) {
                $after['ubicacion_id'] = (int) $changes['ubicacion_id'];
                $after['ubicacion'] = DB::table('panol_ubicaciones')->where('id', $changes['ubicacion_id'])->value('nombre') ?? 'Ubicación pendiente';
            }
            foreach (self::UNIT_FIELDS as $field) {
                if (array_key_exists($field, $changes)) {
                    $after[$field] = $changes[$field];
                }
            }
            if ($target['type'] === 'saldo' && isset($changes['delta'])) {
                $after['cantidad'] = (int) $record->cantidad + (int) $changes['delta'];
            }
            if ($action === 'dar_baja') {
                $after['baja_propuesta'] = true;
            }
            if (in_array($target['type'], ['unidad', 'saldo'], true)) {
                $items[] = [
                    'type' => $target['type'],
                    'id' => (int) $target['id'],
                    'nombre' => $base['material']['nombre_visible'],
                    'ubicacion' => $base['ubicacion'],
                    'cantidad' => $base['cantidad'] ?? 1,
                    'codigo_instituto' => $base['codigo_instituto'] ?? null,
                    'serial' => $base['serial'] ?? null,
                    'before' => $base,
                    'after' => $after,
                ];
            }
        }

        $materials = [];
        foreach ($snapshot['materials'] as $id => $material) {
            $values = $material['values'];
            foreach (self::MATERIAL_FIELDS as $field) {
                if (array_key_exists($field, $changes)) {
                    $values[$field] = $changes[$field];
                }
            }
            $materials[] = [
                'id' => (int) $id,
                'nombre' => $material['values']['nombre_visible'],
                'before' => $material['values'],
                'after' => $values,
                'unidades_afectadas' => count($material['unidad_ids']),
                'saldos_afectados' => count($material['saldo_ids']),
            ];
        }

        return [
            'cantidad_objetivos' => count($targets),
            'cantidad_fichas_compartidas' => count($materials),
            'items' => $items,
            'fichas_compartidas' => $materials,
            'blockers' => $blockers,
        ];
    }

    private function apply(Panol $panol, PanolCatalogOperation $operation, User $actor, array $targets, array $changes, array $records, array $snapshot): void
    {
        if (in_array($operation->accion, ['editar', 'renombrar'], true)) {
            $this->applyEdit($panol, $operation, $actor, $targets, $changes, $records, $snapshot);
        } elseif ($operation->accion === 'ajustar_cantidad') {
            $this->applyQuantityAdjustments($panol, $operation, $actor, $targets, $changes, $records, $snapshot);
        } else {
            $this->applyRetirements($panol, $operation, $actor, $targets, $records, $snapshot);
        }
    }

    private function applyEdit(Panol $panol, PanolCatalogOperation $operation, User $actor, array $targets, array $changes, array $records, array $snapshot): void
    {
        $materialChanges = array_intersect_key($changes, array_flip(self::MATERIAL_FIELDS));
        $materialIds = collect($targets)->map(fn (array $target) => (int) $records[$target['type'].':'.$target['id']]->material_id)->unique()->sort()->values();
        foreach ($materialIds as $materialId) {
            $material = PanolMaterial::query()->where('panol_id', $panol->id)->whereKey($materialId)->lockForUpdate()->firstOrFail();
            $before = $this->materialValues($material);
            foreach ($materialChanges as $field => $value) {
                $material->{$field} = $value;
            }
            $material->save();
            $after = $this->materialValues($material->refresh());
            if ($before !== $after) {
                $this->audit->record(
                    $actor,
                    $operation->accion === 'renombrar' ? 'renombrar_material_panol' : 'editar_material_panol',
                    'panol_material',
                    $material->id,
                    before: $before,
                    after: $after + ['lote_id' => $operation->uuid],
                    reason: $operation->motivo,
                    notify: false,
                    panolId: $panol->id,
                    correlationId: $operation->uuid,
                );
            }
        }

        $recordChanges = array_diff_key($changes, array_flip(self::MATERIAL_FIELDS));
        if ($recordChanges === []) {
            return;
        }
        foreach ($targets as $target) {
            $key = $target['type'].':'.$target['id'];
            $record = $records[$key];
            $before = $this->targetAuditValues($target['type'], $record);
            foreach ($recordChanges as $field => $value) {
                if ($field === 'ubicacion_id') {
                    $record->ubicacion_id = $value;
                } elseif ($target['type'] === 'unidad' && in_array($field, self::UNIT_FIELDS, true)) {
                    $record->{$field} = $value;
                }
            }
            $record->save();
            $after = $this->targetAuditValues($target['type'], $record->refresh());
            if ($before !== $after) {
                $this->audit->record(
                    $actor,
                    'editar_material_panol',
                    $target['type'] === 'unidad' ? 'panol_unidad' : 'panol_saldo',
                    $record->id,
                    before: $before,
                    after: $after + ['lote_id' => $operation->uuid],
                    reason: $operation->motivo,
                    notify: false,
                    panolId: $panol->id,
                    correlationId: $operation->uuid,
                );
            }
        }
    }

    private function applyQuantityAdjustments(Panol $panol, PanolCatalogOperation $operation, User $actor, array $targets, array $changes, array $records, array $snapshot): void
    {
        foreach ($targets as $target) {
            $key = 'saldo:'.$target['id'];
            /** @var PanolStock $stock */
            $stock = PanolStock::query()->where('panol_id', $panol->id)->whereKey($target['id'])->lockForUpdate()->with('conditions')->firstOrFail();
            $before = $this->targetAuditValues('saldo', $stock);
            $delta = (int) $changes['delta'];
            $conditionName = $changes['estado_material'];
            if ($conditionName === null) {
                $conditionName = $stock->conditions->first()->estado_material;
            }
            $conditionName = $conditionName === '' ? null : $conditionName;
            $conditionKey = $this->conditionKey($conditionName ?? '');
            $condition = $stock->conditions->first(fn (PanolStockCondition $item) => $item->condicion_clave === $conditionKey);

            if ($delta > 0) {
                if ($condition) {
                    $condition->increment('cantidad', $delta);
                } else {
                    PanolStockCondition::query()->create(['saldo_id' => $stock->id, 'condicion_clave' => $conditionKey, 'estado_material' => $conditionName, 'cantidad' => $delta]);
                }
            } else {
                $condition->cantidad = (int) $condition->cantidad - abs($delta);
                if ($condition->cantidad === 0) {
                    $condition->delete();
                } else {
                    $condition->save();
                }
            }

            $stock->cantidad = (int) $stock->cantidad + $delta;
            $stock->save();
            $stock->load('conditions');
            $after = $this->targetAuditValues('saldo', $stock);
            $this->audit->record(
                $actor,
                'ajustar_cantidad_panol',
                'panol_saldo',
                $stock->id,
                before: $before,
                after: $after + ['delta' => $delta, 'lote_id' => $operation->uuid],
                reason: $operation->motivo,
                notify: false,
                panolId: $panol->id,
                correlationId: $operation->uuid,
            );
        }
    }

    private function applyRetirements(Panol $panol, PanolCatalogOperation $operation, User $actor, array $targets, array $records, array $snapshot): void
    {
        foreach ($targets as $target) {
            $key = $target['type'].':'.$target['id'];
            $record = $records[$key];
            $before = $this->targetAuditValues($target['type'], $record);
            $record->forceFill(['retirado_at' => now(), 'retirado_por' => $actor->id, 'motivo_baja' => $operation->motivo])->save();
            $after = $this->targetAuditValues($target['type'], $record->refresh());
            $this->audit->record(
                $actor,
                'dar_baja_logica_panol',
                $target['type'] === 'unidad' ? 'panol_unidad' : 'panol_saldo',
                $record->id,
                before: $before,
                after: $after + ['lote_id' => $operation->uuid],
                reason: $operation->motivo,
                notify: false,
                panolId: $panol->id,
                correlationId: $operation->uuid,
            );
        }
    }

    private function materialValues(PanolMaterial $material): array
    {
        return [
            'nombre_visible' => $material->nombre_visible,
            'categoria' => $material->categoria,
            'marca' => $material->marca,
            'modelo' => $material->modelo,
            'clave_normalizada' => $material->clave_normalizada,
        ];
    }

    private function targetAuditValues(string $type, PanolUnit|PanolStock $record): array
    {
        $values = [
            'material_id' => (int) $record->material_id,
            'ubicacion_id' => (int) $record->ubicacion_id,
            'disponibilidad' => $record->disponibilidad,
            'retirado_at' => $record->retirado_at,
            'motivo_baja' => $record->motivo_baja,
        ];
        if ($type === 'unidad') {
            return $values + [
                'codigo_instituto' => $record->codigo_instituto,
                'serial' => $record->serial,
                'estado_material' => $record->estado_material,
                'comentario' => $record->comentario,
                'activo_institucional_id' => $record->activo_institucional_id === null ? null : (int) $record->activo_institucional_id,
            ];
        }

        /** @var PanolStock $record */
        return $values + [
            'cantidad' => (int) $record->cantidad,
            'condiciones' => $record->conditions()->orderBy('condicion_clave')->get()->map(fn (PanolStockCondition $condition) => [
                'estado_material' => $condition->estado_material,
                'cantidad' => (int) $condition->cantidad,
            ])->values()->all(),
        ];
    }

    private function conditionKey(string $value): string
    {
        $value = Str::ascii(mb_strtolower(trim($value)));
        $value = (string) preg_replace('/\s+/', ' ', $value);

        return hash('sha256', $value);
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonicalize($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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

    private function uniqueBlockers(array $blockers): array
    {
        $result = [];
        foreach ($blockers as $blocker) {
            $key = implode('|', [(string) ($blocker['type'] ?? ''), (string) ($blocker['id'] ?? ''), (string) ($blocker['reason'] ?? '')]);
            $result[$key] = $blocker;
        }

        return array_values($result);
    }

    private function isCodeCollision(QueryException $exception): bool
    {
        $message = mb_strtolower($exception->getMessage());

        return str_contains($message, 'panol_unidades_codigo_instituto_canonico_unique')
            || str_contains($message, 'panol_unidades.codigo_instituto_canonico');
    }
}
