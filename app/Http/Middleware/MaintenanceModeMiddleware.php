<?php

namespace App\Http\Middleware;

use App\Models\GlobalSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MaintenanceModeMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (GlobalSetting::getByKey('maintenance_mode') === true) {
            $user = $request->user();
            if (! $user || $user->role !== 'admin') {
                return response()->json([
                    'message' => 'System is currently undergoing maintenance. Please try again later.',
                ], 503);
            }
        }

        return $next($request);
    }
}
