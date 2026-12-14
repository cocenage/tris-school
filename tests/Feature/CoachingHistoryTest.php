<?php

use App\Models\Coaching;
use App\Models\User;
use App\Services\ProfileActivityTimeline;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.key' => str_repeat('t', 32)]);
    foreach (['coachings', 'control_responses', 'controls', 'apartments', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status')->default('approved');
        $table->boolean('is_active')->default(true);
        $table->date('work_started_at')->nullable();
        $table->timestamps();
    });
    foreach (['controls', 'apartments'] as $tableName) {
        Schema::create($tableName, function (Blueprint $table) use ($tableName) {
            $table->id();
            $table->string('name')->nullable();
            if ($tableName === 'apartments') {
                $table->string('address')->nullable();
                $table->string('code')->nullable();
            }
        });
    }
    Schema::create('control_responses', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('cleaner_id');
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('control_id')->nullable();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->date('inspection_date')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->timestamp('sent_at')->nullable();
        $table->text('comment')->nullable();
        $table->integer('score_percent')->nullable();
        $table->integer('total_points')->default(0);
        $table->integer('max_points')->default(0);
        $table->string('result_zone')->nullable();
        $table->string('status')->default('sent');
        $table->timestamps();
    });
    (require database_path('migrations/2026_10_24_000000_create_coachings_table.php'))->up();
    $this->cleaner = User::create(['name' => 'Timeline cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->supervisor = User::create(['name' => 'Timeline supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
});

afterEach(function () {
    foreach (['coachings', 'control_responses', 'controls', 'apartments', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

function historyFixture(int $cleaner, int $supervisor, string $type, string $date, string $text): int
{
    return DB::table($type === 'control' ? 'control_responses' : 'coachings')->insertGetId([
        $type === 'control' ? 'cleaner_id' : 'user_id' => $cleaner,
        'supervisor_id' => $supervisor, 'inspection_date' => $date,
        $type === 'control' ? 'comment' : 'reason' => $text,
    ]);
}

it('merges control and coaching history with stable SQL pagination and type and date filters', function () {
    historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-22', 'Earlier');
    $control = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-24', 'Latest control');
    $coaching = historyFixture($this->cleaner->id, $this->supervisor->id, 'coaching', '2026-10-24', 'Latest coaching');
    $timeline = app(ProfileActivityTimeline::class);
    $first = $timeline->paginateForCleaner($this->cleaner->id, perPage: 1);
    expect($first->total())->toBe(3)->and($first->first()->item_type)->toBe('coaching')->and($first->first()->id)->toBe($coaching);
    Paginator::currentPageResolver(fn () => 2);
    $second = $timeline->paginateForCleaner($this->cleaner->id, perPage: 1);
    expect($second->first()->item_type)->toBe('control')->and($second->first()->id)->toBe($control);
    Paginator::currentPageResolver(fn () => 1);
    expect($timeline->paginateForCleaner($this->cleaner->id, 'coaching')->total())->toBe(1)
        ->and($timeline->paginateForCleaner($this->cleaner->id, 'control')->total())->toBe(2)
        ->and($timeline->paginateForCleaner($this->cleaner->id, dateFrom: '2026-10-24', dateTo: '2026-10-24')->total())->toBe(2);
});

it('keeps the cleaner history scoped to the logged-in person and preserves the conducted-control filter through legacy links', function () {
    $other = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    historyFixture($this->cleaner->id, $this->supervisor->id, 'coaching', '2026-10-24', 'Visible coaching');
    historyFixture($other->id, $this->supervisor->id, 'coaching', '2026-10-24', 'Private coaching');
    historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-23', 'Visible control');
    $history = app(\App\Services\UnifiedChecksHistory::class);
    expect($history->paginate($this->cleaner)->total())->toBe(2)
        ->and($history->paginate($this->cleaner, ['type' => 'coaching'])->total())->toBe(1)
        ->and($history->paginate($this->supervisor, ['type' => 'control', 'checkerId' => (string) $this->supervisor->id])->total())->toBe(1);
    $this->actingAs($this->cleaner)->get(route('page-profile.checks'))->assertRedirect(route('page-checks', ['fromProfile' => (string) $this->cleaner->id]));
    $this->actingAs($this->supervisor)->get(route('page-profile.checks', ['tab' => 'conducted']))
        ->assertRedirect(route('page-checks', ['fromProfile' => (string) $this->supervisor->id, 'type' => 'control', 'checkerId' => (string) $this->supervisor->id]));
});

it('allows administrators and supervisors to open an employee combined history', function () {
    historyFixture($this->cleaner->id, $this->supervisor->id, 'coaching', '2026-10-24', 'Admin timeline coaching');
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $url = route('page-profile.employee-history', $this->cleaner);
    $target = route('page-checks', ['employeeId' => (string) $this->cleaner->id]);
    $this->actingAs($admin)->get($url)->assertRedirect($target);
    $this->actingAs($this->cleaner)->get($url)->assertForbidden();
    $this->actingAs($this->supervisor)->get($url)->assertRedirect($target);
    expect(app(\App\Services\UnifiedChecksHistory::class)->paginate($admin, ['employeeId' => (string) $this->cleaner->id])->total())->toBe(1);
});

it('includes coaching counts in the existing admin roster and preserves its activity filter', function () {
    historyFixture($this->cleaner->id, $this->supervisor->id, 'coaching', '2026-10-24', 'Roster coaching');
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    Livewire::actingAs($admin)->test('profile.page-staff-history')
        ->assertSee('Timeline cleaner')->assertSee('Коучинги: 1')
        ->set('activityFilter', 'no_items')->assertDontSee('Timeline cleaner')->assertSee('Timeline supervisor')
        ->set('activityFilter', 'has_items')->assertSee('Timeline cleaner')->assertDontSee('Timeline supervisor');
    Livewire::actingAs($this->cleaner)->test('profile.page-staff-history')->assertForbidden();
    Livewire::actingAs($this->supervisor)->test('profile.page-staff-history')->assertSee('Timeline cleaner');
});

it('immediately includes a newly saved coaching in the right cleaner history without changing controls', function () {
    $controlId = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-23', 'Existing control remains');
    $before = DB::table('control_responses')->where('id', $controlId)->first();
    $admin = User::create(['name' => 'Admin author', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $other = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);

    Livewire::actingAs($admin)->test('forms.page-coaching-create')
        ->set('cleanerId', $this->cleaner->id)
        ->set('conductedDate', '2026-10-20')
        ->set('description', 'New coaching in employee history')
        ->call('save')->assertHasNoErrors();

    $record = Coaching::query()->sole();
    $history = app(\App\Services\UnifiedChecksHistory::class);
    $filters = ['employeeId' => (string) $this->cleaner->id];
    expect($history->paginate($admin, $filters)->total())->toBe(2)
        ->and($history->paginate($admin, $filters + ['type' => 'coaching'])->first()->id)->toBe($record->id)
        ->and($history->paginate($admin, $filters + ['type' => 'control'])->first()->id)->toBe($controlId)
        ->and($history->paginate($admin, ['employeeId' => (string) $other->id])->total())->toBe(0);
    expect(DB::table('control_responses')->where('id', $controlId)->first())->toEqual($before);
});

it('shows individual controls by zone and searches within the permitted lists', function () {
    $apartment = DB::table('apartments')->insertGetId(['name' => 'Alpini']);
    $green = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-24', 'Green control');
    $yellow = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-23', 'Yellow control');
    $red = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-22', 'Red control');
    foreach ([$green => 'green', $yellow => 'yellow', $red => 'red'] as $id => $zone) {
        DB::table('control_responses')->where('id', $id)->update([
            'result_zone' => $zone,
            'apartment_id' => $id === $green ? $apartment : null,
        ]);
    }

    $history = app(\App\Services\UnifiedChecksHistory::class);
    expect($history->paginate($this->supervisor, ['type' => 'control'])->total())->toBe(3)
        ->and($history->paginate($this->supervisor, ['type' => 'control', 'zone' => 'yellow'])->total())->toBe(1)
        ->and($history->paginate($this->cleaner, ['type' => 'control', 'zone' => 'yellow'])->total())->toBe(2)
        ->and($history->paginate($this->cleaner, ['type' => 'control', 'zone' => 'red'])->total())->toBe(2)
        ->and($history->paginate($this->supervisor, ['type' => 'control', 'zone' => 'red'])->first()->id)->toBe($red)
        ->and($history->paginate($this->cleaner, ['search' => 'Alpini'])->first()->id)->toBe($green);
    $this->actingAs($this->cleaner)->get(route('page-profile.all-checks'))->assertForbidden();
    $this->actingAs($this->supervisor)->get(route('page-profile.all-checks', ['zone' => 'red']))
        ->assertRedirect(route('page-checks', ['type' => 'control', 'fromProfile' => (string) $this->supervisor->id, 'zone' => 'red']));
});


it('creates a coaching from the actual submitted control and preserves the source link in both directions', function () {
    $id = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-23', 'Source inspection');

    Livewire::actingAs($this->supervisor)->withQueryParams(['control_response' => (string) $id])
        ->test('forms.page-coaching-create')
        ->assertSet('sourceControlId', $id)
        ->assertSet('cleanerId', $this->cleaner->id)
        ->set('conductedDate', '2026-10-24')
        ->set('description', 'Отработали исходные ошибки.')
        ->call('save')->assertHasNoErrors();

    $coaching = Coaching::query()->sole();
    $source = \App\Models\ControlResponse::findOrFail($id);
    $links = app(\App\Services\Controls\CoachingControlLinks::class);

    expect($links::ids($coaching->control_response_ids))->toBe([$id])
        ->and($links->forCoaching($coaching, $this->cleaner)->modelKeys())->toBe([$id])
        ->and($links->forControl($source, $this->cleaner)->first()->id)->toBe($coaching->id);

    $other = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    expect($links->forCoaching($coaching, $other))->toBeEmpty()
        ->and($links->forControl($source, $other))->toBeEmpty();

    $coaching->update(['user_id' => $other->id]);
    expect($links->forCoaching($coaching, $this->supervisor))->toBeEmpty()
        ->and($links->forControl($source, $this->supervisor))->toBeEmpty();
});

it('does not allow coaching on an unfinished control or for another cleaner', function () {
    $id = historyFixture($this->cleaner->id, $this->supervisor->id, 'control', '2026-10-23', 'Source inspection');
    $other = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);

    Livewire::actingAs($this->supervisor)->withQueryParams(['control_response' => (string) $id])
        ->test('forms.page-coaching-create')
        ->set('cleanerId', $other->id)
        ->set('conductedDate', '2026-10-24')
        ->set('description', 'Не тот сотрудник.')
        ->call('save')->assertHasErrors('cleanerId');

    DB::table('control_responses')->where('id', $id)->update(['status' => 'draft']);
    $this->actingAs($this->supervisor)->get(route('page-coachings.create', ['control_response' => $id]))->assertForbidden();
    expect(Coaching::query()->count())->toBe(0);
});
