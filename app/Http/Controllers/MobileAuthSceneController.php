<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MobileAuthSceneController extends Controller
{
    public static function scene(string $state, array $data = []): Response
    {
        abort_unless(app()->environment('mobiledev'), 404);
        $username = ltrim(trim((string) config('tris_access.admin_telegram_username')), '@');
        $contact = preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', $username)
            ? 'https://t.me/'.$username : null;

        return response()->view('auth.mobile-scene', $data + [
            'state' => $state,
            'contact' => $contact,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function welcome(Request $request): Response
    {
        if ($user = $request->user()) {
            $route = $user->accessRouteName();
            return $route === 'landing.page'
                ? self::scene('rejected')
                : redirect()->route($route);
        }
        return self::scene('welcome');
    }

    public function pending(Request $request): Response
    {
        return $this->status($request, 'pending');
    }

    public function rejected(Request $request): Response
    {
        return $this->status($request, 'rejected');
    }

    private function status(Request $request, string $state): Response
    {
        $user = $request->user();
        abort_unless($user, 401);
        $route = $user->accessRouteName();
        if ($route !== 'access.'.$state) {
            return redirect()->route($route);
        }
        return self::scene($state, ['user' => $user]);
    }
}
