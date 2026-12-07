<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

final class TelegramAcademyReleasePreviewCommand extends Command
{
    protected $signature = 'telegram:academy-release-preview {user : Academy administrator ID} {gif : Absolute path to the original GIF} {--send : Actually send one private test message}';

    protected $description = 'Preview the Academy 1.0 announcement to exactly one explicitly selected admin; never broadcast';

    public const CAPTION = <<<'HTML'
<b>TRIS Academy 1.0! 🎰😳😍</b>

Всем привет! Кажется, Академия наконец-то стала тем приложением, которым я хотел её видеть.

Теперь это не просто место, где можно оставить заявку или найти рабочую инструкцию, а полноценный рабочий помощник, с которого удобно начинать свой день.

Что нового?

— <b>Фокус и Пульс</b> — персональная сводка всего важного на сегодня.
— <b>Планер</b> — задачи, рабочий график и календарь.
— <b>Виджеты Android</b> — Академия прямо на рабочем столе телефона.
— <b>Новое Меню</b> — глобальный поиск, справочники и уведомления.
— <b>Быстрые действия</b> — удерживайте кнопки нижней навигации.

И это далеко не всё. Мы также обновили заявки, контроли и Базу знаний.

В приложении вас ждёт знакомство с новой версией, а в Меню — статья обо всех изменениях.

Работы было проделано действительно много. Надеюсь, Академия сделает вашу работу немного проще, а вас — немного эффективнее!))

Добро пожаловать в <b>TRIS Academy 1.0</b>. 💙
HTML;

    public function handle(): int
    {
        $id = (string) $this->argument('user');
        if (! ctype_digit($id) || (int) $id < 1) {
            $this->error('Specify one Academy administrator ID.');
            return self::FAILURE;
        }
        $user = User::query()->whereKey($id)->where('role', 'admin')->where('status', 'approved')->where('is_active', true)->first();
        $chat = (string) $user?->telegram_id;
        if (! $user || ! ctype_digit($chat) || $chat === '0') {
            $this->error('Active approved administrator with a private Telegram ID not found.');
            return self::FAILURE;
        }
        $path = (string) $this->argument('gif');
        if (! is_file($path) || ! is_readable($path) || ! in_array(file_get_contents($path, false, null, 0, 6), ['GIF87a', 'GIF89a'], true) || filesize($path) > 50 * 1024 * 1024) {
            $this->error('Supply the original readable GIF, at most 50 MiB.');
            return self::FAILURE;
        }
        $this->info('Recipient: '.$user->name.' (Academy ID '.$user->id.'). One private message only.');
        if (! $this->option('send')) {
            $this->line(strip_tags(self::CAPTION));
            $this->info('Dry run. No Telegram request was made.');
            return self::SUCCESS;
        }
        $token = config('services.telegram.bot_token');
        if (! filled($token)) {
            $this->error('Telegram bot is not configured.');
            return self::FAILURE;
        }
        $stream = fopen($path, 'rb');
        if (! is_resource($stream)) {
            $this->error('Could not open GIF.');
            return self::FAILURE;
        }
        try {
            // No retries: an interrupted response may still mean Telegram accepted the message.
            $response = Http::withOptions(['force_ip_resolve' => config('services.telegram.ip_resolve', 'v6')])
                ->connectTimeout(10)->timeout(60)
                ->attach('animation', $stream, 'academy-1.0.gif', ['Content-Type' => 'image/gif'])
                ->post("https://api.telegram.org/bot{$token}/sendAnimation", [
                    'chat_id' => $chat,
                    'caption' => self::CAPTION,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode(['inline_keyboard' => [[['text' => 'Открыть Академию', 'url' => 'https://academy.trisservice.eu/home']]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            $messageId = $response->json('result.message_id');
            if (! $response->successful() || $response->json('ok') !== true || ! is_numeric($messageId)) {
                $this->error('Telegram did not confirm delivery. Check the recipient chat before retrying.');
                return self::FAILURE;
            }
            $this->info('Private test sent. Telegram message ID: '.$messageId);
            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Delivery could not be confirmed. Check the chat before retrying.');
            return self::FAILURE;
        } finally {
            fclose($stream);
        }
    }
}
