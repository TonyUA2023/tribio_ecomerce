<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the mobile app reuse the web dashboard's actions as they are. Those actions answer with a redirect
 * and a flash message ("Cita agendada…", or an error); API routes have no session, so the message only lives
 * in memory for this request. This turns that redirect into JSON: {message, info} with 200, or 422 for an error.
 * Validation errors already come back as JSON 422 on their own.
 */
class FlashToJson
{
    private const KEYS = ['success', 'error', 'info', 'errors', '_old_input', '_flash'];

    public function handle(Request $request, Closure $next): Response
    {
        $session = app('session.store');
        $session->forget(self::KEYS);

        $response = $next($request);
        if (!$response instanceof RedirectResponse) {
            return $response;
        }

        $error = $session->get('error');
        $payload = array_filter([
            'message' => $error ?? $session->get('success') ?? 'Listo.',
            'info'    => $session->get('info'),
        ]);
        $session->forget(self::KEYS);

        return response()->json($payload, $error ? 422 : 200);
    }
}
