<?php

namespace App\Console\Commands;

use App\Models\Instruction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

final class AuditInstructionContentProtection extends Command
{
    protected $signature = 'content-protection:audit';

    protected $description = 'Read-only inventory of instruction image references before private-storage migration';

    public function handle(): int
    {
        $totals = [
            'instructions' => 0,
            'emergency_safe' => 0,
            'image_references' => 0,
            'existing_public' => 0,
            'missing_public' => 0,
            'unsupported_paths' => 0,
            'rich_text_media_blocks' => 0,
            'external_video_blocks' => 0,
        ];
        $seen = [];
        $public = Storage::disk('public');

        $inspect = function ($value) use (&$totals, &$seen, $public): void {
            if (is_array($value)) {
                $value = collect($value)->first();
            }
            if (! is_string($value) || trim($value) === '') {
                return;
            }
            $totals['image_references']++;
            if (! preg_match('~\Ainstructions/(?:covers|content)/[a-zA-Z0-9._/-]+\z~D', $value)
                || in_array('..', explode('/', $value), true)) {
                $totals['unsupported_paths']++;
                return;
            }
            if (! isset($seen[$value])) {
                $seen[$value] = $public->exists($value);
            }
            $totals[$seen[$value] ? 'existing_public' : 'missing_public']++;
        };

        Instruction::withTrashed()->chunkById(100, function ($instructions) use (&$totals, $inspect): void {
            foreach ($instructions as $instruction) {
                $totals['instructions']++;
                if ($instruction->is_emergency_safe) {
                    $totals['emergency_safe']++;
                }
                $inspect($instruction->cover_image);
                foreach ($instruction->blocks ?? [] as $block) {
                    $type = $block['type'] ?? '';
                    $data = $block['data'] ?? [];
                    if ($type === 'image') {
                        $inspect($data['image'] ?? null);
                    }
                    if ($type === 'text' && is_string($data['content'] ?? null)
                        && preg_match('~<(?:img|video|source|iframe|object|embed)\b~i', $data['content'])) {
                        $totals['rich_text_media_blocks']++;
                    }
                    if ($type === 'video') {
                        $totals['external_video_blocks']++;
                    }
                }
            }
        });

        $totals['unique_supported_paths'] = count($seen);
        $this->table(['Inventory', 'Count'], collect($totals)->map(fn ($value, $key) => [$key, $value])->values()->all());
        $this->warn('Read-only audit. Counts refer to stored references, not verified public HTTP access. Emergency, learning and shared file consumers require separate review.');

        return self::SUCCESS;
    }
}
