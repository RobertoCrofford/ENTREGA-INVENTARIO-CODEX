<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Panol;
use App\Models\PanolImportRow;
use App\Models\PanolStockCondition;
use App\Services\AuditService;
use App\Services\Panol\CatalogImportService;
use App\Services\Panol\CirculationService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class PanolController extends Controller
{
    public function choose(Request $request): View
    {
        Gate::authorize('panol.tiene-acceso');
        $panoles = Panol::query()->where('activo', true)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $request->user()->id)->where('puede_consultar', true))
            ->orderBy('nombre')->get();

        return view('panol.choose', compact('panoles'));
    }

    public function catalog(Request $request, Panol $panol, CirculationService $circulation): View
    {
        Gate::authorize('panol.consultar', $panol);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'ubicacion' => ['nullable', 'integer'],
            'estado' => ['nullable', 'string', 'max:120'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $locationId = $filters['ubicacion'] ?? null;
        $state = trim((string) ($filters['estado'] ?? ''));

        $unitsQuery = $panol->units()->whereNull('retirado_at')->with(['material', 'location', 'asset']);
        if ($locationId) {
            $unitsQuery->where('ubicacion_id', $locationId);
        }
        if ($state !== '') {
            $unitsQuery->where('estado_material', $state);
        }
        if ($term !== '') {
            $unitsQuery->where(function ($query) use ($term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->whereRaw('LOWER(codigo_instituto) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(serial) LIKE ?', [$like])
                    ->orWhereHas('material', fn ($material) => $material->whereRaw('LOWER(categoria) LIKE ?', [$like])->orWhereRaw('LOWER(marca) LIKE ?', [$like])->orWhereRaw('LOWER(modelo) LIKE ?', [$like]));
            });
        }

        $stocksQuery = $panol->stocks()->whereNull('retirado_at')->with(['material', 'location', 'conditions']);
        if ($locationId) {
            $stocksQuery->where('ubicacion_id', $locationId);
        }
        if ($state !== '') {
            $stocksQuery->whereHas('conditions', fn ($query) => $query->where('estado_material', $state));
        }
        if ($term !== '') {
            $stocksQuery->whereHas('material', function ($query) use ($term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->whereRaw('LOWER(categoria) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(marca) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(modelo) LIKE ?', [$like]);
            });
        }

        $rows = collect();
        $unitRecords = $unitsQuery->limit(10_001)->get();
        $stockRecords = $stocksQuery->limit(10_001)->get();
        $unitAvailability = $circulation->unitAvailabilityMap($unitRecords);
        $stockAvailability = $circulation->quantityAvailabilityMap($stockRecords);
        foreach ($unitRecords as $unit) {
            $unitState = $unit->estado_material ?: 'Sin estado informado';
            $rows->push((object) [
                'tipo' => 'Unidad',
                'registro_id' => $unit->id,
                'material' => $unit->material->categoria,
                'detalle_material' => $this->materialDetail($unit->material),
                'categoria' => $unit->material->categoria,
                'ubicacion' => $unit->location->nombre,
                'estado' => $unitState,
                'estado_detalle' => $unitState,
                'cantidad_estados' => 1,
                'cantidad' => 1,
                'codigo' => $unit->codigo_instituto,
                'serial' => $unit->serial,
                'disponibilidad' => ($unitAvailability[$unit->id] ?? false) ? 'disponible' : 'no_disponible',
                'custodia_pendiente' => $unit->activo_institucional_id !== null,
                'detalle' => $unit->comentario,
            ]);
        }
        foreach ($stockRecords as $stock) {
            $stateDistribution = $stock->conditions->sortBy('estado_material')->map(fn (object $item) => [
                'estado' => $item->estado_material ?: 'Sin estado informado',
                'cantidad' => (int) $item->cantidad,
            ])->values();
            $stateLabel = match ($stateDistribution->count()) {
                0 => 'Sin estado informado',
                1 => $stateDistribution->first()['estado'],
                default => 'Varios estados',
            };
            $rows->push((object) [
                'tipo' => 'Cantidad',
                'registro_id' => $stock->id,
                'material' => $stock->material->categoria,
                'detalle_material' => $this->materialDetail($stock->material),
                'categoria' => $stock->material->categoria,
                'ubicacion' => $stock->location->nombre,
                'estado' => $stateLabel,
                'estado_detalle' => $stateDistribution->map(fn (array $item) => $item['cantidad'].' × '.$item['estado'])->implode(' · ') ?: 'Sin estado informado',
                'cantidad_estados' => $stateDistribution->count(),
                'cantidad' => $stock->cantidad,
                'codigo' => null,
                'serial' => null,
                'disponibilidad' => ($stockAvailability[$stock->id] ?? 0) > 0 ? 'disponible' : 'no_disponible',
                'cantidad_disponible' => $stockAvailability[$stock->id] ?? 0,
                'custodia_pendiente' => false,
                'detalle' => null,
            ]);
        }
        $rows = $rows->sortBy(fn (object $row) => mb_strtolower($row->material.'|'.$row->ubicacion.'|'.$row->tipo))->values();
        $page = max(1, LengthAwarePaginator::resolveCurrentPage());
        $perPage = 20;
        $catalog = new LengthAwarePaginator($rows->forPage($page, $perPage), $rows->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => $request->query(),
        ]);

        $locations = $panol->locations()->where('activo', true)->orderBy('nombre')->get();
        $states = collect([
            ...$panol->units()->whereNull('retirado_at')->whereNotNull('estado_material')->distinct()->orderBy('estado_material')->pluck('estado_material')->all(),
            ...PanolStockCondition::query()->whereHas('stock', fn ($query) => $query->where('panol_id', $panol->id)->whereNull('retirado_at'))->whereNotNull('estado_material')->distinct()->orderBy('estado_material')->pluck('estado_material')->all(),
        ])->unique()->values();

        return view('panol.catalog', compact('panol', 'catalog', 'locations', 'states', 'term', 'locationId', 'state'));
    }

    public function imports(Request $request, Panol $panol): View
    {
        Gate::authorize('panol.consultar', $panol);
        $imports = $panol->imports()->with('creator')->latest()->paginate(15);

        return view('panol.imports', compact('panol', 'imports'));
    }

    public function preview(Request $request, Panol $panol, CatalogImportService $imports): RedirectResponse
    {
        Gate::authorize('panol.importar', $panol);
        $validated = $request->validate(['archivo' => ['required', 'file', 'mimes:xlsx', 'max:10240']]);

        try {
            $import = $imports->preview($panol, $validated['archivo'], $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['archivo' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('panoles.imports.show', [$panol, $import->uuid])->with('success', 'Archivo cargado para revisión. La vista previa no modifica existencias.');
    }

    public function showImport(Panol $panol, string $uuid): View
    {
        Gate::authorize('panol.consultar', $panol);
        $import = $panol->imports()->where('uuid', $uuid)->with(['confirmer', 'rows' => fn ($query) => $query->orderBy('fila')])->firstOrFail();
        $assetIds = $import->rows->flatMap(fn (PanolImportRow $row) => $row->activos_candidatos_json ?? [])->unique()->values();
        $assets = $assetIds->isEmpty() ? collect() : Asset::query()->whereIn('id', $assetIds)->get(['id', 'activo_fijo', 'numero_serie', 'marca', 'modelo'])->keyBy('id');

        return view('panol.review', compact('panol', 'import', 'assets'));
    }

    public function resolve(Request $request, Panol $panol, string $uuid, int $row, CatalogImportService $imports): RedirectResponse
    {
        Gate::authorize('panol.confirmar', $panol);
        $validated = $request->validate([
            'accion' => ['required', 'string', 'in:confirm_numeric_identifier,acknowledge_repeated_serial,link_asset,not_same_asset,approve_unit_update,preserve_existing_stock'],
            'activo_id' => ['nullable', 'integer'],
        ]);
        $import = $panol->imports()->where('uuid', $uuid)->firstOrFail();
        $importRow = $import->rows()->whereKey($row)->firstOrFail();

        try {
            $imports->resolve($import, $importRow, $validated['accion'], $request->user(), $validated['activo_id'] ?? null);
        } catch (DomainException $exception) {
            return back()->withErrors(['revision' => $exception->getMessage()]);
        }

        return back()->with('success', 'La revisión quedó registrada. Se volvió a evaluar el lote.');
    }

    public function confirm(Request $request, Panol $panol, string $uuid, CatalogImportService $imports): RedirectResponse
    {
        Gate::authorize('panol.confirmar', $panol);
        $import = $panol->imports()->where('uuid', $uuid)->firstOrFail();
        $result = $imports->confirm($import, $request->user());

        return redirect()->route('panoles.imports.show', [$panol, $uuid])->with(
            $result['status'] === 'confirmed' ? 'success' : 'warning',
            $result['status'] === 'confirmed' ? 'La carga del catálogo fue confirmada.' : 'El lote requiere una nueva revisión y no modificó existencias.'
        );
    }

    public function download(Panol $panol, string $uuid, AuditService $audit)
    {
        Gate::authorize('panol.descargar', $panol);
        $import = $panol->imports()->where('uuid', $uuid)->firstOrFail();
        $expectedPrefix = 'panol/'.$panol->id.'/imports/';
        abort_unless(str_starts_with($import->archivo_ruta, $expectedPrefix) && str_ends_with($import->archivo_ruta, '.xlsx') && Storage::disk('local')->exists($import->archivo_ruta), 404);
        $audit->record(request()->user(), 'descargar', 'panol_importacion', $import->id, after: ['tipo' => 'archivo_original'], reason: 'Descarga autorizada del archivo privado de importación.', notify: false, panolId: $panol->id);

        return Storage::disk('local')->download($import->archivo_ruta, $import->archivo_nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function materialDetail(object $material): string
    {
        return collect([$material->marca, $material->modelo])->filter()->implode(' · ');
    }
}
