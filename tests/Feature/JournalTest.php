<?php

use App\Models\User;
use App\Services\Journal\JournalService;
use Illuminate\Support\Facades\DB;
use Tests\Support\TrisAuthTestDatabase;

beforeEach(function (): void {
    TrisAuthTestDatabase::migrate();
    if (! \Illuminate\Support\Facades\Schema::hasTable('journal_events')) {
        $migration = require database_path('migrations/2026_11_30_180000_create_journal_tables.php');
        $migration->up();
    }
});

it('shows public and own events only and records read status per user', function () {
    $employee = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $other = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    app(JournalService::class)->publish(['type' => 'news', 'title' => 'Обновление', 'body' => 'Новая версия', 'important' => true]);
    JournalService::recordRequest($employee->id, 'day_off', 42, 'rejected', 'revision-1');
    JournalService::recordRequest($employee->id, 'day_off', 42, 'rejected', 'revision-1');
    JournalService::recordRequest($other->id, 'salary', 99, 'approved', 'revision-1');

    $private = DB::table('journal_events')->where('user_id', $employee->id)->first();
    $foreign = DB::table('journal_events')->where('user_id', $other->id)->first();
    $public = DB::table('journal_events')->whereNull('user_id')->first();
    expect(DB::table('journal_events')->count())->toBe(3);
    $this->actingAs($employee)->getJson(route('focus.journal'))->assertOk()
        ->assertJsonCount(2, 'items')->assertJsonPath('important', true)
        ->assertJsonPath('items.0.title', 'Заявка отклонена')
        ->assertJsonPath('items.0.url', '/applications?request=day_off%3A42');
    $this->postJson(route('focus.journal.read', $foreign->id))->assertNotFound();
    $this->postJson(route('focus.journal.read', $public->id))->assertOk();
    $this->postJson(route('focus.journal.read', $public->id))->assertOk();
    $this->getJson(route('focus.journal'))->assertJsonPath('important', false)->assertJsonPath('unread', true);
    $this->postJson(route('focus.journal.read', $private->id))->assertOk();
    $this->getJson(route('focus.journal'))->assertJsonPath('unread', false);
    $this->actingAs($other)->getJson(route('focus.journal'))->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('important', true);
});

it('paginates without duplicating journal entries and restricts publications to admins', function () {
    $employee = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $admin = User::factory()->create(['status' => 'approved', 'role' => 'admin', 'is_active' => true]);
    $publication = ['type' => 'news', 'title' => 'Новости', 'body' => 'Текст'];
    $this->actingAs($employee)->postJson(route('focus.journal.publish'), $publication)->assertForbidden();
    $this->actingAs($admin)->from(route('mobile.push.admin'))->post(route('focus.journal.publish'), $publication)->assertRedirect(route('mobile.push.admin'));
    for ($i = 0; $i < 20; $i++) {
        app(JournalService::class)->publish($publication);
    }
    $first = $this->actingAs($employee)->getJson(route('focus.journal'))->assertOk()->assertJsonCount(20, 'items')->json();
    expect($first['before'])->not->toBeNull();
    $this->getJson(route('focus.journal', ['before' => $first['before']]))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('before', null);
});

it('filters Academy updates independently of other events and restricts destinations to known sections', function () {
    $employee = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $admin = User::factory()->create(['status' => 'approved', 'role' => 'admin', 'is_active' => true]);
    $publication = ['type' => 'academy', 'title' => 'Быстрые действия', 'body' => 'Новые возможности'];
    $this->actingAs($admin)->postJson(route('focus.journal.publish'), $publication + ['destination' => 'https://example.com'])->assertUnprocessable();
    $this->from(route('mobile.push.admin'))->post(route('focus.journal.publish'), $publication + ['destination' => 'page-applications'])->assertRedirect(route('mobile.push.admin'));
    app(JournalService::class)->publish(['type' => 'news', 'title' => 'Новости компании', 'body' => 'Текст']);
    $url = route('focus.journal', ['type' => 'academy']);
    $item = $this->actingAs($employee)->getJson($url)->assertOk()
        ->assertJsonCount(1, 'items')->assertJsonPath('unread', true)
        ->assertJsonPath('items.0.url', route('page-applications', [], false))->json('items.0');
    $this->postJson(route('focus.journal.read', $item['id']))->assertOk();
    $this->getJson($url)->assertJsonPath('unread', false);
    $this->getJson(route('focus.journal'))->assertJsonPath('unread', true);
});

it('marks only already published events for the opened owned request and preserves unrelated unread events', function () {
    $employee = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $other = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $this->travelTo(\Carbon\Carbon::parse('2026-12-05 10:00:00'));
    JournalService::recordRequest($employee->id, 'day_off', 42, 'in_progress', 'first');
    JournalService::recordRequest($employee->id, 'day_off', 42, 'approved', 'second');
    JournalService::recordRequest($employee->id, 'salary', 42, 'approved', 'other-kind');
    JournalService::recordRequest($other->id, 'day_off', 42, 'approved', 'other-user');
    $seenAt = now();
    $this->travel(1)->minutes();
    JournalService::recordRequest($employee->id, 'day_off', 42, 'approved', 'later');
    JournalService::markRequestRead($employee->id, 'day_off', 42, $seenAt);
    JournalService::markRequestRead($employee->id, 'day_off', 42, $seenAt);
    expect(DB::table('journal_reads')->count())->toBe(2);
    $this->actingAs($employee)->getJson(route('focus.journal'))->assertOk()
        ->assertJsonCount(4, 'items')->assertJsonPath('items.0.read', false)
        ->assertJsonPath('items.1.read', false)->assertJsonPath('items.2.read', true)
        ->assertJsonPath('items.3.read', true)->assertJsonPath('unread', true);
    $this->actingAs($other)->getJson(route('focus.journal'))->assertJsonPath('items.0.read', false);
});

it('serves journal and badge summary only to an authorized mobile pilot session in production', function () {
    $employee = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $other = User::factory()->create(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $original = app()->environment();
    config(['mobile_preview.enabled' => true, 'mobile_preview.user_ids' => (string) $employee->id]);
    $this->mock(\App\Services\UserApplicationBadgeService::class, fn ($mock) => $mock->shouldReceive('count')->once()->with($employee->id)->andReturn(3));
    try {
        app()->detectEnvironment(fn () => 'production');
        JournalService::recordRequest($employee->id, 'day_off', 42, 'approved', 'pilot');
        JournalService::recordRequest($other->id, 'day_off', 42, 'approved', 'outside-pilot');
        $this->actingAs($employee)->getJson(route('focus.journal'))->assertForbidden();
        $this->withSession([\App\Services\MobilePreview::SESSION_KEY => (string) $employee->id])
            ->getJson(route('focus.journal'))->assertOk()->assertJsonCount(1, 'items');
        $this->getJson(route('focus.notifications.summary'))->assertOk()->assertJsonPath('requests', 3);
        $this->actingAs($other)->getJson(route('focus.notifications.summary'))->assertForbidden();
        expect(DB::table('journal_events')->count())->toBe(1);
    } finally {
        app()->detectEnvironment(fn () => $original);
    }
});
