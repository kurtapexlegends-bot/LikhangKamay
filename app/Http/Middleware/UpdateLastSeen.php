<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UpdateLastSeen
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next)
    {
        try {
            if (Auth::check()) {
                /** @var \App\Models\User $user */
                $user = Auth::user();

                // Check hydrated last_seen_at in memory instead of hitting the cache table on every request
                if ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinutes(15))) {
                    $user->forceFill(['last_seen_at' => now()])->saveQuietly();
                }
            }
        } catch (\Throwable $e) {
            // Silently fail to keep the app running even if DB is unstable
        }

        return $next($request);
    }
}
