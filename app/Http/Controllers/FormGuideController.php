<?php

namespace App\Http\Controllers;

use App\Models\UserFormGuide;
use App\Services\Tasks\AcademyOnboardingTask;
use App\Services\RolePreviewContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FormGuideController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'guide_key' => ['required', 'string', 'max:100'],
        ]);

        app(RolePreviewContext::class)->assertWritable();
        abort_if(str_starts_with($data['guide_key'], AcademyOnboardingTask::GUIDE_PREFIX), 422);

        UserFormGuide::updateOrCreate(
            [
                'user_id' => $request->user()->getAuthIdentifier(),
                'form_key' => $data['guide_key'],
            ],
            [
                'seen_at' => now(),
            ],
        );

        return response()->json(['ok' => true]);
    }

    public function academy(Request $request, AcademyOnboardingTask $onboarding): JsonResponse
    {
        app(RolePreviewContext::class)->assertWritable();
        $data = $request->validate(['step' => ['required', 'integer', 'min:1', 'max:'.AcademyOnboardingTask::GUIDE_STEPS]]);
        $progress = $onboarding->acknowledgeGuideStep($request->user(), (int) $data['step']);
        return response()->json(['ok' => true, 'progress' => $progress, 'complete' => $progress === AcademyOnboardingTask::GUIDE_STEPS])->header('Cache-Control', 'private, no-store');
    }
}
