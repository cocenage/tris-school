<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Console\Command;

final class TelegramAcademyAppLinkPreviewCommand extends Command
{
    protected $signature = 'telegram:academy-app-link-preview {user : Academy administrator ID} {--page=home : home or tasks} {--send : Actually send one private test message}';

    protected $description = 'Preview a native Academy App Link button for one approved administrator; never broadcast';

    // Must match the HTTPS host verified by the signed Android release.
    private const PAGES = [
        'home' => 'https://academy.trisservice.eu/home',
        'tasks' => 'https://academy.trisservice.eu/tasks',
    ];

    public function handle(TelegramBotService $bot): int
    {
        $id = (string) $this->argument('user');
        $url = self::PAGES[(string) $this->option('page')] ?? null;

        if (! ctype_digit($id) || (int) $id < 1 || $url === null) {
            $this->error('Specify one Academy administrator ID and a supported page (home or tasks).');

            return self::FAILURE;
        }

        $user = User::query()->whereKey($id)->where('role', 'admin')->where('status', 'approved')->where('is_active', true)->first();
        $chat = (string) $user?->telegram_id;
        if (! $user || ! preg_match('/^[1-9][0-9]*$/D', $chat)) {
            $this->error('Active approved administrator with a private Telegram ID not found.');

            return self::FAILURE;
        }

        $markup = ['inline_keyboard' => [[['text' => 'Открыть в Академии', 'url' => $url]]]];
        $this->line('URL: '.$url);
        if (! $this->option('send')) {
            $this->info('Dry run. No Telegram request was made.');

            return self::SUCCESS;
        }

        try {
            $messageId = $bot->sendMessage($chat, 'Тест открытия приложения TRIS Academy.', replyMarkup: $markup);
        } catch (\Throwable) {
            // Do not retry an uncertain delivery or print private transport details.
            $messageId = null;
        }

        if ($messageId === null) {
            $this->error('Telegram did not confirm delivery. Check the recipient chat before retrying.');

            return self::FAILURE;
        }

        $this->info('One private test message sent.');

        return self::SUCCESS;
    }
}
