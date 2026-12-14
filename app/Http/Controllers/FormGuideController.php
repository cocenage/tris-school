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
        abort_if(str_starts_with($data['guide_key'], 'tris-academy-intro-'), 422);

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
        $data = $request->validate(['lesson' => ['required', 'string', \Illuminate\Validation\Rule::in(AcademyOnboardingTask::GUIDE_IDS)]]);
        $step = array_search($data['lesson'], AcademyOnboardingTask::GUIDE_IDS, true) + 1;
        $progress = $onboarding->acknowledgeGuideStep($request->user(), $step);
        return response()->json(['ok' => true, 'progress' => $progress, 'complete' => $progress === AcademyOnboardingTask::GUIDE_STEPS])->header('Cache-Control', 'private, no-store');
    }
}
