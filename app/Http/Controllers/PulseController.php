<?php

namespace App\Http\Controllers;

use App\Services\Pulse\PulseService;
use App\Services\Pulse\FocusDayService;
use Carbon\CarbonImmutable;
use App\Services\RolePreviewContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PulseController extends Controller
{
    public function __invoke(Request $request, PulseService $pulse, RolePreviewContext $preview, FocusDayService $day): JsonResponse
    {
        abort_unless($request->user()?->isApproved(), 403);
        abort_if($preview->isActive(), 403);
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);

        $now = CarbonImmutable::now('Europe/Rome');
        $snapshot = $pulse->snapshot($request->user(), $now);
        if ($request->boolean('focus') && app()->environment('mobiledev')) {
            $snapshot['focus'] = $day->snapshot($request->user(), $now);
        }

        return response()->json($snapshot)
            ->header('Cache-Control', 'private, no-store');
    }
    public function complete(Request $request, int $task, RolePreviewContext $preview, FocusDayService $day): JsonResponse
    {
        abort_unless(app()->environment('mobiledev') && $request->user()?->isApproved(), 403);
        $preview->assertWritable();
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);
        $data = $request->validate(['done' => ['required', 'boolean']]);
        $day->setCompletion($request->user(), $task, (bool) $data['done'], CarbonImmutable::now('Europe/Rome'));

        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }
}
