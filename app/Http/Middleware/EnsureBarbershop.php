<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mobile barbershop endpoints: only for a barbershop (same rule as StoreModuleGuard::BARBERSHOP_ONLY on the web). */
class EnsureBarbershop
{
    public function handle(Request $request, Closure $next): Response
    {
        $store = $request->user()?->currentStore();
        if (!$store) {
            return response()->json(['message' => 'No tienes ninguna tienda configurada.'], 404);
        }
        if (!$store->isBarbershop()) {
            return response()->json(['message' => 'Esta función es solo para barberías.'], 403);
        }

        return $next($request);
    }
}
