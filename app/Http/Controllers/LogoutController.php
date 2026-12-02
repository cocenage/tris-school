<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        app(\App\Services\MobilePush\PushService::class)->revoke($request);
        $pilot = \App\Services\MobilePreview::active($request);
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($pilot ? 'mobile-preview.login' : 'landing.page');
    }
}