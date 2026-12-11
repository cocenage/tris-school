<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MobilePreview;
use App\Services\NativeTelegramTokenVerifier;
use App\Services\PageLinkDestination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class TelegramBrowserLoginController extends Controller
{
    private const CALLBACK = 'https://academy.trisservice.eu/telegram/oauth/callback';
    private const SESSION = 'tris_browser_login';

    private function cache()
    {
        return Cache::store('redis');
    }

    private function key(string $state): string
    {
        return 'tris:browser-login:'.hash('sha256', $state);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function guard(Request $request): void
    {
        abort_unless(MobilePreview::enabled() && $request->isSecure(), 403);
    }

    public function start(Request $request)
    {
        $this->guard($request);
        abort_if($request->user(), 409);

        $client = (string) config('mobile_preview.telegram_client_id');
        abort_unless($client && config('mobile_preview.telegram_client_secret'), 503);

        $state = bin2hex(random_bytes(32));
        $verifier = $this->encode(random_bytes(32));

        $this->cache()->put($this->key($state), [
            'verifier' => $verifier,
            'status' => 'pending',
            'expires' => time() + 300,
        ], 300);

        $request->session()->put(self::SESSION, $state);

        $url = 'https://oauth.telegram.org/auth?'.http_build_query([
            'client_id' => $client,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'scope' => 'openid profile',
            'state' => $state,
            'code_challenge' => $this->encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, NativeTelegramTokenVerifier $verifier)
    {
        $this->guard($request);

        $state = $request->query('state');
        $code = $request->query('code');

        if (!is_string($state) || !preg_match('/^[a-f0-9]{64}$/D', $state)) {
            return $this->result(false);
        }
        $sessionState = $request->session()->get(self::SESSION);
        if (! is_string($sessionState) || ! hash_equals($sessionState, $state)) {
            return $this->result(false);
        }

        $cache = $this->cache();
        $key = $this->key($state);
        $lock = $cache->lock($key.':lock', 60);

        if (!$lock->get()) {
            return $this->result(false);
        }

        try {
            $attempt = $cache->get($key);

            if (!$attempt || $attempt['expires'] <= time()) {
                return $this->result(false);
            }

            if ($attempt['status'] === 'ready') {
                return $this->result(true);
            }

            if ($attempt['status'] !== 'pending') {
                return $this->result(false);
            }

            $user = null;

            if (is_string($code) && $code !== '' && strlen($code) <= 4096) {
                try {
                    $client = (string) config('mobile_preview.telegram_client_id');

                    $r = Http::asForm()->acceptJson()
                        ->withBasicAuth($client, (string) config('mobile_preview.telegram_client_secret'))
                        ->connectTimeout(5)->timeout(15)
                        ->withoutRedirecting()
                        ->post('https://oauth.telegram.org/token', [
                            'grant_type' => 'authorization_code',
                            'client_id' => $client,
                            'code' => $code,
                            'redirect_uri' => self::CALLBACK,
                            'code_verifier' => $attempt['verifier'],
                        ]);

                    if ($r->successful() && is_string($r->json('id_token'))) {
                        $verified = $verifier->verify($r->json('id_token'), $client);

                        $user = User::where(
                            'telegram_id',
                            $verified['profile']['telegram_id']
                        )->first();
                    }
                } catch (\Throwable) {
                    $user = null;
                }
            }

            $ok = MobilePreview::allowed($user);

            if ($attempt['expires'] <= time()) {
                return $this->result(false);
            }

            $cache->put($key, [
                'status' => $ok ? 'ready' : 'failed',
                'user_id' => $ok ? $user->id : null,
                'expires' => $attempt['expires'],
            ], max(1, $attempt['expires'] - time()));

            return $this->result($ok);
        } finally {
            $lock->release();
        }
    }

    public function poll(Request $request)
    {
        $this->guard($request);
        abort_if($request->user(), 409);

        $state = $request->session()->get(self::SESSION);

        if (!is_string($state)) {
            return response()->json(['status' => 'idle'])->header('Cache-Control', 'no-store');
        }

        $cache = $this->cache();
        $key = $this->key($state);
        $lock = $cache->lock($key.':lock', 60);

        if (!$lock->get()) {
            return response()->json(['status' => 'pending'])->header('Cache-Control', 'no-store');
        }

        try {
            $attempt = $cache->get($key);

            if (!$attempt || $attempt['expires'] <= time()) {
                $request->session()->forget(self::SESSION);
                return response()->json(['status' => 'expired'])->header('Cache-Control', 'no-store');
            }

            if ($attempt['status'] === 'pending') {
                return response()->json(['status' => 'pending']);
            }

            $cache->forget($key);
            $request->session()->forget(self::SESSION);

            $user = User::find($attempt['user_id'] ?? null);

            if ($attempt['status'] !== 'ready' || !MobilePreview::allowed($user)) {
                return response()->json(['status' => 'failed'])->header('Cache-Control', 'no-store');
            }

            Auth::login($user, false);
            $request->session()->regenerate();
            $request->session()->forget('tris_mobile_preview_pending');
            $request->session()->put(MobilePreview::SESSION_KEY, $user->id);

            return response()->json([
                'status' => 'ready',
                'redirect' => PageLinkDestination::afterLogin($user, false),
            ])->header('Cache-Control', 'no-store');

        } finally {
            $lock->release();
        }
    }

    private function result(bool $ok)
    {
        $title = $ok ? 'Готово!' : 'Не удалось войти';
        $message = $ok
            ? 'Вход подтверждён. Вернитесь в приложение Академия.'
            : 'Вернитесь в Академию и повторите вход.';

        return response('<!doctype html><html lang="ru"><meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <body style="background:#f5f5f5;font-family:system-ui;display:grid;place-items:center;min-height:90vh;text-align:center">
        <main style="padding:24px">
        <h1>'.$title.'</h1><p>'.$message.'</p>
        </main></body></html>', $ok ? 200 : 400)
        ->header('Cache-Control', 'no-store')
        ->header('Referrer-Policy', 'no-referrer');
    }
}
