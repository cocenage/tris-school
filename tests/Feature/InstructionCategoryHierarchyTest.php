<?php

use App\Models\InstructionCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    (require database_path('migrations/2026_04_27_033156_create_instruction_categories_table.php'))->up();
    InstructionCategory::create(['title' => 'Existing category', 'slug' => 'existing']);
    (require database_path('migrations/2026_11_29_180000_add_parent_id_to_instruction_categories_table.php'))->up();
    (require database_path('migrations/2026_12_07_000000_add_card_size_to_instruction_categories_table.php'))->up();
});

afterEach(function (): void {
    DB::purge('sqlite');
});

it('keeps existing categories at the root and supports subcategories', function (): void {
    $parent = InstructionCategory::where('slug', 'existing')->firstOrFail();
    $child = InstructionCategory::create(['title' => 'Kitchen', 'slug' => 'kitchen', 'parent_id' => $parent->id]);

    expect($parent->parent_id)->toBeNull()
        ->and($child->parent->id)->toBe($parent->id)
        ->and($parent->children()->sole()->id)->toBe($child->id);
});

it('rejects a third category level', function (): void {
    $parent = InstructionCategory::where('slug', 'existing')->firstOrFail();
    $child = InstructionCategory::create(['title' => 'Kitchen', 'slug' => 'kitchen', 'parent_id' => $parent->id]);

    expect(fn () => InstructionCategory::create([
        'title' => 'Ovens', 'slug' => 'ovens', 'parent_id' => $child->id,
    ]))->toThrow(ValidationException::class);
});

it('rejects self parenting and moving a category with children under another root', function (): void {
    $parent = InstructionCategory::where('slug', 'existing')->firstOrFail();
    $other = InstructionCategory::create(['title' => 'Other', 'slug' => 'other']);
    InstructionCategory::create(['title' => 'Kitchen', 'slug' => 'kitchen', 'parent_id' => $parent->id]);

    expect(fn () => $other->update(['parent_id' => $other->id]))->toThrow(ValidationException::class);
    expect(fn () => $parent->update(['parent_id' => $other->id]))->toThrow(ValidationException::class);
    expect($parent->fresh()->parent_id)->toBeNull();
});

it('keeps existing and new categories full width unless compact is selected', function (): void {
    $existing = InstructionCategory::where('slug', 'existing')->firstOrFail();
    $new = InstructionCategory::create(['title' => 'New category', 'slug' => 'new']);
    expect($existing->card_size)->toBe('full')
        ->and($new->fresh()->card_size)->toBe('full');
    $existing->update(['card_size' => 'compact']);
    expect($existing->fresh()->card_size)->toBe('compact');
});
