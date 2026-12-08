<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Defense in depth for sessions and any alternative authentication path. */
final class EnsureUserAccessActiveV3038
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $this->rejectRemoved($request);
        $response = $next($request);
        $this->rejectRemoved($request);

        return $response;
    }

    private function rejectRemoved(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->isAccessRemoved()) {
            return;
        }
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        abort(403, 'Acesso removido.');
    }
}
