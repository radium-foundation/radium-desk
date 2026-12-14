<?php

namespace App\Http\Middleware;

use Closure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsSuperadmin
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            abort(403);
        }

        return $next($request);
    }
}