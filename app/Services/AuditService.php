<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditService
{
    public function record(?User $user, string $action, string $entityType, int|string|null $entityId, array $before = [], array $after = [], ?string $reason = null, string $result = 'exitoso', bool $notify = true, ?int $panolId = null, ?string $correlationId = null): void
    {
        $before = $this->withoutSensitiveValues($before);
        $after = $this->withoutSensitiveValues($after);

        DB::table('bitacora')->insert([
            'usuario_id' => $user?->id, 'accion' => $action, 'entidad_tipo' => $entityType, 'entidad_id' => $entityId,
            'antes_json' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
            'despues_json' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
            'motivo' => $reason,
            'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'correlation_id' => $correlationId ?? (string) Str::uuid(),
            'panol_id' => $panolId,
            'resultado' => $result, 'creado_at' => $panolId === null ? now() : now('UTC'),
        ]);

        if (! $notify) {
            return;
        }

        $entity = match ($entityType) {
            'movimiento_inventario' => 'movimiento',
            'producto' => 'producto',
            'activo' => 'activo',
            'reparacion' => 'reparación',
            default => str_replace('_', ' ', $entityType),
        };
        $actor = $user?->name ?? 'Sistema';
        $message = "{$actor} realizó la acción '{$action}' sobre {$entity}".($entityId ? " #{$entityId}" : '.');
        if ($reason) {
            $message .= " Razón: {$reason}";
        }
        $recipients = DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.rol_id')
            ->where('users.activo', true)
            ->whereIn('roles.codigo', [Role::SUPERADMIN, Role::DIRECTOR_TECNICO, Role::TECNICO])
            ->pluck('users.id');
        foreach ($recipients as $recipientId) {
            DB::table('notificaciones')->insert([
                'usuario_id' => $recipientId,
                'titulo' => ucfirst($entity).' '.ucfirst($action),
                'mensaje' => $message,
                'url' => match ($entityType) {
                    'movimiento_inventario' => route('movements.index'),
                    'producto' => $entityId ? route('products.show', $entityId) : route('products.index'),
                    'activo' => $entityId ? route('assets.show', $entityId) : route('assets.index'),
                    'reparacion' => route('repairs.index'),
                    'solicitud_baja_activo' => route('asset-disposals.index'),
                    default => null,
                },
                'creado_at' => now(),
            ]);
        }
    }

    /**
     * The audit trail must explain changes without becoming a second store of credentials.
     * This also protects future forms should new sensitive fields be added.
     */
    private function withoutSensitiveValues(array $values): array
    {
        $sensitive = [
            'password', 'password_confirmation', 'remember_token', 'token', 'secret', 'api_key',
            'rut', 'rut_cifrado', 'rut_busqueda', 'nombre_alumno', 'alumno_nombre',
            'archivo_ruta', 'ruta_archivo', 'archivo_nombre', 'nombre_archivo', 'archivo_original',
        ];

        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                unset($values[$key]);

                continue;
            }

            if (is_array($value)) {
                $values[$key] = $this->withoutSensitiveValues($value);
            }
        }

        return $values;
    }
}
