<?php

namespace App\Services;

use App\Models\Instruction;
use App\Models\UserFormGuide;
use Illuminate\Support\Facades\Schema;

class AcademyHelp
{
    public function article(string $key): ?Instruction
    {
        if (!Schema::hasTable('instructions') || !Schema::hasTable('instruction_categories')) {
            return null;
        }
        return app(AcademySearch::class)->instructions()->where('slug', 'academy-'.$key)->first();
    }

    public function seen(string $key): bool
    {
        return !auth()->check() || !Schema::hasTable('user_form_guides')
            || UserFormGuide::query()->where('user_id', auth()->id())->where('form_key', $key)->whereNotNull('seen_at')->exists();
    }

    public function canRecord(): bool
    {
        return auth()->check() && !app(RolePreviewContext::class)->isActive() && Schema::hasTable('user_form_guides');
    }

    public function tour(): array
    {
        $steps = [];
        foreach (['focus' => 'academy-focus', 'requests' => 'academy-dock-requests', 'checks' => 'academy-dock-checks', 'knowledge' => 'academy-dock-base', 'menu' => 'academy-dock-menu'] as $key => $target) {
            $article = $this->article($key);
            if ($article && filled($article->short_description)) {
                $steps[] = ['target' => $target, 'title' => $article->title, 'text' => strip_tags($article->short_description)];
            }
        }
        return $steps;
    }
}
