<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// The daily data jobs call /api/admin/cache-* with X-Cache-Hook-Secret; without CACHE_HOOK_SECRET set the hook is closed.
class VerifyCacheHookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.cache_hook.secret');
        $given = (string) $request->header('X-Cache-Hook-Secret', '');

        if ($secret === '' || $given === '' || !hash_equals($secret, $given)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
