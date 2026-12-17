<?php

namespace App\Services\Panol;

use App\Models\Panol;
use App\Models\PanolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Auth\Access\AuthorizationException;

class PanolContextService
{
    /** @return Collection<int, PanolMembership> */
    public function membershipsFor(User $user): Collection
    {
        return PanolMembership::query()
            ->with('panol')
            ->where('user_id', $user->id)
            ->whereHas('panol', fn ($query) => $query->where('activo', true))
            ->where(fn ($query) => $query->where('puede_consultar', true)->orWhere('puede_operar_prestamos', true))
            ->get()
            ->sortBy(fn (PanolMembership $membership) => mb_strtolower($membership->panol->nombre))
            ->values();
    }

    public function membershipFor(User $user, Panol $panol): ?PanolMembership
    {
        if (! $panol->activo) {
            return null;
        }

        return PanolMembership::query()
            ->where('user_id', $user->id)
            ->where('panol_id', $panol->id)
            ->where(fn ($query) => $query->where('puede_consultar', true)->orWhere('puede_operar_prestamos', true))
            ->first();
    }

    public function destination(PanolMembership $membership): string
    {
        $panol = $membership->panol;

        if ($membership->puede_operar_prestamos) {
            return route('panoles.circulation.index', $panol);
        }

        if ($membership->puede_consultar) {
            return route('panoles.catalog', $panol);
        }

        throw new AuthorizationException;
    }

    public function remember(Request $request, Panol $panol): void
    {
        $request->session()->put('panol.context_slug', $panol->slug);
    }

    public function select(Request $request, User $user, int $panolId): string
    {
        $membership = PanolMembership::query()
            ->with('panol')
            ->where('user_id', $user->id)
            ->where('panol_id', $panolId)
            ->whereHas('panol', fn ($query) => $query->where('activo', true))
            ->where(fn ($query) => $query->where('puede_consultar', true)->orWhere('puede_operar_prestamos', true))
            ->first();

        if (! $membership) {
            $request->session()->forget('panol.context_slug');
            throw new AuthorizationException;
        }

        $this->remember($request, $membership->panol);

        return $this->destination($membership);
    }
}
