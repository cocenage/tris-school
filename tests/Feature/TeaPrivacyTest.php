<?php

use App\Filament\Resources\TeaCategories\TeaCategoryResource;
use App\Models\TeaCategory;
use App\Models\TeaMeeting;
use App\Models\User;
use App\Services\EmployeeDossier;
use App\Services\UnifiedChecksHistory;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema as FilamentSchema;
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
    foreach (['2026_12_01_120000_create_employee_dossier_records_table', '2026_12_19_235900_create_tea_meetings', '2026_12_23_212500_add_is_active_to_tea_categories'] as $file) {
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
    $this->category->update(['questions' => ['New?'], 'is_active' => false]);
    Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $row->id])->assertSee('First?');
    expect($row->fresh()->answers[0]['question'])->toBe('First?')
        ->and(TeaMeeting::tasks($host, '2025-01-01', now())[0]['done'])->toBeTrue()
        ->and(app(UnifiedChecksHistory::class)->paginate($host, ['type' => 'tea'])->total())->toBe(1)
        ->and(app(UnifiedChecksHistory::class)->paginate($guest, ['type' => 'tea'])->total())->toBe(0);
});

it('keeps headings and notes in the meeting snapshot without requiring answers for them', function () {
    $category = TeaCategory::create(['name' => 'Long meeting category', 'questions' => [
        ['type' => 'heading', 'text' => 'Жизнь до Италии'],
        ['type' => 'note', 'text' => 'Расскажите о прошлом опыте.'],
        ['type' => 'question', 'text' => 'Кем вы работали?'],
    ]]);

    Livewire::actingAs($this->people[1])->test('forms.page-tea')
        ->assertSee(TeaCategoryResource::getUrl('create'))
        ->set('employeeId', 3)->set('hostId', 1)->set('date', '2025-01-03')
        ->set('categoryId', $category->id)
        ->assertSee('Жизнь до Италии')->assertSee('Расскажите о прошлом опыте.')
        ->set('answers.2', 'В клининге')->call('save')->assertHasNoErrors();

    $meeting = TeaMeeting::firstOrFail();
    expect($meeting->answers)->toBe([
        ['type' => 'heading', 'text' => 'Жизнь до Италии'],
        ['type' => 'note', 'text' => 'Расскажите о прошлом опыте.'],
        ['question' => 'Кем вы работали?', 'answer' => 'В клининге'],
    ]);
    Livewire::actingAs($this->people[1])->test('forms.page-tea', ['meeting' => $meeting->id])
        ->assertSee('Жизнь до Италии')->assertSee('В клининге');
    Livewire::actingAs($this->people[2])->test('forms.page-tea')
        ->assertDontSee(TeaCategoryResource::getUrl('create'));
    expect(collect(TeaCategoryResource::form(FilamentSchema::make())->getComponents())
        ->first(fn ($field) => $field instanceof Toggle && $field->getName() === 'is_active'))->not->toBeNull();
});

it('hides inactive categories and rejects an old selection after deactivation', function () {
    $hidden = TeaCategory::create(['name' => 'Hidden meeting topic', 'questions' => ['Hidden question?'], 'is_active' => false]);

    Livewire::actingAs($this->people[2])->test('forms.page-tea')
        ->assertSee('Test')->assertDontSee('Hidden meeting topic')
        ->set('categoryId', $hidden->id)->assertSet('questions', []);

    $form = Livewire::actingAs($this->people[2])->test('forms.page-tea')
        ->set('employeeId', 3)->set('date', '2025-01-03')
        ->set('categoryId', $this->category->id)->assertSee('First?')
        ->set('answers.0', 'Answer');
    $this->category->update(['is_active' => false]);
    $form->call('save')->assertHasErrors(['categoryId']);
    expect(TeaMeeting::count())->toBe(0);
});

it('lets the host revise a submitted meeting for 24 hours without creating a duplicate', function () {
    $host = $this->people[2];
    Livewire::actingAs($host)->test('forms.page-tea')
        ->set('employeeId', 3)->set('date', '2025-01-03')->set('categoryId', $this->category->id)
        ->set('answers.0', 'Первый ответ')->call('save')->assertHasNoErrors();
    $meeting = TeaMeeting::firstOrFail();
    $submission = $meeting->submission;
    $submittedAt = $meeting->submitted_at;

    $this->category->update(['is_active' => false]);
    Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $meeting->id])
        ->assertSee('Редактировать')->call('startEditing')->assertSet('answers.0', 'Первый ответ')
        ->set('answers.0', 'Исправленный ответ')->call('save')->assertHasNoErrors();
    expect(TeaMeeting::count())->toBe(1)
        ->and($meeting->fresh()->answers[0]['answer'])->toBe('Исправленный ответ')
        ->and($meeting->fresh()->submission)->toBe($submission)
        ->and($meeting->fresh()->submitted_at->equalTo($submittedAt))->toBeTrue();

    $other = TeaCategory::create(['name' => 'Другая категория', 'questions' => ['Другой вопрос?']]);
    Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $meeting->id])
        ->call('startEditing')->call('selectCategory', $other->id)
        ->set('answers.0', 'Новый ответ')->call('save')->assertHasNoErrors();
    expect($meeting->fresh()->category_id)->toBe($other->id)
        ->and($meeting->fresh()->answers[0]['question'])->toBe('Другой вопрос?');

    Livewire::actingAs($this->people[1])->test('forms.page-tea', ['meeting' => $meeting->id])
        ->assertDontSee('Редактировать')->call('startEditing')->assertForbidden();
    $editing = Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $meeting->id])
        ->call('startEditing')->set('answers.0', 'Просроченная правка');
    DB::table('tea_meetings')->where('id', $meeting->id)->update(['created_at' => now()->subDay()->subSecond()]);
    $editing->call('save')->assertForbidden();
    expect($meeting->fresh()->answers[0]['answer'])->toBe('Новый ответ');
    Livewire::actingAs($host)->test('forms.page-tea', ['meeting' => $meeting->id])
        ->assertDontSee('Редактировать')->call('startEditing')->assertForbidden();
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
