<?php

namespace App\Services;

use App\Models\ControlResponse;
use App\Models\Instruction;
use App\Models\User;
use App\Services\Apartments\ApartmentAccessService;
use App\Services\Forms\RequestLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

final class AcademySearch
{
    public static function normalize(mixed $value): string
    {
        return str_replace('ё', 'е', Str::lower(trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    public function instructions(): Builder
    {
        return Instruction::query()->with('category')
            ->where('status', 'published')->where('is_public', true)
            ->where(fn (Builder $query) => $query->whereNull('instruction_category_id')
                ->orWhereHas('category', fn (Builder $category) => $category->where('is_active', true)
                    ->where(fn (Builder $category) => $category->whereNull('parent_id')
                        ->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_active', true)))))
            ->orderByDesc('is_featured')->orderBy('sort_order')->orderByDesc('published_at');
    }

    public function rankInstructions(Collection $articles, string $query): Collection
    {
        $needle = self::normalize(Str::limit($query, 200, ''));
        if ($needle === '') {
            return $articles->values();
        }

        return $articles->map(function ($article) use ($needle) {
            $score = 0;
            foreach ([[$article->title, 10], [$article->telegram_keywords, 8], [$article->short_description, 4], [$article->category?->title, 2]] as [$value, $weight]) {
                if (str_contains(self::normalize($value), $needle)) {
                    $score += $weight;
                }
            }
            foreach ($article->blocks ?? [] as $block) {
                $texts = collect($block['data'] ?? [])->flatten()->filter(fn ($value) => is_string($value));
                if ($texts->contains(fn ($value) => str_contains(self::normalize($value), $needle))) {
                    $score += 3;
                    break;
                }
            }
            return ['article' => $article, 'score' => $score];
        })->filter(fn ($row) => $row['score'] > 0)->sortByDesc('score')->pluck('article')->values();
    }

    private function preview(): bool
    {
        return app(RolePreviewContext::class)->isActive();
    }

    public function directories(User $user): array
    {
        $rows = [
            $this->item('Квартиры', 'Доступные объекты', 'page-apartments', [], 'home-modern'),
            $this->item('Профиль', 'Личные данные', 'page-profile', [], 'user-circle'),
            $this->item('Календарь и задачи', 'Рабочее пространство', 'page-tasks', [], 'calendar-days'),
            $this->item('База знаний', 'Справочник', 'knowledge.entities', [], 'book-open'),
        ];
        if (!$this->preview() && $user->canViewAllStaffActivity()) {
            array_unshift($rows, $this->item('Пользователи', 'История сотрудников', 'page-profile.staff-history', [], 'users'));
        }
        if (!$this->preview() && $user->can('view-academy-analytics')) {
            $rows[] = $this->item('Аналитика', 'Рабочая статистика', 'page-analytics', [], 'chart-bar');
        }
        return $rows;
    }

    private function item(string $title, string $subtitle, string $route, array $params, string $icon, array $extra = []): array
    {
        return ['title' => $title, 'subtitle' => $subtitle, 'url' => route($route, $params), 'icon' => $icon] + $extra;
    }

    public function search(User $user, string $query, int $limit = 3): array
    {
        abort_unless($user->isApproved(), 403);
        $needle = self::normalize(Str::limit($query, 200, ''));
        if (mb_strlen($needle) < 2) {
            return [];
        }
        $limit = max(3, min($limit, 50));
        $matches = static fn (...$values) => collect($values)->contains(fn ($value) => str_contains(self::normalize($value), $needle));
        $preview = $this->preview();
        $groups = [];
        $add = function (string $key, string $label, iterable $items) use (&$groups, $limit): void {
            $rows = collect($items)->values();
            if ($rows->isNotEmpty()) {
                $groups[$key] = ['label' => $label, 'total' => $rows->count(), 'items' => $rows->take($limit)->all()];
            }
        };
        $pages = array_merge([
            $this->item('Фокус', 'Главная', 'page-home', [], 'home'),
            $this->item('Инструкции', 'База знаний', 'page-home.instructions', [], 'book-open'),
            $this->item('Заявки', 'Мои обращения', 'page-applications', [], 'clipboard-document-list'),
            $this->item('Контроли', 'Проверки качества', 'page-checks', [], 'clipboard-document-check'),
            $this->item('Личный календарь', 'График и события', 'page-profile.calendar', [], 'calendar-days'),
        ], $this->directories($user));
        $add('pages', 'Разделы', collect($pages)->filter(fn ($row) => $matches($row['title'], $row['subtitle'])));
        if (!$preview) {
            $actions = [
                $this->item('Запросить отпуск', 'Создать заявку', 'page-applications.vacation', [], 'calendar-days'),
                $this->item('Запросить выходной', 'Создать заявку', 'page-applications.weekend', [], 'calendar-days'),
                $this->item('Запросить инвентарь', 'Создать заявку', 'page-applications.inventory', [], 'cube'),
                $this->item('Вопрос по зарплате', 'Создать заявку', 'page-applications.salary', [], 'banknotes'),
                $this->item('Вопрос по графику', 'Создать заявку', 'page-applications.schedule', [], 'calendar-days'),
                $this->item('Обратная связь', 'Создать заявку', 'page-applications.feedback', [], 'chat-bubble-left'),
            ];
            $add('actions', 'Действия', collect($actions)->filter(fn ($row) => $matches($row['title'], $row['subtitle'])));
            // Match the listing's actual apartment permissions. Do not query real
            // apartment/staff/request/control records during role preview.
            $apartments = app(ApartmentAccessService::class)->visibleQuery($user)
                ->when(!$user->isAdmin(), fn ($q) => $q->where('information_status', 'published'))
                ->orderBy('name')->get(['id', 'name', 'code', 'address', 'image'])
                ->filter(fn ($a) => $matches($a->name, $a->code, $a->address));
            $add('apartments', 'Квартиры', $apartments->map(fn ($a) => $this->item($a->name, $a->address ?? '', 'page-apartments.show', [$a], 'home-modern', [
                'image' => filled($a->image) ? Storage::disk('public')->url($a->image) : null,
            ])));
            if ($user->canViewAllStaffActivity()) {
                $employees = User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])->orderBy('name')->get(['id', 'name', 'role'])
                    ->filter(fn ($u) => $matches($u->name));
                $add('users', 'Пользователи', $employees->map(fn ($u) => $this->item($u->name, $u->role === 'supervisor' ? 'Супервайзер' : 'Клинер', 'page-profile.employee-history', [$u], 'user-circle')));
            }
        }

        $articles = $this->rankInstructions($this->instructions()->get(), $needle);
        $add('instructions', 'Инструкции', $articles->map(fn ($a) => $this->item($a->title, $a->category?->title ?? 'Инструкция', 'page-home.instructions.single', [$a->slug], 'document-text', [
            'description' => Str::limit(strip_tags((string) $a->short_description), 150),
        ])));

        if (!$preview) {
            $requests = collect();
            foreach (RequestLifecycle::TYPES as $kind => [$model, $label]) {
                $records = $model::query()->where('user_id', $user->id)->latest()->get();
                foreach ($records as $record) {
                    if (!$matches($label, '#'.$record->id, $record->comment, $record->admin_comment)) {
                        continue;
                    }
                    $requests->push($this->item($label, '№ '.$record->id.' · '.$record->created_at?->format('d.m.Y'), 'page-applications', ['request' => $kind.':'.$record->id], 'clipboard-document-list', [
                        'description' => Str::limit(strip_tags((string) $record->comment), 120),
                        'date' => $record->created_at?->getTimestamp() ?? 0,
                    ]));
                }
            }
            $add('requests', 'Мои заявки', $requests->sortByDesc('date'));
            $controls = ControlResponse::query()->where('status', ControlResponse::STATUS_SENT)
                ->when(!$user->canViewAllStaffActivity(), fn ($q) => $q->where(fn ($q) => $q->where('cleaner_id', $user->id)->orWhere('supervisor_id', $user->id)))
                ->with(['apartment:id,name', 'cleaner:id,name'])
                ->latest()->get(['id', 'apartment_id', 'cleaner_id', 'result_zone', 'inspection_date', 'comment'])
                ->filter(fn ($c) => $matches('Контроль', '#'.$c->id, $c->apartment?->name, $c->cleaner?->name, $c->comment));
            $add('controls', 'Контроли', $controls->map(fn ($c) => $this->item($c->apartment?->name ?? 'Контроль № '.$c->id, '№ '.$c->id.' · '.$c->inspection_date?->format('d.m.Y'), 'page-profile.checks.result', [$c], 'clipboard-document-check', ['description' => $c->result_zone_label])));
        }

        return $groups;
    }
}
