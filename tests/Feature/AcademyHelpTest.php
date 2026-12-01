<?php

use App\Models\Instruction;
use App\Models\InstructionCategory;
use App\Services\AcademyHelp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('users', fn (Blueprint $table) => $table->id());
    foreach ([
        '2026_04_27_033156_create_instruction_categories_table.php',
        '2026_04_27_033240_create_instructions_table.php',
        '2026_05_21_104841_add_telegram_keywords_to_instructions_table.php',
        '2026_11_29_180000_add_parent_id_to_instruction_categories_table.php',
        '2026_12_01_210000_seed_academy_help_articles.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
});

afterEach(function (): void {
    DB::purge('sqlite');
});

it('uses the knowledge articles for onboarding and context help', function (): void {
    $help = app(AcademyHelp::class);
    expect(Instruction::count())->toBe(12)
        ->and(InstructionCategory::where('slug', 'academy-help')->firstOrFail()->children()->count())->toBe(3)
        ->and($help->tour())->toHaveCount(5)
        ->and($help->article('feedback')?->title)->toBe('Обратная связь');

    $help->article('focus')->update(['short_description' => 'Новый текст из базы']);
    expect($help->tour()[0]['text'])->toBe('Новый текст из базы');
});

it('does not expose unpublished articles or inactive collections in contextual help', function (): void {
    $help = app(AcademyHelp::class);
    $help->article('feedback')->update(['status' => 'draft']);
    expect($help->article('feedback'))->toBeNull();

    InstructionCategory::where('slug', 'academy-help')->update(['is_active' => false]);
    expect($help->article('weekend'))->toBeNull()->and($help->tour())->toBe([]);
});

it('preserves editorial updates and does not recreate deleted articles when the seed repeats', function (): void {
    $help = app(AcademyHelp::class);
    $help->article('feedback')->update(['title' => 'Изменённая инструкция']);
    $help->article('salary')->delete();

    (require database_path('migrations/2026_12_01_210000_seed_academy_help_articles.php'))->up();

    expect($help->article('feedback')->title)->toBe('Изменённая инструкция')
        ->and($help->article('salary'))->toBeNull()
        ->and(Instruction::withTrashed()->count())->toBe(12);
});
