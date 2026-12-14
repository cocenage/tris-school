<?php

namespace App\Services\Forms;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Shared HTML presentation for the six compact staff-form cards. */
final class TelegramRequestCard
{
    public static function employee(?User $user): string
    {
        $name = $user ? (trim((string) $user->name)
            ?: (trim((string) $user->telegram_first_name.' '.(string) $user->telegram_last_name)
                ?: (filled($user->telegram_username) ? '@'.ltrim((string) $user->telegram_username, '@') : 'Сотрудник #'.$user->id)))
            : 'Неизвестный сотрудник';
        $name = e(Str::limit($name, 120));
        if ($user && ctype_digit((string) $user->telegram_id)) {
            return '<a href="tg://user?id='.e((string) $user->telegram_id).'">'.$name.'</a>';
        }
        return $name;
    }

    public static function status(string $status): string
    {
        return match ($status) {
            'approved', 'issued' => '✅ Одобрено',
            'rejected', 'cancelled' => '❌ Отказано',
            'partially_approved', 'partially_issued' => '🟠 Частично одобрено',
            'in_progress' => '🔵 В работе',
            'reviewed', 'closed' => '✅ Рассмотрено',
            default => '🟡 Ожидает решения',
        };
    }

    public static function delivery(string $status): string
    {
        return match ($status) {
            'sent' => '✓ Ответ отправлен в Telegram',
            'push_accepted' => '✓ PUSH принят Firebase (доставка не подтверждена)',
            'failed' => '⚠️ Ответ сохранён, но не доставлен',
            'uncertain' => '⚠️ Результат доставки не подтверждён',
            default => '⏳ Ответ ожидает отправки',
        };
    }

    public static function header(string $title, Model $record): array
    {
        $record->loadMissing('user');
        return [
            '<b>TRIS ACADEMY</b>',
            '<b>'.e($title).'</b>',
            '',
            '👤 <b>Сотрудник:</b> '.self::employee($record->user),
            'Создано: '.($record->created_at?->copy()->timezone('Europe/Rome')->format('d.m.Y · H:i') ?? '—'),
            '',
            '<b>Содержание обращения</b>',
        ];
    }

    public static function decision(string $status): array
    {
        return ['', '<b>Результат рассмотрения</b>', '<b>'.self::status($status).'</b>'];
    }

    /** Keep decisions independent of the Telegram message size limit. */
    public static function fit(string $html, string $status, int $limit = 4096): string
    {
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (strlen(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')) / 2 <= $limit) {
            return $html;
        }
        // A Unicode code point occupies at most two UTF-16 code units.
        $excerpt = mb_substr($plain, 0, intdiv($limit - 200, 2));
        return '<b>'.self::status($status)."</b>\n\n".e($excerpt)."\n…\nПолная информация в Academy.";
    }

    public static function attachments(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $counts = ['Фото' => 0, 'Видео' => 0, 'Документы' => 0];
        foreach ($files as $file) {
            $mime = (string) ($file['mime'] ?? '');
            $counts[str_starts_with($mime, 'image/') ? 'Фото' : (str_starts_with($mime, 'video/') ? 'Видео' : 'Документы')]++;
        }
        $labels = [];
        foreach ($counts as $label => $count) {
            if ($count > 0) {
                $labels[] = $label.': '.$count;
            }
        }
        return ['', '<b>📎 Прикреплено файлов: '.count($files).'</b>', implode(' · ', $labels)];
    }
}
