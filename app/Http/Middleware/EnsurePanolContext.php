<?php

namespace App\Http\Middleware;

use App\Models\Panol;
use App\Services\Panol\PanolContextService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePanolContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $routePanol = $request->route('panol');
        $panol = $routePanol instanceof Panol
            ? $routePanol
            : Panol::query()->where('slug', (string) $routePanol)->first();

        if (! $user || ! $panol || ! $panol->activo) {
            $request->session()->forget('panol.context_slug');
            abort(404);
        }

        $contexts = app(PanolContextService::class);
        if (! $contexts->membershipFor($user, $panol)) {
            $request->session()->forget('panol.context_slug');
            abort(403);
        }

        $contexts->remember($request, $panol);

        return $next($request);
    }
}
