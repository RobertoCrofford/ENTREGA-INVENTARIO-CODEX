<?php

namespace App\Http\Controllers;

use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLoan;
use App\Models\PanolLoanItem;
use App\Models\PanolStock;
use App\Models\PanolStudent;
use App\Models\PanolUnit;
use App\Services\Panol\CirculationService;
use App\Services\Panol\PanolContextService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PanolCirculationController extends Controller
{
    public function index(Request $request, Panol $panol, CirculationService $circulation, PanolContextService $contexts): View
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $canOperate = $request->user()->can('panol.operar_prestamos', $panol);
        $allUnits = $canOperate ? $panol->units()->with(['material', 'location'])->orderBy('id')->get() : collect();
        $unitAvailability = $circulation->unitAvailabilityMap($allUnits);
        $units = $allUnits->filter(fn (PanolUnit $unit) => $unitAvailability[$unit->id] ?? false)->values();
        $allStocks = $canOperate ? $panol->stocks()->with(['material', 'location'])->where('disponibilidad', 'disponible')->orderBy('id')->get() : collect();
        $stockAvailability = $circulation->quantityAvailabilityMap($allStocks);
        $stocks = $allStocks->map(function (PanolStock $stock) use ($stockAvailability): PanolStock {
            $stock->setAttribute('available_quantity', $stockAvailability[$stock->id] ?? 0);

            return $stock;
        })
            ->filter(fn (PanolStock $stock) => $stock->available_quantity > 0)->values();
        $openLoans = PanolLoan::query()->where('panol_id', $panol->id)->where('estado', 'open')->with(['student', 'items.unit.material', 'items.unit.location', 'items.stock.material', 'items.stock.location', 'items'])
            ->orderBy('vence_at')->get();
        $canResolveIncidents = $request->user()->can('panol.resolver_incidencias', $panol);
        $incidents = $canResolveIncidents
            ? PanolIncident::query()->where('panol_id', $panol->id)->where('estado', 'open')
                ->with(['item.loan.student', 'item.unit.material', 'item.stock.material'])->orderBy('created_at')->get()
            : collect();
        $locations = $panol->locations()->where('activo', true)->orderBy('nombre')->get();
        $defaultDue = $circulation->now()->addDay()->setTime(18, 0)->format('d-m-Y H:i');
        $idempotencyKey = (string) Str::uuid();
        $serverNow = $circulation->now()->format('Y-m-d\TH:i:sP');
        $activeMode = $request->query('modo') === 'devolver' ? 'devolver' : 'prestar';

        $contextCount = $contexts->membershipsFor($request->user())->count();

        return view('panol.circulation', compact('panol', 'units', 'stocks', 'openLoans', 'incidents', 'locations', 'defaultDue', 'idempotencyKey', 'serverNow', 'activeMode', 'canOperate', 'canResolveIncidents', 'contextCount'));
    }

    public function lookupStudent(Request $request, Panol $panol, CirculationService $circulation): JsonResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate(['rut' => ['required', 'string', 'max:20']]);
        try {
            $student = $circulation->findStudent($panol, $data['rut']);
        } catch (DomainException) {
            return response()->json(['message' => 'No se encontró un alumno con ese RUT válido en este pañol.'], 422);
        }
        if (! $student) {
            return response()->json(['found' => false]);
        }
        // Read the count and deadline from the same cohort in one statement.
        $overdue = PanolLoanItem::query()->join('panol_prestamos', 'panol_prestamos.id', '=', 'panol_prestamo_items.prestamo_id')
            ->where('panol_prestamos.panol_id', $panol->id)->where('panol_prestamos.alumno_id', $student->id)
            ->where('panol_prestamos.estado', 'open')
            ->where('panol_prestamos.vence_at', '<=', $circulation->now()->utc()->format('Y-m-d H:i:s'))
            ->whereColumn('panol_prestamo_items.devuelta', '<', 'panol_prestamo_items.cantidad')
            ->selectRaw('SUM(panol_prestamo_items.cantidad - panol_prestamo_items.devuelta) AS remaining, MIN(panol_prestamos.vence_at) AS earliest')
            ->toBase()->first();
        $overdueCount = (int) ($overdue->remaining ?? 0);
        $overdueDue = $overdueCount > 0
            ? CarbonImmutable::createFromFormat('Y-m-d H:i:s', $overdue->earliest, 'UTC')->setTimezone('America/Santiago')->format('d-m-Y · H:i')
            : null;

        return response()->json([
            'found' => true,
            'student' => ['id' => $student->id, 'name' => $student->nombre, 'rut' => $student->rut_cifrado],
            'overdue' => $overdueCount > 0,
            'overdue_remaining_count' => $overdueCount,
            'overdue_due' => $overdueDue,
        ]);
    }

    public function lookupOpenLoans(Request $request, Panol $panol, CirculationService $circulation): JsonResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate([
            'rut' => ['nullable', 'required_without:codigo', 'string', 'max:20'],
            'codigo' => ['nullable', 'required_without:rut', 'string', 'max:120'],
        ]);
        $rut = trim((string) ($data['rut'] ?? ''));
        $code = trim((string) ($data['codigo'] ?? ''));
        if (($rut === '') === ($code === '')) {
            return response()->json(['message' => 'Busca por RUT del alumno o por código/material.'], 422);
        }

        $student = null;
        $query = PanolLoan::query()->where('panol_id', $panol->id)->where('estado', 'open')
            ->whereHas('items', fn ($items) => $items->whereColumn('devuelta', '<', 'cantidad'));
        if ($rut !== '') {
            try {
                $student = $circulation->findStudent($panol, $rut);
            } catch (DomainException) {
                return response()->json(['message' => 'Ingresa un RUT válido para este pañol.'], 422);
            }
            if (! $student) {
                return response()->json(['found' => false, 'loans' => []]);
            }
            $query->where('alumno_id', $student->id);
        } else {
            $term = mb_strtolower($code);
            $query->whereHas('items', function ($items) use ($term): void {
                $items->whereColumn('devuelta', '<', 'cantidad')
                    ->where(function ($match) use ($term): void {
                        $match->whereRaw('LOWER(COALESCE(codigo_snapshot, \'\')) LIKE ?', ['%'.$term.'%'])
                            ->orWhereRaw('LOWER(COALESCE(serial_snapshot, \'\')) LIKE ?', ['%'.$term.'%'])
                            ->orWhereRaw('LOWER(material_snapshot) LIKE ?', ['%'.$term.'%']);
                    });
            });
        }

        $nowUtc = $circulation->now()->utc();
        $loans = $query->with(['student', 'items'])->orderBy('vence_at')->limit(30)->get()->map(function (PanolLoan $loan) use ($nowUtc, $panol): array {
            $due = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $loan->vence_at, 'UTC')->setTimezone('America/Santiago');
            $items = $loan->items->filter(fn (PanolLoanItem $item) => $item->devuelta < $item->cantidad)->values()->map(fn (PanolLoanItem $item): array => [
                'material' => $item->material_snapshot,
                'ubicacion' => $item->ubicacion_snapshot,
                'codigo' => $item->codigo_snapshot,
                'serial' => $item->serial_snapshot,
                'cantidad' => $item->cantidad - $item->devuelta,
            ])->all();

            return [
                'id' => $loan->id,
                'alumno' => $loan->student->nombre,
                'vence_at' => $due->format('d-m-Y · H:i'),
                'vencido' => $due->utc()->lessThanOrEqualTo($nowUtc),
                'items' => $items,
                'return_url' => route('panoles.circulation.returns.store', [$panol, $loan]),
            ];
        });

        return response()->json([
            'found' => $loans->isNotEmpty(),
            'student' => $student ? ['name' => $student->nombre] : null,
            'loans' => $loans,
        ]);
    }

    public function registerStudent(Request $request, Panol $panol, CirculationService $circulation): JsonResponse|RedirectResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate(['rut' => ['required', 'string', 'max:20'], 'nombre' => ['required', 'string', 'max:180']]);
        try {
            $student = $circulation->registerStudent($panol, $request->user(), $data['rut'], $data['nombre']);
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['alumno' => $exception->getMessage()]);
        }

        return $request->expectsJson()
            ? response()->json(['found' => true, 'created' => true, 'student' => ['id' => $student->id, 'name' => $student->nombre, 'rut' => $student->rut_cifrado]], 201)
            : back()->with('success', 'Alumno registrado para este pañol.');
    }

    public function checkout(Request $request, Panol $panol, CirculationService $circulation): JsonResponse|RedirectResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate([
            'alumno_id' => ['required', 'integer'], 'vence_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'idempotency_key' => ['required', 'uuid'], 'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.tipo' => ['required', 'in:unidad,saldo'], 'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $student = PanolStudent::query()->where('panol_id', $panol->id)->whereKey($data['alumno_id'])->firstOrFail();
        try {
            $loan = $circulation->checkout($panol, $student, $request->user(), $data['vence_at'], $data['idempotency_key'], $data['items']);
        } catch (DomainException $exception) {
            return $request->expectsJson() ? response()->json(['message' => $exception->getMessage()], 409) : back()->withErrors(['prestamo' => $exception->getMessage()])->withInput();
        }

        return $request->expectsJson() ? response()->json(['id' => $loan->id, 'status' => $loan->estado], 201)
            : redirect()->route('panoles.circulation.index', $panol)->with('success', 'Préstamo registrado. Entrega el material indicado al alumno.');
    }

    public function history(Request $request, Panol $panol): View
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $filters = $request->validate(['material' => ['nullable', 'string', 'max:120']]);
        $materialTerm = isset($filters['material']) ? trim($filters['material']) : null;
        $materialTerm = $materialTerm === '' ? null : $materialTerm;
        $query = PanolLoan::query()->where('panol_id', $panol->id)->with(['student', 'items.unit.material', 'items.stock.material']);
        $query->with('items.incidents');
        if ($request->filled('alumno')) {
            $query->where('alumno_id', (int) $request->input('alumno'));
        }
        if ($request->input('estado') === 'vencido') {
            $query->where('estado', 'open')->where('vence_at', '<=', now('UTC')->format('Y-m-d H:i:s'));
        }
        if ($materialTerm !== null && trim($materialTerm) !== '') {
            $term = mb_strtolower(trim($materialTerm));
            $query->whereHas('items', function ($items) use ($term): void {
                $items->whereRaw('LOWER(material_snapshot) LIKE ?', ['%'.$term.'%'])
                    ->orWhereHas('unit.material', fn ($materials) => $materials->whereRaw('LOWER(categoria) LIKE ?', ['%'.$term.'%'])->orWhereRaw('LOWER(marca) LIKE ?', ['%'.$term.'%'])->orWhereRaw('LOWER(modelo) LIKE ?', ['%'.$term.'%']))
                    ->orWhereHas('stock.material', fn ($materials) => $materials->whereRaw('LOWER(categoria) LIKE ?', ['%'.$term.'%'])->orWhereRaw('LOWER(marca) LIKE ?', ['%'.$term.'%'])->orWhereRaw('LOWER(modelo) LIKE ?', ['%'.$term.'%']));
            });
        }
        $loans = $query->latest()->paginate(20)->withQueryString();

        return view('panol.circulation-history', compact('panol', 'loans', 'materialTerm'));
    }

    public function historyByMaterial(Request $request, Panol $panol): RedirectResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate(['material' => ['required', 'string', 'max:120']]);

        return redirect()->route('panoles.circulation.history', [$panol, 'material' => trim($data['material'])]);
    }

    public function historyByRut(Request $request, Panol $panol, CirculationService $circulation): RedirectResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate(['rut' => ['required', 'string', 'max:20']]);
        try {
            $student = $circulation->findStudent($panol, $data['rut']);
        } catch (DomainException) {
            return back()->withErrors(['rut_busqueda' => 'No se encontró historial con ese RUT válido.']);
        }

        return $student ? redirect()->route('panoles.circulation.history', [$panol, 'alumno' => $student->id])
            : back()->withErrors(['rut_busqueda' => 'No se encontró historial con ese RUT válido.']);
    }

    public function returnLoan(Request $request, Panol $panol, PanolLoan $loan, CirculationService $circulation): JsonResponse|RedirectResponse
    {
        Gate::authorize('panol.operar_prestamos', $panol);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid'], 'condicion' => ['required', 'in:utilizable,incidencia'], 'detalle' => ['nullable', 'string', 'max:500']]);
        try {
            $circulation->returnLoan($panol, $loan, $request->user(), $data['idempotency_key'], $data['condicion'], $data['detalle'] ?? null);
        } catch (DomainException $exception) {
            return $request->expectsJson() ? response()->json(['message' => $exception->getMessage()], 409) : back()->withErrors(['devolucion' => $exception->getMessage()]);
        }

        return $request->expectsJson() ? response()->json(['status' => 'returned']) : back()->with('success', 'Devolución registrada y disponibilidad actualizada.');
    }

    public function resolveIncident(Request $request, Panol $panol, PanolIncident $incident, CirculationService $circulation): RedirectResponse
    {
        Gate::authorize('panol.resolver_incidencias', $panol);
        $data = $request->validate(['resolucion' => ['required', 'string', 'max:500'], 'confirma_utilizable' => ['accepted']]);
        try {
            $circulation->resolveIncident($panol, $incident, $request->user(), $data['resolucion'], true);
        } catch (DomainException $exception) {
            return back()->withErrors(['incidencia' => $exception->getMessage()]);
        }

        return back()->with('success', 'Incidencia resuelta; se recalculó la disponibilidad vigente.');
    }
}
