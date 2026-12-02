<?php

use App\Models\Instruction;
use App\Models\KnowledgeImportMessage;
use App\Models\User;
use App\Services\Knowledge\TelegramKnowledgeInbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('users', fn (Blueprint $table) => $table->id());
    foreach ([
        '2026_04_27_033156_create_instruction_categories_table.php',
        '2026_04_27_033240_create_instructions_table.php',
        '2026_11_29_180000_add_parent_id_to_instruction_categories_table.php',
        '2026_12_02_120000_extend_instruction_knowledge_foundation.php',
        '2026_12_02_230000_create_knowledge_import_messages_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    DB::table('users')->insert(['id' => 1]);
    $this->actor = new User(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actor->id = 1;
    Storage::fake('local');
    Storage::disk('local')->makeDirectory('knowledge-inbox/uploads');
    $this->archive = 'knowledge-inbox/uploads/test.zip';
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($this->archive), ZipArchive::CREATE);
    $zip->addFromString('export/messages.html', '<html><body><div class="page_header">Тест</div><div class="message default" id="message1"><div class="text">Правило &lt;script&gt;<br>Строка 2</div></div><div class="message default" id="message2"><div class="text">Вторая запись</div></div><div class="message default" id="message3"><div class="media_wrap"><a href="photos/a.jpg">Фото</a></div></div></body></html>');
    $zip->addFromString('export/photos/a.jpg', 'fixture');
    $zip->close();
});

afterEach(function (): void {
    DB::purge('sqlite');
});

it('imports HTML into a private review queue, deduplicates and combines selected text into a closed draft', function (): void {
    $service = app(TelegramKnowledgeInbox::class);
    expect($service->import($this->actor, $this->archive, 'staff-forum')['new'])->toBe(3)
        ->and($service->import($this->actor, $this->archive, 'staff-forum')['duplicate'])->toBe(3)
        ->and(Instruction::query()->count())->toBe(0);
    $ids = KnowledgeImportMessage::query()->whereIn('message_id', [1, 2])->pluck('id')->all();
    $draft = $service->createDraft($this->actor, $ids, 'Рабочее правило');
    expect($draft->status)->toBe('draft')
        ->and($draft->is_public)->toBeFalse()
        ->and($draft->blocks[0]['data']['content'])->toContain('&lt;script&gt;', 'Строка 2')
        ->and($draft->source_metadata['message_ids'])->toBe(['1', '2'])
        ->and(KnowledgeImportMessage::where('status', 'converted')->count())->toBe(2);
    expect(fn () => $service->createDraft($this->actor, $ids, 'Повтор'))->toThrow(ValidationException::class);
    $media = KnowledgeImportMessage::where('message_id', 3)->sole();
    expect($media->media[0]['available'])->toBeTrue();
    expect(fn () => $service->createDraft($this->actor, [$media->id], 'Фото'))->toThrow(ValidationException::class);
    expect($media->fresh()->status)->toBe('pending');
});

it('denies importing for non-admins', function (): void {
    $this->actor->role = 'cleaner';
    expect(fn () => app(TelegramKnowledgeInbox::class)->import($this->actor, $this->archive, 'staff-forum'))
        ->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
});
