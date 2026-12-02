<?php

namespace App\Services\Knowledge;

use App\Models\Instruction;
use App\Models\KnowledgeImportMessage;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class TelegramKnowledgeInbox
{
    private const MAX_ARCHIVE_BYTES = 250 * 1024 * 1024;

    private const MAX_HTML_BYTES = 20 * 1024 * 1024;

    public function import(User $actor, string $archivePath, string $sourceKey): array
    {
        $this->authorize($actor);
        $sourceKey = Str::lower(trim($sourceKey));
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,99}\z/', $sourceKey)) {
            $this->fail('source_key', 'Укажите постоянный ключ форума латиницей, например staff-forum.');
        }
        if (! preg_match('~\Aknowledge-inbox/uploads/[a-zA-Z0-9_-]+\.zip\z~i', $archivePath)) {
            $this->fail('archive', 'Некорректный путь загруженного архива.');
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($archivePath) || $disk->size($archivePath) > self::MAX_ARCHIVE_BYTES) {
            $this->fail('archive', 'Архив не найден или превышает 250 МБ.');
        }

        $zip = new ZipArchive;
        if ($zip->open($disk->path($archivePath), ZipArchive::RDONLY) !== true) {
            $this->fail('archive', 'Не удалось прочитать ZIP.');
        }

        try {
            $rows = $this->readArchive($zip);
        } finally {
            $zip->close();
        }

        // Preserve the original upload in private storage; never extract arbitrary ZIP entries.
        return DB::transaction(function () use ($rows, $archivePath, $sourceKey): array {
            $report = ['new' => 0, 'duplicate' => 0, 'conflict' => 0, 'with_media' => 0];
            foreach ($rows as $row) {
                $existing = KnowledgeImportMessage::query()->firstOrCreate(
                    ['source_key' => $sourceKey, 'message_id' => $row['message_id']],
                    $row + ['archive_path' => $archivePath, 'status' => 'pending'],
                );
                if ($existing->wasRecentlyCreated) {
                    $report['new']++;
                    $report['with_media'] += $row['media'] === [] ? 0 : 1;
                } elseif ($existing->text === $row['text'] && $existing->media === $row['media']) {
                    $report['duplicate']++;
                } else {
                    // Keep the reviewed original; changed Telegram messages need reconciliation.
                    $report['conflict']++;
                }
            }

            return $report;
        });
    }

    /** Parse one exported Telegram topic, including paginated messages.html files. */
    public function readArchive(ZipArchive $zip): array
    {
        $pages = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! is_string($name) || ! $this->safeEntry($name)
                || ! preg_match('~(?:^|/)messages(\d*)\.html$~i', $name, $matches)) {
                continue;
            }
            $pages[] = ['name' => $name, 'order' => (int) ($matches[1] ?: 1)];
        }
        if ($pages === [] || count($pages) > 100
            || count(array_unique(array_map(fn ($page) => dirname($page['name']), $pages))) !== 1) {
            $this->fail('archive', 'Нужен ZIP одного HTML-экспорта Telegram (messages.html и его страницы).');
        }
        usort($pages, fn ($a, $b) => $a['order'] <=> $b['order']);
        $rows = [];
        $totalBytes = 0;
        foreach ($pages as $page) {
            $stat = $zip->statName($page['name']);
            $totalBytes += (int) ($stat['size'] ?? 0);
            if (! $stat || $totalBytes > self::MAX_HTML_BYTES) {
                $this->fail('archive', 'Суммарный размер HTML превышает 20 МБ. Разделите экспорт.');
            }
            $html = $zip->getFromName($page['name']);
            if ($html === false) {
                $this->fail('archive', 'Не удалось прочитать страницу экспорта.');
            }
            foreach ($this->readPage($html, $page['name'], $zip) as $row) {
                if (isset($rows[$row['message_id']]) && $rows[$row['message_id']] !== $row) {
                    $this->fail('archive', 'В экспорте повторяются разные сообщения с одним ID.');
                }
                $rows[$row['message_id']] = $row;
            }
            if (count($rows) > 10000) {
                $this->fail('archive', 'Более 10 000 сообщений: разделите экспорт.');
            }
        }
        if ($rows === []) {
            $this->fail('archive', 'В экспорте не найдено обычных сообщений.');
        }
        ksort($rows, SORT_NUMERIC);

        return array_values($rows);
    }

    private function readPage(string $html, string $page, ZipArchive $zip): array
    {
        $document = new DOMDocument;
        // Parse inert HTML without network access; never execute export scripts.
        if (! @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            $this->fail('archive', 'Не удалось разобрать HTML Telegram.');
        }
        $xpath = new DOMXPath($document);
        $class = static fn (string $value): string => "contains(concat(' ', normalize-space(@class), ' '), ' ".$value." ')";
        $topic = trim($xpath->query('//*['.$class('page_header').']')->item(0)?->textContent ?? '');
        $rows = [];
        foreach ($xpath->query('//*['.$class('message').' and '.$class('default').']') as $message) {
            if (! $message instanceof DOMElement || ! preg_match('/\Amessage(\d{1,15})\z/', $message->getAttribute('id'), $match)) {
                continue;
            }
            $body = $xpath->query('.//*['.$class('text').']', $message)->item(0);
            $text = $body ? trim($this->plainText($body)) : '';
            $date = $xpath->query('.//*['.$class('date').' and @title]', $message)->item(0);
            $media = [];
            foreach ($xpath->query('.//*['.$class('media_wrap').']', $message) as $wrapper) {
                $found = false;
                foreach ($xpath->query('.//a[@href]', $wrapper) as $link) {
                    if (! $link instanceof DOMElement) {
                        continue;
                    }
                    $href = rawurldecode($link->getAttribute('href'));
                    if ($href === '' || ! $this->safeEntry($href) || str_contains($href, ':') || str_starts_with($href, '#')) {
                        continue;
                    }
                    $entry = (dirname($page) === '.' ? '' : dirname($page).'/').$href;
                    $available = $zip->locateName($entry) !== false;
                    $media[$entry] = ['entry' => $entry, 'available' => $available];
                    $found = true;
                }
                if (! $found) {
                    $media[] = ['entry' => null, 'available' => false, 'note' => Str::limit(trim($wrapper->textContent), 500, '')];
                }
            }
            // Even empty ordinary messages are kept for manual review.
            $rows[] = [
                'message_id' => (int) $match[1],
                'topic' => Str::limit($topic ?: 'Telegram', 255, ''),
                'source_date' => $date instanceof DOMElement ? Str::limit($date->getAttribute('title'), 255, '') : null,
                'text' => $text,
                'media' => array_values($media),
            ];
        }

        return $rows;
    }

    private function plainText(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return $node->nodeValue ?? '';
        }
        $name = strtolower($node->nodeName);
        if (in_array($name, ['script', 'style'], true)) {
            return '';
        }
        if ($name === 'br') {
            return "\n";
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->plainText($child);
        }
        if ($node instanceof DOMElement && $name === 'a') {
            $href = $node->getAttribute('href');
            if (preg_match('~\Ahttps?://~i', $href) && trim($text) !== $href) {
                $text .= ' ('.$href.')';
            }
        }

        return $text.(in_array($name, ['p', 'div', 'li', 'blockquote'], true) ? "\n" : '');
    }

    private function safeEntry(string $name): bool
    {
        return $name !== '' && ! str_starts_with($name, '/')
            && ! str_contains($name, '\\') && ! str_contains($name, "\0")
            && ! in_array('..', explode('/', $name), true)
            && ! str_contains($name, ':');
    }

    public function createDraft(User $actor, array $ids, string $title): Instruction
    {
        $this->authorize($actor);
        $title = trim($title);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($title === '' || mb_strlen($title) > 255 || $ids === [] || count($ids) > 100) {
            $this->fail('title', 'Укажите название и выберите от 1 до 100 сообщений.');
        }

        return DB::transaction(function () use ($actor, $ids, $title): Instruction {
            $messages = KnowledgeImportMessage::query()->whereKey($ids)->orderBy('message_id')->lockForUpdate()->get();
            if ($messages->count() !== count($ids)
                || $messages->contains(fn ($row) => $row->status !== 'pending')
                || $messages->pluck('source_key')->unique()->count() !== 1) {
                $this->fail('title', 'Выберите только неразобранные сообщения одного форума.');
            }
            if ($messages->contains(fn ($row) => $row->media !== [])) {
                $this->fail('title', 'Выбраны сообщения с вложениями. Они сохранены в архиве; перенос медиа в Reader ещё не подключён.');
            }
            $blocks = $messages->filter(fn ($row) => trim($row->text) !== '')
                ->map(fn ($row) => ['type' => 'text', 'data' => ['content' => '<p>'.nl2br(e($row->text), false).'</p>']])
                ->values()->all();
            if ($blocks === []) {
                $this->fail('title', 'В выбранных сообщениях нет текста.');
            }
            $instruction = Instruction::query()->create([
                'title' => $title,
                'slug' => Str::limit(Str::slug($title) ?: 'telegram', 210, '').'-'.Str::lower(Str::random(12)),
                'author_id' => $actor->id,
                'status' => 'draft',
                'is_public' => false,
                'importance' => 'normal',
                'blocks' => $blocks,
                'source_metadata' => [
                    'provider' => 'telegram',
                    'source_key' => $messages->first()->source_key,
                    'message_ids' => $messages->pluck('message_id')->map(fn ($id) => (string) $id)->all(),
                    'inbox_ids' => $messages->modelKeys(),
                    'topics' => $messages->pluck('topic')->unique()->values()->all(),
                    'export_format' => 'html',
                    'imported_at' => now()->toIso8601String(),
                ],
            ]);
            KnowledgeImportMessage::query()->whereKey($ids)->update([
                'status' => 'converted',
                'instruction_id' => $instruction->id,
            ]);

            return $instruction;
        });
    }

    public function setIgnored(User $actor, array $ids, bool $ignored): int
    {
        $this->authorize($actor);

        return KnowledgeImportMessage::query()->whereKey($ids)
            ->where('status', $ignored ? 'pending' : 'ignored')
            ->update(['status' => $ignored ? 'ignored' : 'pending']);
    }

    private function authorize(User $actor): void
    {
        if ($actor->role !== 'admin' || ! $actor->isApproved()) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
