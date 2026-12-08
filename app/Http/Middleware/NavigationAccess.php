<?php

namespace App\Http\Middleware;

use App\Support\NavigationPermissions;
use Closure;
use Illuminate\Http\Request;

class NavigationAccess
{
    public function handle(Request $request, Closure $next)
    {
        $required = NavigationPermissions::requiredForRoute(
            $request->route()?->getName(),
            $request->route('type')
        );
        $user = $request->user();
        $allowed = !$required || NavigationPermissions::canOpen($user, $required);
        if (!$allowed && $required === 'view-planter-profiles') {
            $allowed = NavigationPermissions::canOpen($user, 'manage-planter-profiles');
        }
        // The Buy pages list their rows through the registry feed, one type each
        if (!$allowed && $request->routeIs('registry.data')) {
            $allowed = $user->hasPermission($request->get('type', 'quedan') === 'quedan' ? 'buy-quedan' : 'buy-molasses');
        }
        if (!$allowed && $required === 'view-loans') {
            $allowed = $user->hasAnyPermission(['create-loans', 'approve-loans', 'process-loan-payments']);
        }
        if (!$allowed && $required === 'view-cash-advances') {
            $allowed = $user->hasAnyPermission(['create-cash-advances', 'approve-cash-advances', 'process-cash-advance-payments']);
        }
        if (!$allowed && $required === 'view-hauling-liquidity') {
            $allowed = $user->hasPermission('manage-hauling-liquidity');
        }
        if (!$allowed && $required === 'view-planter-deductions') {
            $allowed = $user->hasPermission('manage-planter-deductions');
        }
        if (!$allowed && $required === 'create-loans') {
            $allowed = $user->hasPermission('process-loan-payments');
        }
        if (!$allowed && $required === 'create-cash-advances') {
            $allowed = $user->hasPermission('process-cash-advance-payments');
        }
        // Staff may approve / reject / activate: cash advances of any amount, loans below ₱50,000 (LoanController
        // applies ApprovalPolicy)
        if (!$allowed && $required === 'approve-loans') {
            $allowed = $user->hasAnyPermission(['create-loans', 'process-loan-payments']);
        }
        if (!$allowed && $required === 'approve-cash-advances') {
            $allowed = $user->hasAnyPermission(['create-cash-advances', 'process-cash-advance-payments']);
        }
        // Deleting: anyone with access to cash advances / loans (create, approve or payments)
        if (!$allowed && $request->routeIs('cash-advances.destroy')) {
            $allowed = $user->hasAnyPermission(['approve-cash-advances', 'process-cash-advance-payments']);
        }
        if (!$allowed && $request->routeIs('loans.destroy')) {
            $allowed = $user->hasAnyPermission(['approve-loans', 'process-loan-payments']);
        }
        if (!$allowed) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['message' => 'You do not have permission to access this page.'], 403);
            }
            abort(403, 'You do not have permission to access this page.');
        }

        return $next($request);
    }
}
