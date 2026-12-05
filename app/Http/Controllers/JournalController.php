<?php

namespace App\Http\Controllers;

use App\Services\Journal\JournalService;
use App\Services\RolePreviewContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class JournalController extends Controller
{
    private function guard(Request $request): int
    {
        abort_unless((app()->environment('mobiledev', 'testing') || \App\Services\MobilePreview::active($request)) && $request->user()?->isApproved(), 403);
        abort_if(app(RolePreviewContext::class)->displayRole() !== null, 403);
        abort_unless(in_array($request->user()->role, ['cleaner', 'supervisor', 'admin'], true), 403);

        return (int) $request->user()->id;
    }

    public function summary(Request $request, \App\Services\UserApplicationBadgeService $badges)
    {
        $userId = $this->guard($request);
        return response()->json(['requests' => $badges->count($userId)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, JournalService $journal)
    {
        $userId = $this->guard($request);
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1'], 'type' => ['nullable', 'in:academy']]);
        $query = $journal->visible($userId)->leftJoin('journal_reads', function ($join) use ($userId): void {
            $join->on('journal_reads.journal_event_id', '=', 'journal_events.id')->where('journal_reads.user_id', '=', $userId);
        });
        $query->when(isset($data['type']), fn ($q) => $q->where('journal_events.type', $data['type']));
        $unread = (clone $query)->whereNull('journal_reads.read_at');
        $hasUnread = (clone $unread)->exists();
        $hasImportant = (clone $unread)->where('journal_events.important', true)->exists();
        $rows = $query->when(isset($data['before']), fn ($q) => $q->where('journal_events.id', '<', $data['before']))
            ->orderByDesc('journal_events.id')->limit(21)->get([
                'journal_events.id', 'journal_events.type', 'journal_events.title', 'journal_events.body',
                'journal_events.url', 'journal_events.important', 'journal_events.published_at', 'journal_reads.read_at',
            ]);
        $items = $rows->take(20)->map(function ($row): array {
            $date = CarbonImmutable::parse($row->published_at, config('app.timezone'))->setTimezone('Europe/Rome');
            return [
                'id' => $row->id, 'type' => $row->type, 'title' => $row->title, 'body' => $row->body,
                'url' => $row->url, 'important' => (bool) $row->important, 'read' => $row->read_at !== null,
                'date' => $date->format('Y-m-d'), 'time' => $date->format('H:i'),
            ];
        })->values();
        return response()->json([
            'items' => $items, 'before' => $rows->count() > 20 ? $items->last()['id'] : null,
            'unread' => $hasUnread, 'important' => $hasImportant,
            'today' => CarbonImmutable::now('Europe/Rome')->format('Y-m-d'),
            'yesterday' => CarbonImmutable::now('Europe/Rome')->subDay()->format('Y-m-d'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request, int $event, JournalService $journal)
    {
        $userId = $this->guard($request);
        abort_unless($journal->visible($userId)->where('id', $event)->exists(), 404);
        DB::table('journal_reads')->insertOrIgnore([
            'journal_event_id' => $event, 'user_id' => $userId, 'read_at' => now(),
        ]);
        return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, JournalService $journal)
    {
        $this->guard($request);
        // Publication remains a DEV/admin operation until the production admin surface is approved.
        abort_unless(app()->environment('mobiledev', 'testing') && $request->user()->role === 'admin', 403);
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', JournalService::TYPES)],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'important' => ['nullable', 'boolean'],
            'destination' => ['nullable', 'in:'.implode(',', JournalService::UPDATE_DESTINATIONS)],
        ]);
        $journal->publish($data);
        return back()->with('journal_published', true);
    }
}
