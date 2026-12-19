<?php

use App\Filament\Resources\TeaCategories\TeaCategoryResource;
use App\Models\TeaCategory;
use App\Models\TeaMeeting;
use App\Models\User;
use App\Services\EmployeeDossier;
use App\Services\UnifiedChecksHistory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    config(['app.key' => str_repeat('t', 32), 'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
    DB::purge('sqlite');
    $this->withoutVite();
    Schema::create('users', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('role');
        $t->string('status')->default('approved');
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::create('apartments', fn (Blueprint $t) => $t->id());
    foreach (['admin', 'supervisor', 'cleaner', 'supervisor'] as $i => $role) {
        DB::table('users')->insert(['name' => 'Test '.$i, 'role' => $role]);
    }
    foreach (['2026_12_01_120000_create_employee_dossier_records_table', '2026_12_19_235900_create_tea_meetings'] as $file) {
        (require database_path("migrations/$file.php"))->up();
    }
    $this->people = User::all()->keyBy('id');
    $this->category = TeaCategory::create(['name' => 'Test', 'questions' => ['First?']]);
});

afterEach(fn () => DB::purge('sqlite'));

it('denies self access and keeps private notes and interviews private after demotion', function () {
    $dossier = app(EmployeeDossier::class);
    foreach ($this->people as $person) {
        $this->actingAs($person);
        expect(fn () => $dossier->summary($person))->toThrow(HttpException::class);
    }
    $person = $this->people[4];
    $this->actingAs($this->people[1]);
    $dossier->add($person, 'portrait', 'private');
    Livewire::actingAs($this->people[1])->test('forms.page-tea')
        ->set('employeeId', 4)->set('date', '2025-01-03')->set('categoryId', 1)
        ->set('answers.0', 'Secret')->call('save')->assertHasNoErrors();
    $meeting = TeaMeeting::firstOrFail();
    $person->update(['role' => 'cleaner']);
    $this->actingAs($this->people[2]);
    expect($dossier->summary($person)['portrait'])->toBeNull()
        ->and(app(UnifiedChecksHistory::class)->paginate($this->people[2], ['type' => 'tea'])->total())->toBe(0);
    Livewire::actingAs($this->people[2])->test('forms.page-tea', ['meeting' => $meeting->id])->assertForbidden();
    Livewire::actingAs($person)->test('forms.page-tea', ['meeting' => $meeting->id])->assertForbidden();
    Livewire::actingAs($this->people[1])->test('forms.page-tea', ['meeting' => $meeting->id])->assertSee('Secret');
});

it('separates guest completion from host submission and preserves question text', function () {
    $host = $this->people[2];
    $guest = $this->people[3];
    $row = TeaMeeting::create(['creator_id' => 1, 'host_id' => 2, 'employee_id' => 3, 'held_on' => '2025-01-01', 'time' => '10:00', 'submission' => Str::uuid()]);
    $this->actingAs($guest);
    $this->postJson(route('tea.done', $row), ['done' => true])->assertSuccessful();
    expect($row->fresh()->submitted_at)->toBeNull();
    Livewire::actingAs($this->people[4])->test('forms.page-tea', ['meeting' => $row->id])->assertForbidden();
    Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $row->id])
        ->set('categoryId', 1)->assertSee('First?')->set('answers.0', 'Answer')->call('save')->assertHasNoErrors();
    $this->category->update(['questions' => ['New?']]);
    expect($row->fresh()->answers[0]['question'])->toBe('First?')
        ->and(TeaMeeting::tasks($host, '2025-01-01', now())[0]['done'])->toBeTrue()
        ->and(app(UnifiedChecksHistory::class)->paginate($host, ['type' => 'tea'])->total())->toBe(1)
        ->and(app(UnifiedChecksHistory::class)->paginate($guest, ['type' => 'tea'])->total())->toBe(0);
});

it('plans a private invitation and refuses early or host swipes', function () {
    $this->actingAs($this->people[2]);
    expect(TeaCategoryResource::canAccess())->toBeFalse();
    $this->actingAs($this->people[1]);
    expect(TeaCategoryResource::canAccess())->toBeTrue();
    $this->get(route('tea.plan'))->assertOk()->assertSee('Создать задачу');
    $future = now('Europe/Rome')->addDays(2)->toDateString();
    $meeting = TeaMeeting::create(['creator_id' => 1, 'host_id' => 2, 'employee_id' => 3, 'held_on' => $future, 'time' => '12:00', 'submission' => Str::uuid()]);
    $this->actingAs($this->people[3])->postJson(route('tea.done', $meeting), ['done' => true])->assertForbidden();
    $this->actingAs($this->people[2])->postJson(route('tea.done', $meeting), ['done' => true])->assertForbidden();
    expect($meeting->fresh()->guest_done_at)->toBeNull();
});
