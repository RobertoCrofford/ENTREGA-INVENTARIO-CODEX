<?php

namespace App\Http\Controllers;

use App\Models\Panol;
use App\Models\PanolCatalogOperation;
use App\Services\Panol\CatalogManagementService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PanolCatalogOperationController extends Controller
{
    public function preview(Request $request, Panol $panol, CatalogManagementService $catalog): JsonResponse
    {
        Gate::authorize('panol.gestionar_catalogo', $panol);
        $validated = $request->validate([
            'accion' => ['required', 'string', Rule::in(['editar', 'renombrar', 'ajustar_cantidad', 'dar_baja', 'edit', 'rename', 'adjust_quantity', 'retire'])],
            'objetivos' => ['required', 'array', 'min:1', 'max:200'],
            'objetivos.*.type' => ['required', 'string', Rule::in(['unidad', 'saldo', 'unit', 'stock'])],
            'objetivos.*.id' => ['required', 'integer', 'min:1'],
            'cambios' => ['sometimes', 'array'],
            'motivo' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $operation = $catalog->preview(
                $panol,
                $request->user(),
                $validated['accion'],
                $validated['objetivos'],
                $validated['cambios'] ?? [],
                $validated['motivo'],
            );
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'uuid' => $operation->uuid,
            'estado' => $operation->estado,
            'alcance' => $operation->alcance_json,
            'confirm_url' => route('panoles.catalog.operations.confirm', [$panol, $operation->uuid]),
        ], $operation->estado === 'blocked' ? 409 : 201);
    }

    public function confirm(Request $request, Panol $panol, string $uuid, CatalogManagementService $catalog): JsonResponse
    {
        Gate::authorize('panol.gestionar_catalogo', $panol);
        $operation = PanolCatalogOperation::query()->where('panol_id', $panol->id)->where('uuid', $uuid)->firstOrFail();

        try {
            $result = $catalog->confirm($panol, $operation, $request->user());
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $status = $result['status'] === 'confirmed' ? 200 : 409;

        return response()->json([
            'uuid' => $result['operation']->uuid,
            'estado' => $result['status'],
            'idempotente' => $result['idempotent'],
            'alcance' => $result['operation']->alcance_json,
        ], $status);
    }
}
