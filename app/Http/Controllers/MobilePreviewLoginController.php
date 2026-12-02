<?php

namespace App\Http\Controllers;

use App\Services\MobilePreview;
use Illuminate\Http\Request;

final class MobilePreviewLoginController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless(MobilePreview::enabled(), 404);
        abort_unless($request->isSecure() || app()->environment('testing'), 403);
        if ($user = $request->user()) {
            abort_unless(MobilePreview::allowed($user), 403);
            $request->session()->put(MobilePreview::SESSION_KEY, $user->getKey());
            return redirect()->route('page-home');
        }
        $request->session()->put('tris_mobile_preview_pending', true);
        return response()->view('auth.preview-login')
            ->header('Cache-Control', 'private, no-store');
    }
}
