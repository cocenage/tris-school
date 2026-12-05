<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TelegramUserNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccessRegistrationController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();

        if ($user->accessRouteName() !== 'access.registration') {
            return redirect()->route($user->accessRouteName());
        }

        if (app()->environment('mobiledev')) {
            return MobileAuthSceneController::scene('registration', [
                'user' => $user,
                'telegramPhone' => $request->session()->get('tris_registration_phone.'.$user->id),
            ]);
        }

        return view('auth.registration', ['user' => $user]);
    }

    public function store(Request $request, TelegramUserNotificationService $notifications)
    {
        $user = $request->user();

        if ($user->accessRouteName() !== 'access.registration') {
            return redirect()->route($user->accessRouteName());
        }

        // Keep the existing web questionnaire unchanged; the new form is DEV-only.
        if (app()->environment('mobiledev')) {
            $request->merge([
                'contact_phone' => preg_replace('/[\s().-]+/', '', (string) $request->input('contact_phone', '')),
                'contact_username' => ltrim(trim((string) $request->input('contact_username', '')), '@'),
            ]);
            $data = $request->validate([
                'name' => ['required', 'string', 'max:200'],
                'birthday' => ['required', 'date_format:Y-m-d', 'before:today'],
                'contact_phone' => ['required', 'regex:/^\+[1-9][0-9]{6,14}$/D'],
                'contact_username' => ['nullable', 'regex:/^[A-Za-z][A-Za-z0-9_]{4,31}$/D'],
                'city' => ['required', 'string', 'max:120'],
                'residence_area' => ['required', 'string', 'max:150'],
            ]);
            $data['contact_username'] = $data['contact_username'] ?: null;
        } else {
            $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'birthday' => ['required', 'date_format:Y-m-d', 'before:today'],
            'requested_role' => ['required', 'in:cleaner,supervisor'],
            'city' => ['required', 'string', 'max:120'],
            'work_started_at' => ['required', 'date_format:Y-m-d'],
            'supervisor' => ['required', 'string', 'max:150'],
            ]);
        }

        [$user, $submitted] = DB::transaction(function () use ($user, $data): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($locked->accessRouteName() !== 'access.registration') {
                return [$locked, false];
            }

            $locked->forceFill([
                'name' => isset($data['name']) ? trim($data['name']) : trim($data['first_name'].' '.$data['last_name']),
                'birthday' => $data['birthday'],
                'work_started_at' => $data['work_started_at'] ?? $locked->work_started_at,
                'registration_data' => $data,
                'registration_submitted_at' => now(),
                'academy_onboarding_pending' => true,
                'status' => 'pending',
            ])->save();

            // requested_role is application data, not a grant of permissions.
            return [$locked, true];
        });

        if ($submitted) {
            $request->session()->forget('tris_registration_phone.'.$user->id);
            try {
                $notifications->accessRequested($user);
            } catch (\Throwable $exception) {
                report($exception);
                // Keep the persisted application. The existing Telegram login
                // path retries an unnotified pending application.
            }
        }

        return redirect()->route($user->accessRouteName());
    }
}
