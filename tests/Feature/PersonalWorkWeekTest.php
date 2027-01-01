<?php

use App\Models\PersonalWorkBlock;
use App\Models\User;
use App\Services\Calendar\PersonalWorkWeek;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->originalConnection = config('database.default');
    config([
        'database.connections.workweek' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
        'database.default' => 'workweek',
    ]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
    });
    DB::table('users')->insert([['id' => 1], ['id' => 2]]);
    (require database_path('migrations/2026_12_31_140000_create_personal_work_blocks.php'))->up();
    $this->owner = (new User)->forceFill(['id' => 1]);
    $this->other = (new User)->forceFill(['id' => 2]);
    $this->week = app(PersonalWorkWeek::class);
});

afterEach(function () {
    DB::purge('workweek');
    config(['database.default' => $this->originalConnection]);
});

it('keeps weeks private and projects local hours across a daylight saving change', function () {
    $data = ['weekday' => 1, 'title' => 'Work', 'starts_at' => '09:00:00', 'ends_at' => '17:00:00'];
    $this->week->save($this->owner, $data);
    $this->week->save($this->other, array_merge($data, ['title' => 'Private']));
    $events = $this->week->events($this->owner, Carbon::parse('2026-03-23', 'Europe/Rome'), Carbon::parse('2026-04-06', 'Europe/Rome'));
    expect(array_column($events, 'title'))->toBe(['Work', 'Work', 'Work'])
        ->and($events[0]['meta']['display_time'])->toBe('09:00–17:00')
        ->and($events[1]['meta']['time_start'])->toBe('09:00')
        ->and($events[1]['meta']['time_end'])->toBe('17:00')
        ->and($events[1]['start']->toDateString())->toBe('2026-03-30')
        ->and($events[1]['start']->format('P'))->toBe('+02:00');

    $foreign = PersonalWorkBlock::where('user_id', 2)->firstOrFail();
    expect(fn () => $this->week->save($this->owner, $data, $foreign->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('rejects overlaps and invalid ranges while allowing adjacent intervals', function () {
    $data = ['weekday' => 1, 'title' => 'Work', 'starts_at' => '09:00:00', 'ends_at' => '12:00:00'];
    $first = $this->week->save($this->owner, $data);
    expect(fn () => $this->week->save($this->owner, array_merge($data, ['starts_at' => '11:00:00'])))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->week->save($this->owner, array_merge($data, ['ends_at' => '08:00:00'])))
        ->toThrow(ValidationException::class);
    $this->week->save($this->owner, array_merge($data, ['starts_at' => '12:00:00', 'ends_at' => '13:00:00']));
    $this->week->save($this->owner, $data, $first->id);
    expect(PersonalWorkBlock::count())->toBe(2);
});
