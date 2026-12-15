<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Panol;
use App\Models\PanolImportRow;
use App\Models\PanolStockCondition;
use App\Services\AuditService;
use App\Services\Panol\CatalogQueryService;
use App\Services\Panol\CatalogXlsxExporter;
use App\Services\Panol\CatalogImportService;
use App\Services\Panol\CirculationService;
use App\Services\Panol\PanolContextService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Illuminate\View\View;

class PanolController extends Controller
{
    public function choose(Request $request, PanolContextService $contexts): View|RedirectResponse
    {
        $memberships = $contexts->membershipsFor($request->user());
        $panoles = $memberships->map(fn ($membership) => $membership->panol);
        $forceSelector = $request->boolean('selector');

        if ($memberships->count() === 1) {
            $membership = $memberships->first();
            $contexts->remember($request, $membership->panol);

            return redirect()->to($contexts->destination($membership));
        }

        if ($memberships->count() > 1 && ! $forceSelector) {
            $lastSlug = $request->session()->get('panol.context_slug');
            $lastMembership = $memberships->first(fn ($membership) => $membership->panol->slug === $lastSlug);
            if ($lastMembership) {
                $contexts->remember($request, $lastMembership->panol);

                return redirect()->to($contexts->destination($lastMembership));
            }
            if ($lastSlug !== null) {
                $request->session()->forget('panol.context_slug');
            }
        } elseif ($memberships->isEmpty()) {
            $request->session()->forget('panol.context_slug');
        }

        return view('panol.choose', ['panoles' => $panoles, 'memberships' => $memberships]);
    }

    public function selectContext(Request $request, PanolContextService $contexts): RedirectResponse
    {
        $data = $request->validate(['panol_id' => ['required', 'integer', 'min:1']]);

        return redirect()->to($contexts->select($request, $request->user(), (int) $data['panol_id']));
    }

    public function catalog(Request $request, Panol $panol, CatalogQueryService $catalogQuery, CirculationService $circulation, PanolContextService $contexts): View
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

        $page = max(1, LengthAwarePaginator::resolveCurrentPage());
        $perPage = 20;
        $result = $catalogQuery->page($panol, ['q' => $term, 'ubicacion' => $locationId, 'estado' => $state], $circulation, $page, $perPage);
        $catalog = new LengthAwarePaginator($result['rows'], $result['total'], $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => $request->query(),
        ]);

        $locations = $panol->locations()->where('activo', true)->orderBy('nombre')->get();
        $states = collect([
            ...$panol->units()->whereNull('retirado_at')->whereNotNull('estado_material')->distinct()->orderBy('estado_material')->pluck('estado_material')->all(),
            ...PanolStockCondition::query()->whereHas('stock', fn ($query) => $query->where('panol_id', $panol->id)->whereNull('retirado_at'))->whereNotNull('estado_material')->distinct()->orderBy('estado_material')->pluck('estado_material')->all(),
        ])->unique()->values();

        $contextCount = $contexts->membershipsFor($request->user())->count();

        return view('panol.catalog', compact('panol', 'catalog', 'locations', 'states', 'term', 'locationId', 'state', 'contextCount'));
    }

    public function searchCatalog(Request $request, Panol $panol, CatalogQueryService $catalogQuery, CirculationService $circulation)
    {
        Gate::authorize('panol.consultar', $panol);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'ubicacion' => ['nullable', 'integer'],
            'estado' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $result = $catalogQuery->page($panol, $filters, $circulation, $page, 20);

        return response()->json([
            'rows' => $result['rows'],
            'pagination' => [
                'total' => $result['total'],
                'current_page' => $result['current_page'],
                'last_page' => $result['last_page'],
                'per_page' => $result['per_page'],
                'from' => $result['from'],
                'to' => $result['to'],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function exportCatalog(Request $request, Panol $panol, CatalogQueryService $catalogQuery, CirculationService $circulation, CatalogXlsxExporter $exporter, AuditService $audit)
    {
        Gate::authorize('panol.descargar', $panol);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'ubicacion' => ['nullable', 'integer'],
            'estado' => ['nullable', 'string', 'max:120'],
        ]);
        $createdFile = null;
        try {
            $export = DB::transaction(function () use ($request, $panol, $catalogQuery, $circulation, $exporter, $audit, $filters, &$createdFile): array {
                $panol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('panol.descargar', $panol);
                $createdFile = $exporter->create($catalogQuery->iterate($panol, $filters, $circulation));
                $audit->record(
                    $request->user(), 'exportar', 'panol_catalogo', null,
                    after: ['filas' => $createdFile['rows'], 'filtros' => $catalogQuery->filters($filters), 'formato' => 'xlsx'],
                    reason: 'Exportación autorizada del catálogo filtrado.', notify: false, panolId: $panol->id,
                );

                return $createdFile;
            });
        } catch (Throwable $exception) {
            if (is_array($createdFile) && isset($createdFile['path'])) {
                @unlink($createdFile['path']);
            }

            throw $exception;
        }

        return response()->download($export['path'], 'catalogo-'.$panol->slug.'-'.now()->format('Ymd-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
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
        $import = DB::transaction(function () use ($panol, $uuid, $audit) {
            $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('panol.descargar', $lockedPanol);
            $import = $lockedPanol->imports()->where('uuid', $uuid)->firstOrFail();
            $expectedPrefix = 'panol/'.$lockedPanol->id.'/imports/';
            abort_unless(str_starts_with($import->archivo_ruta, $expectedPrefix) && str_ends_with($import->archivo_ruta, '.xlsx') && Storage::disk('local')->exists($import->archivo_ruta), 404);
            $audit->record(request()->user(), 'descargar', 'panol_importacion', $import->id, after: ['tipo' => 'archivo_original'], reason: 'Descarga autorizada del archivo privado de importación.', notify: false, panolId: $lockedPanol->id);

            return $import;
        });

        return Storage::disk('local')->download($import->archivo_ruta, $import->archivo_nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function materialDetail(object $material): string
    {
        return collect([$material->marca, $material->modelo])->filter()->implode(' · ');
    }
}
