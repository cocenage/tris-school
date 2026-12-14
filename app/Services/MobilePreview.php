<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

final class MobilePreview
{
    public const SESSION_KEY = 'tris_mobile_preview_user';

    public static function enabled(): bool
    {
        return app()->environment('production', 'testing') && (bool) config('mobile_preview.enabled');
    }

    public static function allowed(?User $user): bool
    {
        if (! self::enabled() || ! $user?->isApproved()) {
            return false;
        }
        $ids = array_map('trim', explode(',', (string) config('mobile_preview.user_ids')));
        return in_array((string) $user->getKey(), $ids, true);
    }

    // Presentation only; never grants access to preview login or DEV services.
    public static function usesShell(Request $request): bool
    {
        $user = $request->user();

        return (bool) ($user?->isApproved()
            && in_array($user->role, ['cleaner', 'supervisor', 'admin'], true)
            && (app()->environment('mobiledev') || config('mobile_preview.shell_enabled', true) || self::active($request)));
    }

    public static function active(Request $request): bool
    {
        return self::allowed($request->user())
            && (string) $request->session()->get(self::SESSION_KEY, '') === (string) $request->user()->getKey();
    }
}
