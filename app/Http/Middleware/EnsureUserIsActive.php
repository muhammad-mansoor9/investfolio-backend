<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && !$user->is_active) {
            // Web and mobile sessions end; MCP connections (mcp:*) stay revocable from the MCP page.
            $user->tokens()->whereIn('name', ['psx-web', 'psx-mobile'])->delete();

            return response()->json(['success' => false, 'message' => 'Account is deactivated.'], 403);
        }

        return $next($request);
    }
}
