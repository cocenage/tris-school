<?php

use App\Models\Instruction;
use App\Models\InstructionCategory;
use App\Models\User;
use App\Services\UserApplicationBadgeService;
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
        '2026_04_27_095010_create_tags_table.php',
        '2026_04_27_095014_create_taggables_table.php',
        '2026_05_21_104841_add_telegram_keywords_to_instructions_table.php',
        '2026_11_29_180000_add_parent_id_to_instruction_categories_table.php',
        '2026_12_02_120000_extend_instruction_knowledge_foundation.php',
        '2026_12_07_000000_add_card_size_to_instruction_categories_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }

    $this->rootCategory = InstructionCategory::create(['title' => 'Стандарты уборки', 'slug' => 'standards']);
    $this->childCategory = InstructionCategory::create(['title' => 'Кухня', 'slug' => 'kitchen', 'parent_id' => $this->rootCategory->id]);
    $this->article = Instruction::create([
        'title' => 'Очистка духовки',
        'slug' => 'oven',
        'status' => 'published',
        'is_public' => true,
        'instruction_category_id' => $this->childCategory->id,
        'telegram_keywords' => 'конфорка,плита',
        'blocks' => [['type' => 'text', 'data' => ['title' => 'Подготовка', 'content' => '<p>Съёмный противень.</p>']]],
    ]);
    Instruction::create([
        'title' => 'Скрытый черновик',
        'slug' => 'hidden-draft',
        'status' => 'draft',
        'instruction_category_id' => $this->childCategory->id,
    ]);
    $reader = new User(['status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    $reader->id = 1;
    $this->actingAs($reader);
    $this->mock(UserApplicationBadgeService::class)->shouldReceive('label')->andReturnNull();
    $this->withoutVite();
});

afterEach(function (): void {
    DB::purge('sqlite');
});

it('shows a root collection with articles from its active subcategories', function (): void {
    $this->get(route('page-home.instructions'))->assertOk()
        ->assertSee('Стандарты уборки')->assertSee('1 категория')
        ->assertSee(route('page-home.instructions.category', 'standards'), false)
        ->assertDontSee('Скрытый черновик');
});

it('renders full and compact root collections in the same grid without reordering them', function (): void {
    foreach (['inventory', 'antigoccia'] as $index => $slug) {
        $category = InstructionCategory::create([
            'title' => $slug,
            'slug' => $slug,
            'card_size' => 'compact',
            'sort_order' => $index + 1,
        ]);
        $this->article->additionalCategories()->attach($category->id);
    }

    $this->get(route('page-home.instructions'))->assertOk()
        ->assertSee('data-tris-collection-grid', false)
        ->assertSeeInOrder([
            'data-tris-collection="standards" data-tris-collection-size="full"',
            'data-tris-collection="inventory" data-tris-collection-size="compact"',
            'data-tris-collection="antigoccia" data-tris-collection-size="compact"',
        ], false)
        ->assertSee('col-span-1', false)
        ->assertSee('col-span-2', false)
        ->assertSee('data-tris-doc-mode="collection"', false)
        ->assertDontSee('Скрытый черновик');
});

it('opens the category and its article without changing the existing article slug', function (): void {
    $this->get(route('page-home.instructions.category', ['categorySlug' => 'standards', 'tab' => 'kitchen']))
        ->assertOk()->assertSee('Кухня')->assertSee('Очистка духовки')
        ->assertDontSee('Скрытый черновик');
    $this->get(route('page-home.instructions.single', 'oven'))
        ->assertOk()->assertSee('Подготовка')->assertSee('Съёмный противень');
});

it('excludes articles under inactive parent categories from the library and direct routes', function (): void {
    $this->rootCategory->update(['is_active' => false]);
    $this->get(route('page-home.instructions'))->assertOk()->assertDontSee('Очистка духовки');
    $this->get(route('page-home.instructions.category', 'standards'))->assertNotFound();
    $this->get(route('page-home.instructions.single', 'oven'))->assertNotFound();
});

it('finds an article using existing search keywords and document content', function (): void {
    foreach (['конфорка', 'противень'] as $query) {
        $this->get(route('page-home.instructions', ['q' => $query]))
            ->assertOk()->assertSee('Очистка духовки');
    }
});

it('uses the shared media viewer for the cover and multiple article images without downloads', function (): void {
    $this->article->update([
        'cover_image' => 'instructions/cover.jpg',
        'blocks' => [
            ['type' => 'image', 'data' => ['image' => 'instructions/first.jpg', 'caption' => 'Первое фото']],
            ['type' => 'image', 'data' => ['image' => 'instructions/second.jpg', 'caption' => 'Второе фото']],
        ],
    ]);

    $this->get(route('page-home.instructions.single', 'oven'))
        ->assertOk()
        ->assertSee('data-media-group="instruction-'.$this->article->id.'"', false)
        ->assertSee('data-media-title="Очистка духовки"', false)
        ->assertSeeInOrder(['instructions/cover.jpg', 'instructions/first.jpg', 'instructions/second.jpg'], false)
        ->assertSee('data-control-media', false)
        ->assertSee('Фотографии инструкции')
        ->assertSee('Предыдущее вложение')
        ->assertSee('Следующее вложение')
        ->assertDontSee('Попробуйте скачать оригинал.')
        ->assertDontSee('Скачать');
});


it('discovers one existing article in multiple categories without changing its identity or access', function (): void {
    $other = InstructionCategory::create(['title' => 'Текстиль', 'slug' => 'textile']);
    $this->article->additionalCategories()->attach($other->id);
    $this->article->update(['importance' => 'important', 'source_metadata' => [
        'provider' => 'telegram',
        'chat_id' => 'example-chat',
        'topic_id' => 'example-topic',
        'message_ids' => ['100', '101'],
    ]]);

    expect($this->article->fresh()->content_schema_version)->toBe(1)
        ->and($this->article->fresh()->source_metadata['message_ids'])->toBe(['100', '101'])
        ->and($this->article->fresh()->slug)->toBe('oven');

    $this->get(route('page-home.instructions.category', 'textile'))->assertOk()
        ->assertSee('Очистка духовки');
    $this->get(route('page-home.instructions.single', 'oven'))->assertOk();

    $this->rootCategory->update(['is_active' => false]);
    $this->get(route('page-home.instructions.category', 'textile'))->assertOk()
        ->assertDontSee('Очистка духовки');
    $this->get(route('page-home.instructions.single', 'oven'))->assertNotFound();
});


it('links published articles across categories by shared tags without exposing hidden records', function (): void {
    $tag = \App\Models\Tag::create(['name' => 'инвентарь', 'slug' => 'inventory']);
    $other = InstructionCategory::create(['title' => 'Другой раздел', 'slug' => 'other']);
    $related = Instruction::create([
        'title' => 'Связанная инструкция',
        'slug' => 'related',
        'status' => 'published',
        'is_public' => true,
        'instruction_category_id' => $other->id,
    ]);
    $hidden = Instruction::where('slug', 'hidden-draft')->firstOrFail();
    $unrelated = Instruction::create([
        'title' => 'Несвязанная инструкция',
        'slug' => 'unrelated',
        'status' => 'published',
        'is_public' => true,
    ]);
    foreach ([$this->article, $related, $hidden] as $article) {
        $article->tags()->attach($tag->id);
    }

    $this->get(route('page-home.instructions.single', 'oven'))->assertOk()
        ->assertSee('#инвентарь')
        ->assertSee('Связанные материалы')
        ->assertSee('Связанная инструкция')
        ->assertDontSee('Скрытый черновик')
        ->assertDontSee('Несвязанная инструкция');
    $this->get(route('page-home.instructions', ['tag' => 'inventory']))->assertOk()
        ->assertSee('Очистка духовки')
        ->assertSee('Связанная инструкция')
        ->assertDontSee('Скрытый черновик')
        ->assertDontSee('Несвязанная инструкция');
    $this->get(route('page-home.instructions', ['q' => 'инвентарь']))->assertOk()
        ->assertSee('Очистка духовки');

    $other->update(['is_active' => false]);
    $this->get(route('page-home.instructions.single', 'oven'))->assertOk()
        ->assertDontSee('Связанная инструкция');
    $this->get(route('page-home.instructions', ['tag' => 'inventory']))->assertOk()
        ->assertDontSee('Связанная инструкция');
});
