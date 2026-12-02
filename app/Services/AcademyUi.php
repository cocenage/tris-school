<?php

namespace App\Services;

use Illuminate\Http\Request;

final class AcademyUi
{
    public static function enabled(Request $request): bool
    {
        if (! $request->user()?->isApproved()) {
            return false;
        }

        return app()->environment('mobiledev')
            || (bool) config('academy_ui.v1_enabled', false)
            || MobilePreview::active($request);
    }
}
