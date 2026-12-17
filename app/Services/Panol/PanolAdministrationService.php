<?php

namespace App\Services\Panol;

use App\Models\Panol;
use App\Models\PanolIncident;
use App\Models\PanolLoan;
use App\Models\PanolMembership;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class PanolAdministrationService
{
    private const PROFILES = [
        'consulta' => [
            'label' => 'Solo consulta',
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => false,
            'puede_importar' => false,
            'puede_confirmar_importacion' => false,
            'puede_descargar' => false,
            'puede_operar_prestamos' => false,
            'puede_resolver_incidencias' => false,
        ],
        'catalogo' => [
            'label' => 'Gestión de catálogo',
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => true,
            'puede_importar' => false,
            'puede_confirmar_importacion' => false,
            'puede_descargar' => false,
            'puede_operar_prestamos' => false,
            'puede_resolver_incidencias' => false,
        ],
        'importacion' => [
            'label' => 'Carga inicial',
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => false,
            'puede_importar' => true,
            'puede_confirmar_importacion' => false,
            'puede_descargar' => false,
            'puede_operar_prestamos' => false,
            'puede_resolver_incidencias' => false,
        ],
        'confirmacion' => [
            'label' => 'Confirmación de carga',
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => false,
            'puede_importar' => true,
            'puede_confirmar_importacion' => true,
            'puede_descargar' => true,
            'puede_operar_prestamos' => false,
            'puede_resolver_incidencias' => false,
        ],
        'encargado' => [
            'label' => 'Encargado',
            'puede_consultar' => true,
            'puede_gestionar_catalogo' => true,
            'puede_importar' => true,
            'puede_confirmar_importacion' => true,
            'puede_descargar' => true,
            'puede_operar_prestamos' => true,
            'puede_resolver_incidencias' => true,
        ],
    ];

    public function profiles(): array
    {
        return self::PROFILES;
    }

    public function profileLabel(PanolMembership $membership): string
    {
        foreach (self::PROFILES as $code => $profile) {
            $matches = true;
            foreach ($profile as $field => $expected) {
                if ($field === 'label') {
                    continue;
                }
                if ((bool) $membership->{$field} !== $expected) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return self::PROFILES[$code]['label'];
            }
        }

        return 'Personalizado';
    }

    public function createPanol(string $name, User $actor): Panol
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new DomainException('El nombre del pañol debe tener entre 1 y 160 caracteres.');
        }
        $baseSlug = Str::slug($name);
        if ($baseSlug === '') {
            throw new DomainException('El nombre debe contener letras o números para crear un pañol.');
        }

        return DB::transaction(function () use ($name, $baseSlug, $actor): Panol {
            $actor = $this->lockAdministrator($actor);
            $slug = $this->uniqueSlug($baseSlug);
            $panol = Panol::query()->create([
                'slug' => $slug,
                'nombre' => $name,
                'activo' => true,
                'creado_por' => $actor->id,
            ]);

            app(AuditService::class)->record(
                $actor,
                'crear_panol',
                'panol',
                $panol->id,
                after: ['nombre' => $panol->nombre, 'slug' => $panol->slug, 'activo' => true],
                reason: 'Creación de pañol.',
                notify: false,
                panolId: $panol->id,
            );

            return $panol;
        }, attempts: 3);
    }

    public function assignProfile(Panol $panol, int $userId, string $profileCode, User $actor): PanolMembership
    {
        $profile = self::PROFILES[$profileCode] ?? null;
        if ($profile === null) {
            throw new DomainException('Selecciona un perfil válido para este pañol.');
        }

        return DB::transaction(function () use ($panol, $userId, $profileCode, $profile, $actor): PanolMembership {
            $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
            [$actor, $targetUser] = $this->lockAdministratorsAndTarget($actor, $userId);
            if (! $lockedPanol->activo) {
                throw new DomainException('No se pueden asignar accesos a un pañol archivado.');
            }
            if (! $targetUser || ! $targetUser->activo) {
                throw new DomainException('Selecciona un usuario activo.');
            }

            $membership = PanolMembership::query()
                ->where('panol_id', $lockedPanol->id)
                ->where('user_id', $targetUser->id)
                ->lockForUpdate()
                ->first();
            $before = $membership ? $this->membershipSnapshot($membership, $targetUser) : [];

            $membership ??= new PanolMembership(['panol_id' => $lockedPanol->id, 'user_id' => $targetUser->id]);
            $membership->forceFill(collect($profile)->except('label')->all())->save();

            app(AuditService::class)->record(
                $actor,
                $before ? 'actualizar_perfil_panol' : 'asignar_perfil_panol',
                'panol_membresia',
                $membership->id,
                before: $before,
                after: $this->membershipSnapshot($membership, $targetUser),
                reason: $before ? 'Actualización de perfil de acceso.' : 'Asignación de perfil de acceso.',
                notify: false,
                panolId: $lockedPanol->id,
            );

            return $membership;
        }, attempts: 3);
    }

    public function revokeProfile(Panol $panol, int $userId, User $actor): void
    {
        DB::transaction(function () use ($panol, $userId, $actor): void {
            $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
            [$actor] = $this->lockAdministratorsAndTarget($actor, $userId);
            $membership = PanolMembership::query()
                ->where('panol_id', $lockedPanol->id)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();
            if (! $membership) {
                throw new DomainException('El usuario ya no tiene acceso a este pañol.');
            }

            $targetUser = User::query()->whereKey($membership->user_id)->first();
            app(AuditService::class)->record(
                $actor,
                'revocar_perfil_panol',
                'panol_membresia',
                $membership->id,
                before: $this->membershipSnapshot($membership, $targetUser),
                after: ['acceso' => false],
                reason: 'Revocación de perfil de acceso.',
                notify: false,
                panolId: $lockedPanol->id,
            );
            $membership->delete();
        }, attempts: 3);
    }

    public function archive(Panol $panol, User $actor): void
    {
        DB::transaction(function () use ($panol, $actor): void {
            $lockedPanol = Panol::query()->whereKey($panol->id)->lockForUpdate()->firstOrFail();
            $actor = $this->lockAdministrator($actor);
            if (! $lockedPanol->activo) {
                throw new DomainException('Este pañol ya está archivado.');
            }

            $blockers = $this->archiveBlockers($lockedPanol);
            if ($blockers['prestamos'] > 0 || $blockers['incidencias'] > 0) {
                throw new DomainException($this->archiveBlockerMessage($blockers));
            }

            $lockedPanol->forceFill(['activo' => false])->save();
            app(AuditService::class)->record(
                $actor,
                'archivar_panol',
                'panol',
                $lockedPanol->id,
                before: ['activo' => true],
                after: ['activo' => false],
                reason: 'Archivo lógico de pañol; se conserva su historial.',
                notify: false,
                panolId: $lockedPanol->id,
            );
        }, attempts: 3);
    }

    public function archiveBlockers(Panol $panol): array
    {
        return [
            'prestamos' => PanolLoan::query()->where('panol_id', $panol->id)->where('estado', 'open')->count(),
            'incidencias' => PanolIncident::query()->where('panol_id', $panol->id)->where('estado', 'open')->count(),
        ];
    }

    public function archiveBlockerMessage(array $blockers): string
    {
        $parts = [];
        if (($blockers['prestamos'] ?? 0) > 0) {
            $parts[] = ($blockers['prestamos'] === 1 ? '1 préstamo abierto' : $blockers['prestamos'].' préstamos abiertos');
        }
        if (($blockers['incidencias'] ?? 0) > 0) {
            $parts[] = ($blockers['incidencias'] === 1 ? '1 incidencia pendiente' : $blockers['incidencias'].' incidencias pendientes');
        }

        return 'Archivo bloqueado: '.implode(' y ', $parts).'. Resuelve los registros pendientes antes de archivar.';
    }

    private function uniqueSlug(string $base): string
    {
        $base = Str::limit($base, 74, '');
        $slug = $base;
        $suffix = 2;
        while (Panol::query()->where('slug', $slug)->exists()) {
            $ending = '-'.$suffix++;
            $slug = Str::limit($base, 80 - strlen($ending), '').$ending;
        }

        return $slug;
    }

    private function membershipSnapshot(PanolMembership $membership, ?User $user): array
    {
        $capabilities = collect(self::PROFILES['encargado'])->except('label')->keys()
            ->mapWithKeys(fn (string $field): array => [$field => (bool) $membership->{$field}])->all();

        return ['usuario' => $user?->username, 'perfil' => $this->profileLabel($membership), ...$capabilities];
    }

    private function lockAdministrator(User $actor): User
    {
        $lockedActor = User::query()->with('rol')->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($lockedActor)->authorize('panol.administrar');

        return $lockedActor;
    }

    /** @return array{0:User,1:?User} */
    private function lockAdministratorsAndTarget(User $actor, int $targetUserId): array
    {
        $ids = array_values(array_unique([$actor->id, $targetUserId]));
        sort($ids, SORT_NUMERIC);
        $users = User::query()->with('rol')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lockedActor = $users->get($actor->id);
        if (! $lockedActor) {
            throw new AuthorizationException;
        }
        Gate::forUser($lockedActor)->authorize('panol.administrar');

        return [$lockedActor, $users->get($targetUserId)];
    }
}
