<?php

namespace App\Providers;

use App\Models\Panol;
use App\Models\PanolMembership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Gate::before(fn (User $user, string $ability) => ! str_starts_with($ability, 'panol.') && $ability !== 'solicitar-baja-activo' && $user->tieneRol(Role::SUPERADMIN) ? true : null);

        Gate::define('panol.administrar', fn (User $user) => $user->activo && $user->tieneRol(Role::SUPERADMIN));
        Gate::define('panol.tiene-acceso', fn (User $user) => $user->activo && PanolMembership::query()
            ->where('user_id', $user->id)->where(fn ($query) => $query->where('puede_consultar', true)->orWhere('puede_operar_prestamos', true))
            ->whereHas('panol', fn ($query) => $query->where('activo', true))->exists());
        Gate::define('panol.consultar', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_consultar', true)->exists());
        Gate::define('panol.gestionar_catalogo', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_gestionar_catalogo', true)->exists());
        Gate::define('panol.importar', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_importar', true)->exists());
        Gate::define('panol.confirmar', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_confirmar_importacion', true)->exists());
        Gate::define('panol.descargar', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_descargar', true)->exists());
        Gate::define('panol.operar_prestamos', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_operar_prestamos', true)->exists());
        Gate::define('panol.resolver_incidencias', fn (User $user, Panol $panol) => $user->activo && $panol->activo && PanolMembership::query()
            ->where('panol_id', $panol->id)->where('user_id', $user->id)->where('puede_resolver_incidencias', true)->exists());

        Gate::define('consultar-inventario', fn (User $user) => $user->activo && $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO, Role::SUPERADMIN));
        Gate::define('escanear-inventario', fn (User $user) => $user->activo);
        Gate::define('ver-eventos', fn (User $user) => $user->activo);
        Gate::define('gestionar-eventos', fn (User $user) => $user->activo && $user->tieneRol(Role::TECNICO, Role::DIRECTOR_TECNICO));
        Gate::define('clasificar-activos', fn (User $user) => $user->activo && $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO, Role::SUPERADMIN));
        Gate::define('ver-notificaciones', fn (User $user) => $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO));
        Gate::define('generar-bitacora', fn (User $user) => $user->activo && $user->tieneRol(Role::SUPERADMIN));
        Gate::define('ver-bitacora', fn (User $user) => $user->activo && ($user->puede_ver_bitacora || $user->tieneRol(Role::DIRECTOR_TECNICO, Role::SUPERADMIN)));
        Gate::define('administrar-usuarios', fn (User $user) => $user->tieneRol(Role::SUPERADMIN));
        Gate::define('gestionar-inventario', fn (User $user) => $user->activo && $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO));
        Gate::define('importar-activos', fn (User $user) => $user->activo && $user->tieneRol(Role::TECNICO, Role::DIRECTOR_TECNICO));
        Gate::define('realizar-inventario-fisico', fn (User $user) => $user->activo && $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO));
        Gate::define('solicitar-baja-activo', fn (User $user) => $user->activo && $user->tieneRol(Role::APOYO_TECNICO, Role::TECNICO, Role::DIRECTOR_TECNICO, Role::SUPERADMIN));
        Gate::define('autorizar-operaciones', fn (User $user) => $user->tieneRol(Role::DIRECTOR_TECNICO));
        Gate::define('desactivar-productos', fn (User $user) => $user->tieneRol(Role::DIRECTOR_TECNICO));

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.$request->input('username')));

        View::composer('layouts.app', function ($view): void {
            $user = auth()->user();
            $unreadNotifications = $user && Schema::hasTable('notificaciones')
                ? DB::table('notificaciones')->where('usuario_id', $user->id)->whereNull('leido_at')->count()
                : 0;
            $recentNotifications = $user && Schema::hasTable('notificaciones') && $user->can('ver-notificaciones')
                ? DB::table('notificaciones')->where('usuario_id', $user->id)->orderByDesc('id')->limit(5)->get()
                    ->map(function (object $notification) {
                        $notification->open_url = route('notifications.open', $notification->id);

                        return $notification;
                    })
                : collect();

            $view->with(compact('unreadNotifications', 'recentNotifications'));
        });
    }
}
