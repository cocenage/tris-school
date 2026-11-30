<?php

namespace App\Http\Middleware;

use App\Services\MobileRolePreview;
use App\Services\RolePreviewContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class UseMobileRolePreview
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::user();
        $role = $request->session()->get(RolePreviewContext::SESSION_KEY);
        if (! MobileRolePreview::available() || ! $admin?->isAdmin() || ! $admin->isApproved()
            || ! in_array($role, ['cleaner', 'supervisor'], true)) {
            return $next($request);
        }

        // The real administrator remains in the authenticated session. Only the
        // isolated DEV request runs under the dedicated preview account.
        if ($request->routeIs('role-preview.store', 'role-preview.clear')) {
            return $next($request);
        }
        if ($request->routeIs('logout')) {
            $request->session()->forget(RolePreviewContext::SESSION_KEY);
            return redirect()->route('page-profile');
        }
        // A preview account must never register the administrator's actual device.
        if ($request->routeIs('mobile.push.register', 'mobile.push.revoke', 'mobile.push.event')) {
            return response()->json(['preview' => true], 403);
        }
        if ($request->routeIs('profile.devices.decision')) {
            abort(403);
        }

        $account = app(MobileRolePreview::class)->account($role);
        $request->attributes->set(MobileRolePreview::REQUEST_ROLE, $role);
        Auth::guard()->setUser($account);

        try {
            return $next($request);
        } finally {
            Auth::guard()->setUser($admin);
            $request->attributes->remove(MobileRolePreview::REQUEST_ROLE);
        }
    }
}
