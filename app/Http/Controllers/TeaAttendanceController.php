<?php

namespace App\Http\Controllers;

use App\Models\TeaMeeting;
use Illuminate\Http\Request;

final class TeaAttendanceController extends Controller
{
    public function __invoke(Request $request, TeaMeeting $meeting)
    {
        abort_unless($request->user()->is($meeting->cleaner) && $meeting->time
            && $meeting->start()->isPast() && $request->boolean('done'), 403);
        TeaMeeting::whereKey($meeting)->whereNull('submitted_at')->whereNull('guest_done_at')
            ->update(['guest_done_at' => now()]);

        return response()->noContent();
    }
}
