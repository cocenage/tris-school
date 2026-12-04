<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MobilePreview;
use App\Services\NativeTelegramTokenVerifier;
use App\Services\PageLinkDestination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

final class PreviewTelegramLoginController extends Controller
{
    private const ATTEMPT = 'tris_preview_telegram_attempt';
    private const ISSUER = 'https://oauth.telegram.org';

    private function guard(Request $request): void
    {
        abort_unless(MobilePreview::enabled(), 404);
        abort_unless($request->isSecure() || app()->environment('testing'), 403);
        abort_if($request->user(), 409);
        abort_unless($request->isJson(), 415);
        abort_unless(preg_match('/^[1-9][0-9]{0,19}$/D', (string) config('mobile_preview.telegram_client_id'))
            && filled(config('mobile_preview.telegram_client_secret')), 503);
    }

    private function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function start(Request $request): JsonResponse
    {
        $this->guard($request);
        $state = bin2hex(random_bytes(32));
        $verifier = $this->base64url(random_bytes(32));
        $request->session()->put(self::ATTEMPT, [
            'state' => $state, 'verifier' => $verifier, 'expires_at' => now()->addMinutes(5)->timestamp,
        ]);
        $url = self::ISSUER.'/auth?'.http_build_query([
            'client_id' => config('mobile_preview.telegram_client_id'),
            'redirect_uri' => config('mobile_preview.telegram_redirect_uri'),
            'response_type' => 'code',
            'scope' => 'openid profile',
            'state' => $state,
            'code_challenge' => $this->base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return response()->json(['authorization_url' => $url, 'state' => $state])
            ->header('Cache-Control', 'private, no-store');
    }

    public function complete(Request $request, NativeTelegramTokenVerifier $verifier): JsonResponse
    {
        $this->guard($request);
        $attempt = $request->session()->pull(self::ATTEMPT);
        $state = $request->input('state');
        $code = $request->input('code');
        abort_unless(is_array($attempt) && is_string($state)
            && hash_equals($attempt['state'], $state)
            && $attempt['expires_at'] >= now()->timestamp, 403);
        abort_unless(is_string($code) && $code !== '' && strlen($code) <= 4096, 422);
        // The verifier and client secret never leave the server. No supplied ID token is accepted.
        try {
            $client = (string) config('mobile_preview.telegram_client_id');
            $response = Http::asForm()->acceptJson()
                ->withBasicAuth($client, (string) config('mobile_preview.telegram_client_secret'))
                ->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->post(self::ISSUER.'/token', [
                    'grant_type' => 'authorization_code', 'code' => $code,
                    'client_id' => $client,
                    'redirect_uri' => config('mobile_preview.telegram_redirect_uri'),
                    'code_verifier' => $attempt['verifier'],
                ]);
            $token = $response->json('id_token');
            if (! $response->successful() || ! is_string($token)) {
                return response()->json(['message' => 'Telegram не подтвердил вход.'], 401)
                    ->header('Cache-Control', 'no-store');
            }
            $verified = $verifier->verify($token, $client);
        } catch (\UnexpectedValueException | \DomainException | \InvalidArgumentException | \JsonException) {
            return response()->json(['message' => 'Telegram не подтвердил вход.'], 401)
                ->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response()->json(['message' => 'Проверка Telegram временно недоступна.'], 503)
                ->header('Cache-Control', 'no-store');
        }
        $user = User::query()->where('telegram_id', $verified['profile']['telegram_id'])->first();
        // Pilot only: never create accounts, change roles or approve access.
        abort_unless(MobilePreview::allowed($user), 403);
        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->forget('tris_mobile_preview_pending');
        $request->session()->put(MobilePreview::SESSION_KEY, $user->getKey());

        return response()->json(['ok' => true, 'redirect' => PageLinkDestination::afterLogin($user, false)])
            ->header('Cache-Control', 'private, no-store');
    }
}
