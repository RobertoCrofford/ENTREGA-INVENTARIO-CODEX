<?php

namespace App\Http\Controllers;

use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLoan;
use App\Models\PanolMembership;
use App\Models\User;
use App\Services\Panol\PanolAdministrationService;
use App\Services\Panol\PanolContextService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class PanolAdministrationController extends Controller
{
    public function index(Request $request, PanolAdministrationService $administration, PanolContextService $contexts): View
    {
        $canManage = Gate::allows('panol.administrar');
        $canViewAudit = Gate::allows('ver-bitacora');
        abort_unless($canManage || $canViewAudit, 403);

        $filters = $request->validate([
            'panol_id' => ['nullable', 'integer', 'exists:panoles,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'accion' => ['nullable', 'string', 'max:80'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);

        $panoles = Panol::query()->with('locations')->withCount(['memberships', 'locations'])->orderByDesc('activo')->orderBy('nombre')->get();
        $openLoanCounts = PanolLoan::query()->select('panol_id')->selectRaw('COUNT(*) as total')->where('estado', 'open')->groupBy('panol_id')->pluck('total', 'panol_id');
        $openIncidentCounts = PanolIncident::query()->select('panol_id')->selectRaw('COUNT(*) as total')->where('estado', 'open')->groupBy('panol_id')->pluck('total', 'panol_id');

        foreach ($panoles as $panol) {
            $panol->setAttribute('prestamos_abiertos', (int) ($openLoanCounts[$panol->id] ?? 0));
            $panol->setAttribute('incidencias_abiertas', (int) ($openIncidentCounts[$panol->id] ?? 0));
            $panol->setAttribute('archive_allowed', $panol->activo && $panol->prestamos_abiertos === 0 && $panol->incidencias_abiertas === 0);
        }

        $selectedPanolId = $request->has('panol_id')
            ? ($filters['panol_id'] ?? null)
            : ($panoles->firstWhere('activo', true)?->id ?? $panoles->first()?->id);
        $selectedPanol = $selectedPanolId ? $panoles->firstWhere('id', (int) $selectedPanolId) : null;
        $memberships = $selectedPanol && $canManage
            ? PanolMembership::query()->with('user.rol')->where('panol_id', $selectedPanol->id)->orderBy('user_id')->get()
            : collect();
        $activeUsers = $canManage
            ? User::query()->where('activo', true)->with('rol')->orderBy('name')->get(['id', 'name', 'username', 'rol_id'])
            : collect();

        $events = $canViewAudit
            ? $this->auditEvents($filters, $selectedPanolId)->paginate(20, ['bitacora.*', 'users.name as actor_name', 'users.username as actor_username'], 'eventos')->withQueryString()
            : DB::table('bitacora')->whereRaw('1 = 0')->paginate(20, ['*'], 'eventos');

        if ($canViewAudit) {
            $events->getCollection()->transform(fn (object $event): object => $this->presentEvent($event));
        }

        $contextMemberships = $contexts->membershipsFor($request->user());
        $contextSlug = $request->session()->get('panol.context_slug');
        $context = $contextMemberships->first(fn (PanolMembership $membership): bool => $membership->panol->slug === $contextSlug)
            ?? ($contextMemberships->count() === 1 ? $contextMemberships->first() : null);

        return view('panol.administration', [
            'panoles' => $panoles,
            'memberships' => $memberships->map(function (PanolMembership $membership) use ($administration): PanolMembership {
                $membership->setAttribute('profile_label', $administration->profileLabel($membership));

                return $membership;
            }),
            'activeUsers' => $activeUsers,
            'profiles' => $administration->profiles(),
            'selectedPanol' => $selectedPanol,
            'selectedPanolId' => $selectedPanolId,
            'events' => $events,
            'filters' => $filters,
            'canManage' => $canManage,
            'canViewAudit' => $canViewAudit,
            'contextPanol' => $context?->panol,
            'contextCount' => $contextMemberships->count(),
        ]);
    }

    public function storePanol(Request $request, PanolAdministrationService $administration): RedirectResponse
    {
        Gate::authorize('panol.administrar');
        $data = $request->validate(['nombre' => ['required', 'string', 'max:160']]);

        try {
            $panol = $administration->createPanol($data['nombre'], $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['nombre' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('panoles.admin.index', ['panol_id' => $panol->id])->with('success', 'Pañol creado. No se asignaron accesos operativos automáticamente.');
    }

    public function assignProfile(Request $request, Panol $panol, PanolAdministrationService $administration): RedirectResponse
    {
        Gate::authorize('panol.administrar');
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'perfil' => ['required', 'string', 'in:consulta,catalogo,importacion,confirmacion,encargado'],
        ]);

        try {
            $administration->assignProfile($panol, (int) $data['user_id'], $data['perfil'], $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['perfil' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('panoles.admin.index', ['panol_id' => $panol->id])->with('success', 'Perfil asignado y registrado en bitácora.');
    }

    public function revokeProfile(Panol $panol, User $user, PanolAdministrationService $administration): RedirectResponse
    {
        Gate::authorize('panol.administrar');

        try {
            $administration->revokeProfile($panol, $user->id, request()->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['membresia' => $exception->getMessage()]);
        }

        return redirect()->route('panoles.admin.index', ['panol_id' => $panol->id])->with('success', 'Acceso revocado. El pañol comprobará la membresía en la siguiente solicitud.');
    }

    public function archive(Panol $panol, PanolAdministrationService $administration): RedirectResponse
    {
        Gate::authorize('panol.administrar');

        try {
            $administration->archive($panol, request()->user());
        } catch (DomainException $exception) {
            return redirect()->route('panoles.admin.index', ['panol_id' => $panol->id])
                ->withErrors(['archivo' => $exception->getMessage()])->withInput(['_panel' => 'archive']);
        }

        return redirect()->route('panoles.admin.index', ['panol_id' => $panol->id])->with('success', 'Pañol archivado. Se conservan sus préstamos, catálogo y bitácora.');
    }

    private function auditEvents(array $filters, int|string|null $selectedPanolId)
    {
        $query = DB::table('bitacora')
            ->leftJoin('users', 'users.id', '=', 'bitacora.usuario_id')
            ->whereNotNull('bitacora.panol_id')
            ->select('bitacora.*', 'users.name as actor_name', 'users.username as actor_username');

        if ($selectedPanolId) {
            $query->where('bitacora.panol_id', $selectedPanolId);
        }
        if (! empty($filters['q'])) {
            $search = trim($filters['q']);
            $query->where(function ($nested) use ($search): void {
                $nested->where('bitacora.accion', 'like', '%'.$search.'%')
                    ->orWhere('bitacora.entidad_tipo', 'like', '%'.$search.'%')
                    ->orWhere('bitacora.entidad_id', 'like', '%'.$search.'%')
                    ->orWhere('bitacora.correlation_id', 'like', '%'.$search.'%')
                    ->orWhere('bitacora.motivo', 'like', '%'.$search.'%')
                    ->orWhere('users.name', 'like', '%'.$search.'%')
                    ->orWhere('users.username', 'like', '%'.$search.'%');
            });
        }
        if (! empty($filters['accion'])) {
            $query->where('bitacora.accion', $filters['accion']);
        }
        if (! empty($filters['desde'])) {
            $query->where('bitacora.creado_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['desde'], config('app.timezone'))->utc());
        }
        if (! empty($filters['hasta'])) {
            $query->where('bitacora.creado_at', '<=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['hasta'], config('app.timezone'))->endOfDay()->utc());
        }

        return $query->orderByDesc('bitacora.id');
    }

    private function presentEvent(object $event): object
    {
        $before = json_decode((string) ($event->antes_json ?? ''), true) ?: [];
        $after = json_decode((string) ($event->despues_json ?? ''), true) ?: [];
        $keys = array_unique([...array_keys($before), ...array_keys($after)]);
        $event->changes = collect($keys)
            ->filter(fn (string $key): bool => ! $this->sensitiveAuditKey($key) && ($before[$key] ?? null) !== ($after[$key] ?? null))
            ->take(8)
            ->map(fn (string $key): array => [
                'field' => str_replace('_', ' ', $key),
                'before' => $this->auditValue($before[$key] ?? null),
                'after' => $this->auditValue($after[$key] ?? null),
            ])->values();
        $event->entity_label = $this->entityLabel((string) $event->entidad_tipo, $event->entidad_id);
        $event->action_label = $this->actionLabel((string) $event->accion, (string) $event->entidad_tipo);
        $event->batch_label = $event->correlation_id && in_array($event->accion, ['renombrar_material_panol', 'editar_material_panol', 'ajustar_cantidad_panol', 'dar_baja_logica_panol'], true)
            ? 'lote '.substr($event->correlation_id, 0, 8)
            : 'evento #'.$event->id;
        $event->created_local = CarbonImmutable::parse($event->creado_at, 'UTC')->setTimezone(config('app.timezone'))->format('d-m-Y H:i');
        $event->reason_safe = $this->safeReason((string) ($event->motivo ?? ''));

        return $event;
    }

    private function actionLabel(string $action, string $entity): string
    {
        return match ($action) {
            'crear_panol' => 'Creación de pañol',
            'archivar_panol' => 'Archivo de pañol',
            'asignar_perfil_panol' => 'Asignación de acceso',
            'actualizar_perfil_panol' => 'Actualización de acceso',
            'revocar_perfil_panol' => 'Revocación de acceso',
            'registrar_prestamo' => 'Registro de préstamo',
            'registrar_devolucion' => 'Registro de devolución',
            'liberar_material_panol' => 'Liberación de material',
            'renombrar_material_panol' => 'Renombre de material',
            'editar_material_panol' => 'Edición de material',
            'ajustar_cantidad_panol' => 'Ajuste de cantidad',
            'dar_baja_logica_panol' => 'Baja de material',
            'exportar' => $entity === 'panol_catalogo' ? 'Exportación de catálogo' : 'Exportación',
            'confirmar' => 'Confirmación de importación',
            default => ucfirst(str_replace('_', ' ', $action)),
        };
    }

    private function sensitiveAuditKey(string $key): bool
    {
        return preg_match('/rut|alumno|student|archivo|file|contenido|hoja|nombre_archivo|nombre_alumno/i', $key) === 1;
    }

    private function auditValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Sin valor';
        }
        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }
        if (is_array($value) || is_object($value)) {
            return 'Detalle estructurado omitido';
        }

        return mb_substr((string) $value, 0, 180);
    }

    private function entityLabel(string $type, mixed $id): string
    {
        $label = match ($type) {
            'panol' => 'Pañol',
            'panol_membresia' => 'Acceso de usuario',
            'panol_catalogo_operaciones' => 'Operación de catálogo',
            'panol_catalogo' => 'Catálogo',
            'panol_importacion' => 'Importación',
            'panol_prestamo' => 'Préstamo',
            'panol_devolucion' => 'Devolución',
            'panol_incidencia' => 'Incidencia',
            'panol_alumno' => 'Registro de alumno',
            default => ucfirst(str_replace('_', ' ', $type)),
        };

        return $type === 'panol_alumno' || $id === null ? $label : $label.' #'.$id;
    }

    private function safeReason(string $reason): string
    {
        $reason = preg_replace('/(?<!\d)(?:\d{1,2}\.?\d{3}\.?\d{3}|\d{7,8})-[0-9Kk](?![\w])/u', '[RUT reservado]', $reason) ?? '';

        return mb_substr($reason, 0, 240);
    }
}
