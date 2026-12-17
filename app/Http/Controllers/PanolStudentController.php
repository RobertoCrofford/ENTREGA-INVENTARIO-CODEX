<?php

namespace App\Http\Controllers;

use App\Models\Panol;
use App\Models\PanolLoan;
use App\Models\PanolLoanItem;
use App\Models\PanolStudent;
use App\Services\Panol\CirculationService;
use App\Services\Panol\PanolContextService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class PanolStudentController extends Controller
{
    public function index(Request $request, Panol $panol, PanolContextService $contexts): View
    {
        Gate::authorize('panol.operar_prestamos', $panol);

        return view('panol.students', [
            'panol' => $panol,
            'contextCount' => $contexts->membershipsFor($request->user())->count(),
            'rutValue' => '',
            'resultState' => null,
            'errorMessage' => null,
            'student' => null,
            'loans' => collect(),
            'openLoanCount' => 0,
            'overdueLoanCount' => 0,
        ]);
    }

    public function search(Request $request, Panol $panol, CirculationService $circulation, PanolContextService $contexts): View
    {
        Gate::authorize('panol.operar_prestamos', $panol);

        $rut = $request->input('rut');
        $rutValue = is_string($rut) && mb_strlen($rut) <= 20 ? trim($rut) : '';
        $viewData = [
            'panol' => $panol,
            'contextCount' => $contexts->membershipsFor($request->user())->count(),
            'rutValue' => $rutValue,
            'resultState' => 'not-found',
            'errorMessage' => null,
            'student' => null,
            'loans' => collect(),
            'openLoanCount' => 0,
            'overdueLoanCount' => 0,
        ];

        if (! is_string($rut) || trim($rut) === '' || mb_strlen($rut) > 20) {
            $viewData['resultState'] = 'invalid';
            $viewData['errorMessage'] = 'Ingresa un RUT válido para buscar en este pañol.';

            return view('panol.students', $viewData);
        }

        try {
            $student = $circulation->findStudent($panol, $rut);
        } catch (DomainException) {
            $viewData['resultState'] = 'invalid';
            $viewData['errorMessage'] = 'Ingresa un RUT válido para buscar en este pañol.';

            return view('panol.students', $viewData);
        }

        if (! $student) {
            return view('panol.students', $viewData);
        }

        $nowUtc = $circulation->now()->utc();
        $loans = PanolLoan::query()
            ->where('panol_id', $panol->id)
            ->where('alumno_id', $student->id)
            ->where('estado', 'open')
            ->with(['items' => fn ($query) => $query->whereColumn('devuelta', '<', 'cantidad')->orderBy('id')])
            ->orderBy('vence_at')
            ->get()
            ->map(function (PanolLoan $loan) use ($nowUtc): array {
                $due = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $loan->getRawOriginal('vence_at'), 'UTC');

                return [
                    'vence' => $due->setTimezone('America/Santiago')->format('d-m-Y · H:i'),
                    'vencido' => $due->lessThanOrEqualTo($nowUtc),
                    'items' => $loan->items->map(fn (PanolLoanItem $item): array => [
                        'material' => $item->material_snapshot,
                        'ubicacion' => $item->ubicacion_snapshot,
                        'cantidad' => $item->cantidad - $item->devuelta,
                    ])->all(),
                ];
            });
        $viewData['resultState'] = 'found';
        $viewData['student'] = $student;
        $viewData['loans'] = $loans;
        $viewData['openLoanCount'] = $loans->count();
        $viewData['overdueLoanCount'] = $loans->where('vencido', true)->count();
        $viewData['rutDisplay'] = $this->formatRut($student->rut_cifrado);

        return view('panol.students', $viewData);
    }

    private function formatRut(string $normalized): string
    {
        $body = substr($normalized, 0, -1);
        $checkDigit = substr($normalized, -1);
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $body) ?? $body;

        return $grouped.'-'.$checkDigit;
    }
}
