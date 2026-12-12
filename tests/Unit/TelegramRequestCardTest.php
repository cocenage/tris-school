<?php

use App\Services\Forms\TelegramRequestCard;

it('uses the same status labels for text and structured staff requests', function (): void {
    expect(TelegramRequestCard::status('approved'))->toBe('✅ Одобрено')
        ->and(TelegramRequestCard::status('issued'))->toBe(TelegramRequestCard::status('approved'))
        ->and(TelegramRequestCard::status('partially_issued'))->toBe(TelegramRequestCard::status('partially_approved'))
        ->and(TelegramRequestCard::status('reviewed'))->toBe('✅ Рассмотрено')
        ->and(TelegramRequestCard::status('pending'))->toBe('🟡 Ожидает решения');
});

it('counts all attachment kinds and omits the section when empty', function (): void {
    expect(TelegramRequestCard::attachments([]))->toBe([])
        ->and(implode("\n", TelegramRequestCard::attachments([
            ['mime' => 'image/jpeg'], ['mime' => 'video/mp4'], ['mime' => 'application/pdf'],
            ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ])))->toContain('Прикреплено файлов: 4', 'Фото: 1', 'Видео: 1', 'Документы: 2');
});

it('does not claim push was delivered to the device', function (): void {
    expect(TelegramRequestCard::delivery('push_accepted'))->toContain('доставка не подтверждена');
});

it('uses a stable fingerprint for attachments and distinguishes different files', function (): void {
    $file = ['path' => 'staff-forms/feedback/a.pdf', 'name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 10];
    expect(\App\Jobs\DeliverStaffFormAttachment::fingerprint($file))
        ->toBe(\App\Jobs\DeliverStaffFormAttachment::fingerprint($file))
        ->not->toBe(\App\Jobs\DeliverStaffFormAttachment::fingerprint(array_replace($file, ['path' => 'staff-forms/feedback/b.pdf'])));
});

it('bounds large Telegram text without losing the decision status or injecting HTML', function (): void {
    $html = '<b>TRIS ACADEMY</b>'.str_repeat('😀 &lt;script&gt;', 2000);
    $result = TelegramRequestCard::fit($html, 'approved', 3900);
    $plain = html_entity_decode(strip_tags($result), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    expect(strlen(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')) / 2)->toBeLessThanOrEqual(3900)
        ->and($result)->toContain('Одобрено', 'Полная информация в Academy.')
        ->not->toContain('<script>');
});
