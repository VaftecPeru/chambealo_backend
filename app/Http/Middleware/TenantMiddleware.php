<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        app()->forgetInstance('tenant_id');

        $user = $request->user('api') ?? $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.'
            ], 401);
        }

        $rawTenantId = $user->tenant_id ?? null;

        if (!is_int($rawTenantId) && !is_string($rawTenantId)) {
            return response()->json([
                'message' => 'Tenant access not configured.'
            ], 403);
        }

        $tenantId = filter_var($rawTenantId, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($tenantId === false || $tenantId === null) {
            return response()->json([
                'message' => 'Tenant access not configured.'
            ], 403);
        }

        $tenantExists = DB::table('tenants')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->exists();

        if (!$tenantExists) {
            return response()->json([
                'message' => 'Tenant access denied.'
            ], 403);
        }

        app()->instance('tenant_id', (int) $tenantId);
        $request->attributes->set('tenant_id', (int) $tenantId);

        try {
            return $next($request);
        } finally {
            app()->forgetInstance('tenant_id');
        }
    }
}
