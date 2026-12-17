<?php

namespace App\Services\Panol;

use App\Models\Panol;
use App\Models\PanolStock;
use App\Models\PanolUnit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Generator;

class CatalogQueryService
{
    public function count(Panol $panol, array $filters): int
    {
        return DB::query()->fromSub($this->query($panol, $filters), 'catalog_rows')->count();
    }

    /** @return array{rows:Collection,total:int,current_page:int,last_page:int,per_page:int,from:?int,to:?int} */
    public function page(Panol $panol, array $filters, CirculationService $circulation, int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $query = $this->query($panol, $filters);
        $total = DB::query()->fromSub(clone $query, 'catalog_rows')->count();
        $items = (clone $query)->orderBy('sort_material')->orderBy('sort_location')->orderBy('sort_type')->orderBy('target_id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $rows = $this->hydrate($panol, $items, $circulation);
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'rows' => $rows,
            'total' => $total,
            'current_page' => $page,
            'last_page' => $lastPage,
            'per_page' => $perPage,
            'from' => $total === 0 || $items->isEmpty() ? null : (($page - 1) * $perPage + 1),
            'to' => $total === 0 || $items->isEmpty() ? null : (($page - 1) * $perPage + $items->count()),
        ];
    }

    /** @return Generator<int, object> */
    public function iterate(Panol $panol, array $filters, CirculationService $circulation, int $chunkSize = 300): Generator
    {
        $chunkSize = min(1000, max(1, $chunkSize));
        $query = $this->query($panol, $filters);
        $total = DB::query()->fromSub(clone $query, 'catalog_rows')->count();
        for ($offset = 0; $offset < $total; $offset += $chunkSize) {
            $items = (clone $query)->orderBy('sort_material')->orderBy('sort_location')->orderBy('sort_type')->orderBy('target_id')
                ->offset($offset)->limit($chunkSize)->get();
            foreach ($this->hydrate($panol, $items, $circulation) as $row) {
                yield $row;
            }
        }
    }

    public function filters(array $filters): array
    {
        return [
            'q' => trim((string) ($filters['q'] ?? '')),
            'ubicacion' => $filters['ubicacion'] ?? null,
            'estado' => trim((string) ($filters['estado'] ?? '')),
        ];
    }

    private function query(Panol $panol, array $filters): Builder
    {
        $term = CatalogText::normalizeSearch(trim((string) ($filters['q'] ?? '')));
        $locationId = $filters['ubicacion'] ?? null;
        $state = trim((string) ($filters['estado'] ?? ''));
        $like = '%'.$this->escapeLike($term).'%';

        $units = DB::table('panol_unidades as pu')
            ->join('panol_materiales as pm', 'pm.id', '=', 'pu.material_id')
            ->join('panol_ubicaciones as pl', 'pl.id', '=', 'pu.ubicacion_id')
            ->where('pu.panol_id', $panol->id)->where('pm.panol_id', $panol->id)->where('pl.panol_id', $panol->id)->whereNull('pu.retirado_at')
            ->when($locationId, fn ($query) => $query->where('pu.ubicacion_id', $locationId))
            ->when($state !== '', fn ($query) => $query->where('pu.estado_material', $state))
            ->when($term !== '', function ($query) use ($like): void {
                $query->where(function ($matches) use ($like): void {
                    $matches->whereRaw("pm.busqueda_normalizada LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(REPLACE(COALESCE(pu.codigo_instituto, ''), ' ', '')) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(REPLACE(COALESCE(pu.serial, ''), ' ', '')) LIKE ? ESCAPE '!'", [$like]);
                });
            })
            ->selectRaw("'unidad' as target_type, pu.id as target_id, pm.id as material_id, COALESCE(NULLIF(pm.nombre_visible, ''), pm.categoria) as sort_material, pl.nombre as sort_location, 'unidad' as sort_type");

        $stocks = DB::table('panol_saldos as ps')
            ->join('panol_materiales as pm', 'pm.id', '=', 'ps.material_id')
            ->join('panol_ubicaciones as pl', 'pl.id', '=', 'ps.ubicacion_id')
            ->where('ps.panol_id', $panol->id)->where('pm.panol_id', $panol->id)->where('pl.panol_id', $panol->id)->whereNull('ps.retirado_at')
            ->when($locationId, fn ($query) => $query->where('ps.ubicacion_id', $locationId))
            ->when($state !== '', fn ($query) => $query->whereExists(function ($conditions) use ($state): void {
                $conditions->selectRaw('1')->from('panol_condiciones_saldo as pc')->whereColumn('pc.saldo_id', 'ps.id')->where('pc.estado_material', $state);
            }))
            ->when($term !== '', fn ($query) => $query->whereRaw("pm.busqueda_normalizada LIKE ? ESCAPE '!'", [$like]))
            ->selectRaw("'saldo' as target_type, ps.id as target_id, pm.id as material_id, COALESCE(NULLIF(pm.nombre_visible, ''), pm.categoria) as sort_material, pl.nombre as sort_location, 'saldo' as sort_type");

        return $units->unionAll($stocks);
    }

    private function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /** @param Collection<int, object> $items @return Collection<int, object> */
    private function hydrate(Panol $panol, Collection $items, CirculationService $circulation): Collection
    {
        if ($items->isEmpty()) {
            return collect();
        }

        $unitIds = $items->where('target_type', 'unidad')->pluck('target_id')->map(fn ($id) => (int) $id)->all();
        $stockIds = $items->where('target_type', 'saldo')->pluck('target_id')->map(fn ($id) => (int) $id)->all();
        $units = $unitIds === [] ? collect() : PanolUnit::query()->where('panol_id', $panol->id)->whereIn('id', $unitIds)->with(['material', 'location', 'asset'])->get()->keyBy('id');
        $stocks = $stockIds === [] ? collect() : PanolStock::query()->where('panol_id', $panol->id)->whereIn('id', $stockIds)->with(['material', 'location', 'conditions'])->get()->keyBy('id');
        $unitAvailability = $circulation->unitAvailabilityMap($units);
        $stockAvailability = $circulation->quantityAvailabilityMap($stocks);

        return $items->map(function (object $item) use ($units, $stocks, $unitAvailability, $stockAvailability): ?object {
            if ($item->target_type === 'unidad') {
                $unit = $units->get($item->target_id);
                if (! $unit) {
                    return null;
                }
                $material = $unit->material;
                $title = $material->nombre_visible ?: $material->categoria;
                $state = $unit->estado_material ?: 'Sin estado informado';
                $available = (bool) ($unitAvailability[$unit->id] ?? false);

                return (object) [
                    'tipo' => 'Unidad identificada', 'target_type' => 'unidad', 'target_id' => (int) $unit->id,
                    'material' => $title, 'detalle_material' => collect([$material->categoria, $material->marca, $material->modelo])->filter()->unique()->implode(' · '),
                    'categoria' => $material->categoria, 'marca' => $material->marca, 'modelo' => $material->modelo, 'material_id' => (int) $material->id,
                    'ubicacion_id' => (int) $unit->ubicacion_id, 'ubicacion' => $unit->location?->nombre ?? 'Sin ubicación',
                    'estado' => $state, 'estado_detalle' => $state, 'cantidad_estados' => 1, 'cantidad' => 1,
                    'codigo' => $unit->codigo_instituto, 'serial' => $unit->serial, 'disponibilidad' => $available ? 'disponible' : 'no_disponible',
                    'cantidad_disponible' => $available ? 1 : 0, 'custodia_pendiente' => $unit->activo_institucional_id !== null,
                    'detalle' => $unit->comentario,
                ];
            }

            $stock = $stocks->get($item->target_id);
            if (! $stock) {
                return null;
            }
            $material = $stock->material;
            $title = $material->nombre_visible ?: $material->categoria;
            $distribution = $stock->conditions->sortBy('estado_material')->map(fn ($condition) => [
                'estado' => $condition->estado_material ?: 'Sin estado informado', 'cantidad' => (int) $condition->cantidad,
            ])->values();
            $state = match ($distribution->count()) {
                0 => 'Sin estado informado', 1 => $distribution->first()['estado'], default => 'Varios estados',
            };
            $available = (int) ($stockAvailability[$stock->id] ?? 0);

            return (object) [
                'tipo' => 'Saldo agrupado', 'target_type' => 'saldo', 'target_id' => (int) $stock->id,
                'material' => $title, 'detalle_material' => collect([$material->categoria, $material->marca, $material->modelo])->filter()->unique()->implode(' · '),
                'categoria' => $material->categoria, 'marca' => $material->marca, 'modelo' => $material->modelo, 'material_id' => (int) $material->id,
                'ubicacion_id' => (int) $stock->ubicacion_id, 'ubicacion' => $stock->location?->nombre ?? 'Sin ubicación',
                'estado' => $state, 'estado_detalle' => $distribution->map(fn (array $entry) => $entry['cantidad'].' × '.$entry['estado'])->implode(' · ') ?: 'Sin estado informado',
                'cantidad_estados' => $distribution->count(), 'cantidad' => (int) $stock->cantidad,
                'codigo' => null, 'serial' => null, 'disponibilidad' => $available > 0 ? 'disponible' : 'no_disponible',
                'cantidad_disponible' => $available, 'custodia_pendiente' => false, 'detalle' => null,
            ];
        })->filter()->values();
    }
}
