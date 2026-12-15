<?php

namespace App\Services\Panol;

use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLoan;
use App\Models\PanolLoanItem;
use App\Models\PanolReturn;
use App\Models\PanolStock;
use App\Models\PanolStudent;
use App\Models\PanolUnit;
use App\Models\User;
use App\Services\AuditService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class CirculationService
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('America/Santiago');
    }

    public function normalizeRut(string $rut): string
    {
        $normalized = mb_strtoupper(preg_replace('/[.\s-]/u', '', trim($rut)) ?? '');
        if (! preg_match('/^\d{7,8}[0-9K]$/', $normalized)) {
            throw new DomainException('Ingresa un RUT válido.');
        }
        $body = substr($normalized, 0, -1);
        $sum = 0;
        $factor = 2;
        for ($index = strlen($body) - 1; $index >= 0; $index--) {
            $sum += ((int) $body[$index]) * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }
        $remainder = 11 - ($sum % 11);
        $check = match ($remainder) {
            11 => '0', 10 => 'K', default => (string) $remainder
        };
        if (! hash_equals($check, substr($normalized, -1))) {
            throw new DomainException('Ingresa un RUT válido.');
        }
        $body = ltrim($body, '0');
        if ($body === '') {
            throw new DomainException('Ingresa un RUT válido.');
        }

        return $body.$check;
    }

    public function registerStudent(Panol $panol, User $actor, string $rut, string $name): PanolStudent
    {
        $rut = $this->normalizeRut($rut);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 180) {
            throw new DomainException('Ingresa el nombre completo del alumno (máximo 180 caracteres).');
        }
        $hash = $this->rutHash($rut);

        return DB::transaction(function () use ($panol, $actor, $rut, $name, $hash): PanolStudent {
            $lockedPanol = $this->lockAuthorizedPanol($panol, $actor, 'panol.operar_prestamos');
            $student = PanolStudent::query()->where('panol_id', $panol->id)->where('rut_busqueda', $hash)->lockForUpdate()->first();
            if ($student) {
                if (mb_strtolower($student->nombre) !== mb_strtolower($name)) {
                    throw new DomainException('El RUT ya está registrado con otro nombre. Solicita revisión antes de cambiarlo.');
                }

                return $student;
            }
            $student = PanolStudent::query()->create([
                'panol_id' => $panol->id, 'rut_cifrado' => $rut, 'rut_busqueda' => $hash,
                'nombre' => $name, 'registrado_por' => $actor->id,
            ]);
            app(AuditService::class)->record($actor, 'registrar_alumno', 'panol_alumno', $student->id, after: ['alumno_id' => $student->id], reason: 'Registro de alumno en padrón del pañol.', notify: false, panolId: $panol->id);

            return $student;
        });
    }

    public function findStudent(Panol $panol, string $rut): ?PanolStudent
    {
        $hash = $this->rutHash($this->normalizeRut($rut));

        return PanolStudent::query()->where('panol_id', $panol->id)->where('rut_busqueda', $hash)->first();
    }

    /** @param array<int,array{tipo:string,id:int,cantidad?:int}> $items */
    public function checkout(Panol $panol, PanolStudent $student, User $actor, string $due, string $idempotencyKey, array $items): PanolLoan
    {
        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('La operación debe incluir una clave de idempotencia válida.');
        }
        try {
            $dueAt = CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $due, 'America/Santiago');
        } catch (\Throwable) {
            throw new DomainException('Indica una fecha y hora de devolución válidas.');
        }
        $parseErrors = CarbonImmutable::getLastErrors();
        if (! $dueAt || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0)) || $dueAt->format('Y-m-d\\TH:i') !== $due) {
            throw new DomainException('Indica una fecha y hora de devolución válidas.');
        }
        if ($items === [] || count($items) !== 1) {
            throw new DomainException('Cada operación entrega una unidad o una cantidad de un material y ubicación.');
        }
        $items = $this->canonicalItems($items);
        $contentHash = $this->fingerprint(['alumno' => $student->id, 'vence_at' => $dueAt->utc()->toISOString(), 'items' => $items]);

        return DB::transaction(function () use ($panol, $student, $actor, $dueAt, $idempotencyKey, $items, $contentHash): PanolLoan {
            $lockedPanol = $this->lockAuthorizedPanol($panol, $actor, 'panol.operar_prestamos');
            $existing = PanolLoan::query()->where('panol_id', $panol->id)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                if (! hash_equals($existing->contenido_hash, $contentHash)) {
                    throw new DomainException('La clave de operación ya se usó con otro contenido.');
                }

                return $existing->load('items');
            }
            if ($dueAt->lessThanOrEqualTo($this->now())) {
                throw new DomainException('La fecha de devolución debe ser futura.');
            }
            if ((int) $student->panol_id !== (int) $panol->id) {
                throw new DomainException('El alumno no pertenece al pañol activo.');
            }
            $student = PanolStudent::query()->whereKey($student->id)->where('panol_id', $panol->id)->lockForUpdate()->firstOrFail();
            $overdue = PanolLoan::query()->where('panol_id', $panol->id)->where('alumno_id', $student->id)->where('estado', 'open')
                ->where('vence_at', '<=', $this->now()->utc()->format('Y-m-d H:i:s'))->whereHas('items', fn ($query) => $query->whereColumn('devuelta', '<', 'cantidad'))->exists();
            if ($overdue) {
                throw new DomainException('No se puede realizar una nueva entrega: el alumno mantiene material vencido pendiente en este pañol.');
            }

            $locked = [];
            foreach ($items as $item) {
                if ($item['tipo'] === 'unidad') {
                    $unit = PanolUnit::query()->where('panol_id', $panol->id)->whereKey($item['id'])->lockForUpdate()->firstOrFail();
                    if (! $this->unitAvailable($unit)) {
                        throw new DomainException('Una de las unidades seleccionadas ya no está disponible. Actualiza el mostrador.');
                    }
                    $unit->load(['material', 'location']);
                    $locked[] = ['type' => 'unit', 'record' => $unit, 'quantity' => 1];
                } else {
                    $stock = PanolStock::query()->where('panol_id', $panol->id)->whereKey($item['id'])->lockForUpdate()->firstOrFail();
                    $available = $this->availableQuantity($stock);
                    if ($item['cantidad'] > $available) {
                        throw new DomainException('El saldo disponible cambió. Solo quedan '.$available.' unidades. Actualiza el mostrador.');
                    }
                    $stock->load(['material', 'location']);
                    $locked[] = ['type' => 'stock', 'record' => $stock, 'quantity' => $item['cantidad']];
                }
            }

            $loan = PanolLoan::query()->create([
                'panol_id' => $panol->id, 'alumno_id' => $student->id, 'entregado_por' => $actor->id,
                'vence_at' => $dueAt->utc()->format('Y-m-d H:i:s'), 'estado' => 'open', 'idempotency_key' => $idempotencyKey,
                'contenido_hash' => $contentHash,
            ]);
            foreach ($locked as $entry) {
                PanolLoanItem::query()->create([
                    'prestamo_id' => $loan->id, 'tipo' => $entry['type'] === 'unit' ? 'unidad' : 'saldo',
                    'unidad_id' => $entry['type'] === 'unit' ? $entry['record']->id : null,
                    'saldo_id' => $entry['type'] === 'stock' ? $entry['record']->id : null,
                    'cantidad' => $entry['quantity'], 'devuelta' => 0,
                    'material_snapshot' => collect([$entry['record']->material->categoria, $entry['record']->material->marca, $entry['record']->material->modelo])->filter()->implode(' · '),
                    'ubicacion_snapshot' => $entry['record']->location->nombre,
                    'codigo_snapshot' => $entry['type'] === 'unit' ? $entry['record']->codigo_instituto : null,
                    'serial_snapshot' => $entry['type'] === 'unit' ? $entry['record']->serial : null,
                ]);
            }
            app(AuditService::class)->record($actor, 'registrar_prestamo', 'panol_prestamo', $loan->id, after: ['alumno_id' => $student->id, 'items' => count($locked), 'vence_at' => $dueAt->utc()->toISOString()], reason: 'Entrega de material registrada en el pañol.', notify: false, panolId: $panol->id);

            return $loan->load('items');
        });
    }

    public function returnLoan(Panol $panol, PanolLoan $loan, User $actor, string $idempotencyKey, string $condition, ?string $incidentDetail = null): PanolReturn
    {
        if (! Str::isUuid($idempotencyKey) || ! in_array($condition, ['utilizable', 'incidencia'], true)) {
            throw new DomainException('La devolución requiere una clave válida y una condición reconocida.');
        }
        $incidentDetail = trim((string) $incidentDetail);
        if ($condition === 'incidencia' && ($incidentDetail === '' || mb_strlen($incidentDetail) > 500)) {
            throw new DomainException('Describe la incidencia en un máximo de 500 caracteres.');
        }
        $contentHash = $this->fingerprint(['loan_id' => $loan->id, 'condition' => $condition, 'detail' => $condition === 'incidencia' ? $incidentDetail : null]);

        return DB::transaction(function () use ($panol, $loan, $actor, $idempotencyKey, $condition, $incidentDetail, $contentHash): PanolReturn {
            $lockedPanol = $this->lockAuthorizedPanol($panol, $actor, 'panol.operar_prestamos');
            $existing = PanolReturn::query()->where('panol_id', $panol->id)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                if (! hash_equals($existing->contenido_hash, $contentHash)) {
                    throw new DomainException('La clave de operación ya se usó con otro contenido.');
                }

                return $existing;
            }
            $loan = PanolLoan::query()->where('panol_id', $panol->id)->whereKey($loan->id)->lockForUpdate()->with('items')->firstOrFail();
            $openItems = $loan->items->filter(fn (PanolLoanItem $item) => $item->devuelta < $item->cantidad);
            if ($openItems->isEmpty()) {
                throw new DomainException('Este préstamo ya no tiene material pendiente de devolución.');
            }
            $stocks = $openItems->where('tipo', 'saldo')->pluck('saldo_id')->unique()->sort()->values();
            foreach ($stocks as $stockId) {
                PanolStock::query()->where('panol_id', $panol->id)->whereKey($stockId)->lockForUpdate()->firstOrFail();
            }
            $unitIds = $openItems->where('tipo', 'unidad')->pluck('unidad_id')->unique()->sort()->values();
            foreach ($unitIds as $unitId) {
                PanolUnit::query()->where('panol_id', $panol->id)->whereKey($unitId)->lockForUpdate()->firstOrFail();
            }
            $return = PanolReturn::query()->create([
                'panol_id' => $panol->id, 'prestamo_id' => $loan->id, 'recibido_por' => $actor->id,
                'idempotency_key' => $idempotencyKey, 'contenido_hash' => $contentHash, 'recibida_at' => $this->now()->utc()->format('Y-m-d H:i:s'),
            ]);
            foreach ($openItems as $item) {
                $item->forceFill(['devuelta' => $item->cantidad, 'devuelta_at' => $this->now()->utc()->format('Y-m-d H:i:s'), 'condicion_devolucion' => $condition])->save();
                if ($condition === 'incidencia') {
                    PanolIncident::query()->create([
                        'panol_id' => $panol->id, 'prestamo_item_id' => $item->id, 'devolucion_id' => $return->id,
                        'registrada_por' => $actor->id, 'detalle' => $incidentDetail, 'estado' => 'open',
                    ]);
                }
            }
            $stillOpen = $loan->items()->whereColumn('devuelta', '<', 'cantidad')->exists();
            if (! $stillOpen) {
                $loan->forceFill(['estado' => 'closed', 'cerrado_at' => $this->now()->utc()->format('Y-m-d H:i:s')])->save();
            }
            app(AuditService::class)->record($actor, 'registrar_devolucion', 'panol_devolucion', $return->id, after: ['prestamo_id' => $loan->id, 'items' => $openItems->count(), 'condicion' => $condition], reason: $condition === 'utilizable' ? 'Devolución íntegra en condición utilizable.' : 'Devolución recibida con incidencia; disponibilidad retenida.', notify: false, panolId: $panol->id);

            return $return;
        });
    }

    public function resolveIncident(Panol $panol, PanolIncident $incident, User $actor, string $resolution, bool $confirmsUsable): void
    {
        $resolution = trim($resolution);
        if (! $confirmsUsable || $resolution === '' || mb_strlen($resolution) > 500) {
            throw new DomainException('Describe la resolución en un máximo de 500 caracteres.');
        }
        DB::transaction(function () use ($panol, $incident, $actor, $resolution): void {
            $this->lockAuthorizedPanol($panol, $actor, 'panol.resolver_incidencias');
            $incident = PanolIncident::query()->where('panol_id', $panol->id)->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if ($incident->estado !== 'open') {
                throw new DomainException('La incidencia ya fue resuelta.');
            }
            $incident->forceFill(['estado' => 'resolved', 'resuelta_por' => $actor->id, 'resuelta_at' => $this->now()->utc(), 'resolucion' => $resolution])->save();
            app(AuditService::class)->record($actor, 'liberar_material_panol', 'panol_incidencia', $incident->id, before: ['estado' => 'open'], after: ['estado' => 'resolved', 'material_utilizable' => true], reason: 'Operador autorizado confirmó condición utilizable para liberar el material.', notify: false, panolId: $panol->id);
        });
    }

    private function lockAuthorizedPanol(Panol $panol, User $actor, string $ability): Panol
    {
        $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize($ability, $lockedPanol);

        return $lockedPanol;
    }

    public function availableQuantity(PanolStock $stock): int
    {
        if ($stock->disponibilidad !== 'disponible' || $stock->retirado_at !== null) {
            return 0;
        }
        $loaned = PanolLoanItem::query()->where('saldo_id', $stock->id)->whereColumn('devuelta', '<', 'cantidad')->sum(DB::raw('cantidad - devuelta'));
        $quarantined = PanolIncident::query()->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
            ->where('panol_prestamo_items.saldo_id', $stock->id)->where('panol_incidencias.estado', 'open')->sum('panol_prestamo_items.cantidad');

        return max(0, (int) $stock->cantidad - (int) $loaned - (int) $quarantined);
    }

    public function unitAvailable(PanolUnit $unit): bool
    {
        return $unit->disponibilidad === 'disponible' && $unit->retirado_at === null && $unit->activo_institucional_id === null
            && ! $this->unitHasActiveLoan($unit->id) && ! $this->unitHasIncident($unit->id);
    }

    /** @param iterable<PanolUnit> $units @return array<int,bool> */
    public function unitAvailabilityMap(iterable $units): array
    {
        $units = collect($units)->values();
        $ids = $units->pluck('id')->map(fn ($id) => (int) $id)->all();
        $loaned = $ids ? PanolLoanItem::query()->whereIn('unidad_id', $ids)->whereColumn('devuelta', '<', 'cantidad')->pluck('unidad_id')->map(fn ($id) => (int) $id)->flip() : collect();
        $quarantined = $ids ? PanolIncident::query()->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
            ->whereIn('panol_prestamo_items.unidad_id', $ids)->where('panol_incidencias.estado', 'open')->pluck('panol_prestamo_items.unidad_id')->map(fn ($id) => (int) $id)->flip() : collect();

        return $units->mapWithKeys(fn (PanolUnit $unit) => [$unit->id => $unit->disponibilidad === 'disponible' && $unit->retirado_at === null
            && $unit->activo_institucional_id === null && ! $loaned->has($unit->id) && ! $quarantined->has($unit->id)])->all();
    }

    /** @param iterable<PanolStock> $stocks @return array<int,int> */
    public function quantityAvailabilityMap(iterable $stocks): array
    {
        $stocks = collect($stocks)->values();
        $ids = $stocks->pluck('id')->map(fn ($id) => (int) $id)->all();
        $loaned = $ids ? PanolLoanItem::query()->whereIn('saldo_id', $ids)->whereColumn('devuelta', '<', 'cantidad')
            ->selectRaw('saldo_id, SUM(cantidad - devuelta) as quantity')->groupBy('saldo_id')->pluck('quantity', 'saldo_id') : collect();
        $quarantined = $ids ? PanolIncident::query()->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
            ->whereIn('panol_prestamo_items.saldo_id', $ids)->where('panol_incidencias.estado', 'open')
            ->selectRaw('panol_prestamo_items.saldo_id, SUM(panol_prestamo_items.cantidad) as quantity')->groupBy('panol_prestamo_items.saldo_id')->pluck('quantity', 'panol_prestamo_items.saldo_id') : collect();

        return $stocks->mapWithKeys(function (PanolStock $stock) use ($loaned, $quarantined): array {
            $available = $stock->disponibilidad === 'disponible' && $stock->retirado_at === null
                ? max(0, (int) $stock->cantidad - (int) ($loaned[$stock->id] ?? 0) - (int) ($quarantined[$stock->id] ?? 0))
                : 0;

            return [$stock->id => $available];
        })->all();
    }

    public function unitHasActiveLoan(int $unitId): bool
    {
        return PanolLoanItem::query()->where('unidad_id', $unitId)->whereColumn('devuelta', '<', 'cantidad')->exists();
    }

    private function unitHasIncident(int $unitId): bool
    {
        return PanolIncident::query()->join('panol_prestamo_items', 'panol_prestamo_items.id', '=', 'panol_incidencias.prestamo_item_id')
            ->where('panol_prestamo_items.unidad_id', $unitId)->where('panol_incidencias.estado', 'open')->exists();
    }

    private function canonicalItems(array $items): array
    {
        $canonical = [];
        $seen = [];
        foreach ($items as $item) {
            $type = $item['tipo'] ?? '';
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = $type === 'unidad' ? 1 : filter_var($item['cantidad'] ?? null, FILTER_VALIDATE_INT);
            if (! in_array($type, ['unidad', 'saldo'], true) || ! $id || ! $quantity || $quantity < 1 || ($type === 'unidad' && $quantity !== 1) || $quantity > 1000) {
                throw new DomainException('La selección incluye un material o cantidad no válida.');
            }
            $key = $type.':'.$id;
            if (isset($seen[$key])) {
                throw new DomainException('No repitas el mismo material en una operación.');
            }
            $seen[$key] = true;
            $canonical[] = ['tipo' => $type, 'id' => (int) $id, 'cantidad' => (int) $quantity];
        }
        usort($canonical, fn (array $a, array $b) => [$a['tipo'], $a['id']] <=> [$b['tipo'], $b['id']]);

        return $canonical;
    }

    private function rutHash(string $rut): string
    {
        return hash_hmac('sha256', $rut, hash('sha256', (string) config('app.key')));
    }

    private function fingerprint(array $contents): string
    {
        return hash('sha256', json_encode($contents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
