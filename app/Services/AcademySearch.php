<?php

namespace App\Services;

use App\Models\ApartmentInformationAttachment;
use App\Models\ApartmentInformationSection;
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
    private array $panelCache = [];

    public static function normalize(mixed $value): string
    {
        return str_replace('ё', 'е', Str::lower(trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    /** Match a phrase or all its words across the searchable fields. */
    public static function matches(string $needle, mixed ...$values): bool
    {
        $needle = self::normalize($needle);
        if ($needle === '') return false;
        $haystack = implode(' ', array_map(fn ($value) => self::normalize($value), $values));
        if (str_contains($haystack, $needle)) return true;
        $words = preg_split('/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return count($words) > 1 && collect($words)->every(fn ($word) => str_contains($haystack, $word));
    }

    private static function relevance(array $row, string $needle): int
    {
        $title = self::normalize($row['title']);
        if ($title === $needle) return 100;
        if (str_starts_with($title, $needle)) return 80;
        if (str_contains($title, $needle)) return 65;
        if (self::matches($needle, $title)) return 55;
        $keywords = self::normalize($row['keywords'] ?? '');
        if (in_array($needle, preg_split('/[^\p{L}\p{N}]+/u', $keywords, -1, PREG_SPLIT_NO_EMPTY) ?: [], true)) return 75;
        if (self::matches($needle, $keywords)) return 40;
        if (self::matches($needle, $row['subtitle'] ?? '')) return 30;
        if (self::matches($needle, $row['description'] ?? '')) return 20;
        return 10;
    }

    /**
     * Relevance is the primary sort key; personal context only breaks ties.
     * The caller supplies already authorized candidates, never destinations to fetch.
     */
    public static function rankScore(array $row, string $query, string $group, string $role, array $recentUrls = []): int
    {
        $base = self::relevance($row, self::normalize($query));
        $preferredGroups = match ($role) {
            'cleaner' => ['requests', 'quality', 'apartments', 'instructions', 'controls', 'inventory'],
            'supervisor' => ['controls', 'users', 'actions', 'apartments', 'tasks'],
            'admin' => ['actions', 'admin', 'tasks', 'controls', 'users'],
            default => [],
        };

        $priority = in_array($group, $preferredGroups, true) ? 10 : 0;
        if ($role !== '' && in_array($role, $row['search_roles'] ?? [], true)) {
            $priority += 20;
        }

        if ($role !== '' && !empty($row['url'])) {
            $url = $row['url'].(isset($row['anchor']) ? '#'.$row['anchor'] : '');
            $position = array_search($url, array_slice($recentUrls, 0, 5), true);
            if ($position !== false) {
                $priority += 8 - $position;
            }
        }

        return $base * 100 + $priority;
    }

    /** Complete the query from the already permission-scoped result titles. */
    public static function suggestions(array $groups, string $query, int $limit = 3): array
    {
        $needle = self::normalize($query);
        if (mb_strlen($needle) < 2 || mb_strlen($needle) > 40 || $limit < 1) {
            return [];
        }

        $candidates = [];
        $add = static function (string $value, int $score) use (&$candidates, $needle): void {
            $value = trim($value);
            $key = self::normalize($value);
            if ($key === $needle || mb_strlen($key) > 80 || mb_strlen($key) <= mb_strlen($needle)) {
                return;
            }
            if (!isset($candidates[$key]) || $score > $candidates[$key]['score']) {
                $candidates[$key] = ['value' => $value, 'score' => $score];
            }
        };

        foreach ($groups as $key => $group) {
            if (!in_array($key, ['pages', 'actions', 'apartments', 'users', 'quality', 'instructions', 'knowledge', 'inventory'], true)) {
                continue;
            }
            foreach ($group['items'] as $item) {
                $title = trim((string) $item['title']);
                $normalized = self::normalize($title);
                if (str_starts_with($normalized, $needle)) {
                    $add($title, 100);
                    continue;
                }
                if (!preg_match('/^\p{L}+$/u', $needle)) {
                    continue;
                }
                foreach (preg_split('/[^\p{L}\p{N}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    if (str_starts_with(self::normalize($word), $needle)) {
                        $add($word, 90);
                        $add($title, 70);
                    }
                }
            }
        }

        uasort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_values(array_map(fn ($row) => $row['value'], array_slice($candidates, 0, min(5, $limit))));
    }

    /** A single strong match, never a guess between several distinct results. */
    public static function bestMatch(array $groups, string $query): ?array
    {
        $needle = self::normalize($query);
        if (mb_strlen($needle) < 2) return null;
        $matches = [];
        foreach ($groups as $key => $group) {
            if (!in_array($key, ['pages','actions','admin','users','quality','apartments','instructions','knowledge','tasks','inventory'], true)) continue;
            foreach ($group['items'] as $item) {
                $exact = self::normalize($item['title']) === $needle;
                $alias = $key === 'actions' && !str_contains($needle, ' ')
                    && in_array($needle, preg_split('/\s+/u', self::normalize($item['keywords'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [], true);
                if ($exact || $alias) {
                    $matches[$item['url'].'#'.($item['anchor'] ?? '')] ??= ['group' => $key, 'item' => $item];
                }
            }
        }
        return count($matches) === 1 ? reset($matches) : null;
    }

    /** Only re-display recent destinations that still exist in authorized search results. */
    public function recent(User $user, array $entries): array
    {
        if (!$user->isApproved() || app(RolePreviewContext::class)->displayRole() !== null) return [];
        $cache = [];
        $rows = [];
        foreach (array_slice($entries, 0, 5) as $entry) {
            if (!is_array($entry) || !is_string($entry['query'] ?? null) || !is_string($entry['url'] ?? null)) continue;
            $query = trim(Str::limit($entry['query'], 200, ''));
            if (mb_strlen($query) < 2 || strlen($entry['url']) > 2048) continue;
            $cache[$query] ??= $this->search($user, $query, 50);
            foreach ($cache[$query] as $key => $group) {
                foreach ($group['items'] as $item) {
                    $url = $item['url'].(isset($item['anchor']) ? '#'.$item['anchor'] : '');
                    if ($url !== $entry['url']) continue;
                    $rows[] = [
                        'title' => $item['title'],
                        'subtitle' => $item['subtitle'],
                        'url' => $url,
                        'image' => in_array($key, ['users', 'quality', 'apartments'], true) ? ($item['image'] ?? null) : null,
                        'kind' => $key,
                        'full_navigation' => (bool) ($item['full_navigation'] ?? isset($item['anchor'])),
                        'opened_at' => is_numeric($entry['opened_at'] ?? null) ? (int) $entry['opened_at'] : 0,
                        'query' => $query,
                    ];
                    continue 3;
                }
            }
        }
        return $rows;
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

    public function rankInstructions(Collection $articles, string $query, bool $fuzzy = false): Collection
    {
        $needle = self::normalize(Str::limit($query, 200, ''));
        if ($needle === '') {
            return $articles->values();
        }

        return $articles->map(function ($article) use ($needle, $fuzzy) {
            $matches = $fuzzy ? SearchLanguage::fuzzy(...) : self::matches(...);
            $score = 0;
            foreach ([[$article->title, 10], [$article->telegram_keywords, 8], [$article->short_description, 4], [$article->category?->title, 2]] as [$value, $weight]) {
                if ($matches($needle, $value)) {
                    $score += $weight;
                }
            }
            if ($article->relationLoaded('tags') && $article->tags->contains(fn ($tag) => $matches($needle, $tag->name))) {
                $score += 5;
            }
            foreach ($article->blocks ?? [] as $block) {
                $texts = collect($block['data'] ?? [])->flatten()->filter(fn ($value) => is_string($value));
                if ($texts->contains(fn ($value) => $matches($needle, $value))) {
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
            array_unshift($rows, $this->item('Пользователи', 'Сотрудники', 'page-users', [], 'users'));
        }
        if ($user->role === 'cleaner' && QualityDepartment::canView($user)) {
            array_unshift($rows, $this->item('Отдел качества', 'Команда поддержки', 'page-quality-department', [], 'users'));
        }
        if (!$this->preview() && $user->can('view-academy-analytics')) {
            $rows[] = $this->item('Аналитика', 'Рабочая статистика', 'page-analytics', [], 'chart-bar');
        }
        return $rows;
    }

    private function visibleApartments(User $user): Builder
    {
        return app(ApartmentAccessService::class)->visibleQuery($user)
            ->when(!$user->isAdmin(), fn ($q) => $q->where('information_status', 'published'));
    }

    private function visibleEmployees(User $user): Builder
    {
        return app(StaffDirectory::class)->query($user);
    }

    /**
     * Preview counts and images are never derived from real records when
     * an administrator is impersonating the UI of another role.
     */
    public function directoryCards(User $user): array
    {
        abort_unless($user->isApproved(), 403);

        $cards = collect($this->directories($user))
            ->whereIn('title', ['Пользователи', 'Квартиры', 'Отдел качества'])->values();

        if ($this->preview()) {
            return $cards->map(fn ($item) => $item + ['count' => null, 'photos' => []])->all();
        }

        return $cards->map(function ($item) use ($user) {
            if ($item['title'] === 'Отдел качества') {
                $members = app(QualityDepartment::class)->members($user);
                return $item + ['count' => $members->count(), 'photos' => $members->pluck('avatar')->filter()->take(3)->values()->all()];
            }
            if ($item['title'] === 'Пользователи') {
                $query = $this->visibleEmployees($user);
                $photos = (clone $query)
                    ->where(fn ($q) => $q->whereNotNull('telegram_avatar_path')->orWhereNotNull('telegram_photo_url')
                        ->when(\Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_avatar_path'), fn ($q) => $q->orWhereNotNull('profile_avatar_path')))
                    ->orderBy('id')->limit(3)->get(array_merge(['id', 'telegram_avatar_path', 'telegram_photo_url'], \Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_avatar_path') ? ['profile_avatar_path'] : []))
                    ->map(fn ($employee) => $employee->avatar_url)->filter()->values()->all();
            } else {
                $query = $this->visibleApartments($user);
                $photos = (clone $query)->whereNotNull('image')->where('image', '<>', '')
                    ->orderBy('id')->limit(3)->pluck('image')
                    ->map(fn ($path) => Storage::disk('public')->url($path))->all();
            }

            return $item + ['count' => $query->count(), 'photos' => $photos];
        })->all();
    }

    private function item(string $title, string $subtitle, string $route, array $params, string $icon, array $extra = []): array
    {
        return ['title' => $title, 'subtitle' => $subtitle, 'url' => route($route, $params), 'icon' => $icon] + $extra;
    }

    public function search(User $user, string $query, int $limit = 3, array $recentUrls = []): array
    {
        // Only share source records between fallback passes of this invocation.
        // Never reuse a permission-scoped snapshot in a later search.
        $sources = [];
        $groups = $this->searchExact($user, $query, $limit, $sources, false, $recentUrls);
        if ($groups !== []) return $groups;

        foreach (SearchLanguage::alternatives($query) as $alternative) {
            $groups = $this->searchExact($user, $alternative, $limit, $sources, false, $recentUrls);
            if ($groups !== []) {
                foreach ($groups as &$group) {
                    $group['matched_query'] = $alternative;
                    foreach ($group['items'] as &$item) $item['matched_query'] = $alternative;
                    unset($item);
                }
                unset($group);
                return $groups;
            }
        }

        $alreadyTried = [self::normalize($query), ...SearchLanguage::alternatives($query)];
        foreach (SearchConcepts::alternatives($query) as $alternative) {
            if (in_array($alternative, $alreadyTried, true)) {
                continue;
            }

            $groups = $this->searchExact($user, $alternative, $limit, $sources, false, $recentUrls);
            if ($groups !== []) {
                foreach ($groups as &$group) {
                    $group['concept_match'] = true;
                    $group['matched_query'] = $alternative;
                    foreach ($group['items'] as &$item) {
                        $item['matched_query'] = $alternative;
                    }
                    unset($item);
                }
                unset($group);

                return $groups;
            }
        }

        if (preg_match('/^\p{L}{5,40}$/u', self::normalize($query))) {
            $groups = $this->searchExact($user, $query, $limit, $sources, true, $recentUrls);
            foreach ($groups as &$group) $group['approximate'] = true;
            unset($group);
        }
        return $groups;
    }

    private function searchExact(User $user, string $query, int $limit, array &$sources, bool $fuzzy = false, array $recentUrls = []): array
    {
        abort_unless($user->isApproved(), 403);
        $needle = self::normalize(Str::limit($query, 200, ''));
        if (mb_strlen($needle) < 2) {
            return [];
        }
        $limit = max(3, min($limit, 50));
        $matches = static fn (...$values) => $fuzzy ? SearchLanguage::fuzzy($needle, ...$values) : self::matches($needle, ...$values);
        $source = static function (string $key, callable $load) use (&$sources) {
            return $sources[$key] ??= $load();
        };
        $preview = $this->preview();
        // Role preview must not use the administrator's personal history or role.
        $role = $preview ? '' : (string) $user->role;
        $recentUrls = $preview ? [] : array_values(array_filter(array_slice($recentUrls, 0, 5), fn ($url) => is_string($url) && strlen($url) <= 2048));
        $groups = [];
        $add = function (string $key, string $label, iterable $items) use (&$groups, $limit, $needle, $role, $recentUrls): void {
            $rows = collect($items)->unique(fn ($row) => $row['url'].'#'.($row['anchor'] ?? $row['record_key'] ?? ''))
                ->sortByDesc(fn ($row) => self::rankScore($row, $needle, $key, $role, $recentUrls))->values();
            if ($rows->isNotEmpty()) {
                $groups[$key] = ['label' => $label, 'total' => $rows->count(), 'items' => $rows->take($limit)->all()];
            }
        };
        $registry = app(SearchRegistry::class);
        $pages = $source('pages', fn () => $registry->pages($user));
        $categories = $source('categories', fn () => \App\Models\InstructionCategory::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereHas('parent', fn ($p) => $p->where('is_active', true)))
            ->with('parent')->get());
        foreach ($categories as $category) {
            $pages[] = $this->item($category->title, 'База знаний', 'page-home.instructions.category',
                $category->parent ? ['categorySlug' => $category->parent->slug, 'tab' => $category->slug] : ['categorySlug' => $category->slug], 'book-open');
        }
        $add('pages', 'Разделы', collect($pages)->filter(fn ($row) => $matches($row['title'], $row['subtitle'], $row['keywords'] ?? '')));
        if (!$preview) {
            $add('actions', 'Действия', collect($source('actions', fn () => $registry->actions($user)))->filter(fn ($row) => $matches($row['title'], $row['subtitle'], $row['keywords'] ?? '')));
            $add('admin', 'Администрирование', collect($this->panelCache[(string) $user->getKey()] ??= $registry->panels($user))->filter(fn ($row) => $matches($row['title'], $row['subtitle'], $row['keywords'] ?? '')));
            // Match the listing's actual apartment permissions. Do not query real
            // apartment/staff/request/control records during role preview.
            $visibleApartments = $this->visibleApartments($user);
            $apartments = $source('apartments', fn () => (clone $visibleApartments)->orderBy('name')->get(['id', 'name', 'code', 'address', 'district', 'image']))
                ->filter(fn ($a) => $matches($a->name, $a->code, $a->address, $a->district, $a->district_label));
            $add('apartments', 'Квартиры', $apartments->map(fn ($a) => $this->item($a->name, $a->address ?? '', 'page-apartments.show', [$a], 'home-modern', [
                'image' => filled($a->image) ? Storage::disk('public')->url($a->image) : null,
                'description' => $a->district_label ?? $a->district,
                'related' => array_values(array_filter([
                    in_array($user->role, ['cleaner','supervisor','admin'], true) ? ['label'=>'Контроли', 'url'=>route('page-checks', ['apartmentId'=>(string) $a->id]), 'icon'=>'clipboard-document-check'] : null,
                    ['label'=>'Файлы', 'url'=>route('page-apartments.show', ['apartment'=>$a, 'view'=>'files']), 'icon'=>'paper-clip'],
                ])),
            ])));
            $sections = $source('sections', fn () => ApartmentInformationSection::query()
                ->whereIn('apartment_id', (clone $visibleApartments)->select('id'))
                ->when(!$user->isAdmin(), fn ($q) => $q->where('is_visible', true))
                ->with('apartment:id,name')->orderBy('sort_order')->get(['id', 'apartment_id', 'title', 'content']))
                ->filter(fn ($s) => $matches($s->title, $s->content));
            $add('wiki', 'Информация о квартирах', $sections->map(fn ($s) => $this->item($s->title, $s->apartment?->name ?? 'Квартира', 'page-apartments.show', ['apartment'=>$s->apartment_id, 'section'=>$s->id], 'document-text', [ 'description' => Str::limit(strip_tags((string) $s->content), 140)])));
            $attachments = $source('attachments', fn () => ApartmentInformationAttachment::query()
                ->whereIn('apartment_id', (clone $visibleApartments)->select('id'))
                ->when(!$user->isAdmin(), fn ($q) => $q->where(fn ($q) => $q->whereNull('information_section_id')
                    ->orWhereHas('section', fn ($q) => $q->where('is_visible', true))))
                ->with('apartment:id,name')->orderBy('sort_order')->get(['id', 'apartment_id', 'information_section_id', 'original_name', 'caption', 'mime_type']))
                ->filter(fn ($a) => $matches($a->original_name, $a->caption));
            $add('attachments', 'Вложения', $attachments->map(fn ($a) => $this->item($a->original_name ?: 'Вложение', $a->apartment?->name ?? 'Квартира', 'page-apartments.show', $a->information_section_id ? ['apartment'=>$a->apartment_id, 'section'=>$a->information_section_id] : ['apartment'=>$a->apartment_id, 'view'=>'files'], 'paper-clip', [
                'anchor' => 'attachment-'.$a->id,
                'file_type' => Str::upper(pathinfo((string) $a->original_name, PATHINFO_EXTENSION)) ?: match(true) { str_starts_with((string) $a->mime_type, 'image/') => 'Фото', str_starts_with((string) $a->mime_type, 'video/') => 'Видео', default => 'Файл' },
                'description' => Str::limit((string) $a->caption, 120),
            ])));
            if ($user->role === 'cleaner' && QualityDepartment::canView($user)) {
                $members = $source('quality', fn () => app(QualityDepartment::class)->members($user))->filter(fn ($member) =>
                    $matches($member['name'], 'Супервайзер', $member['specialization'], implode(' ', $member['duties']), $member['bio']));
                $add('quality', 'Отдел качества', $members->map(fn ($member) => $this->item(
                    $member['name'], implode(' · ', array_filter(['Супервайзер', $member['specialization']])), 'page-quality-department',
                    ['member' => $member['id']], 'user-circle', [
                        'image' => $member['avatar'],
                        'description' => implode(' · ', $member['duties']),
                        'keywords' => implode(' ', $member['duties']).' '.$member['specialization'],
                    ]
                )));
            }
            if ($user->canViewAllStaffActivity()) {
                $employees = $source('employees', fn () => $this->visibleEmployees($user)->orderBy('name')->get(array_merge(['id', 'name', 'role', 'registration_data', 'telegram_avatar_path', 'telegram_photo_url'], \Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_avatar_path') ? ['profile_avatar_path'] : [])))
                    ->filter(fn ($u) => $matches($u->name, StaffDirectory::roleLabel($u->role), StaffDirectory::district($u), StaffDirectory::city($u)));
                $add('users', 'Пользователи', $employees->map(fn ($u) => $this->item($u->name, implode(' · ', array_filter([StaffDirectory::roleLabel($u->role), StaffDirectory::district($u), StaffDirectory::city($u)])), $u->id === $user->id ? 'page-profile' : 'page-users.show', $u->id === $user->id ? [] : [$u], 'user-circle', ['image' => $u->avatar_url, 'related' => array_values(array_filter([
                    ['label'=>'Контроли', 'url'=>route('page-checks', ['employeeId'=>(string) $u->id]), 'icon'=>'clipboard-document-check'],
                    $user->can('view-employee-calendars') && in_array($u->role, ['cleaner','supervisor'], true) ? ['label'=>'Календарь', 'url'=>route('employees.calendar', ['employee'=>$u]), 'icon'=>'calendar-days'] : null,
                ]))])));
            }
        }

        $articles = $this->rankInstructions($source('instructions', fn () => $this->instructions()->get()), $needle, $fuzzy);
        $add('instructions', 'Инструкции', $articles->map(function ($a) use ($needle, $fuzzy) {
            $fragment = InstructionSearchFragment::find($a, $needle, $fuzzy);
            $params = ['instruction'=>$a->slug];
            if ($fragment) $params['find'] = $fragment['find'];
            return $this->item($a->title, $a->category?->title ?? 'Инструкция', 'page-home.instructions.single', $params, 'document-text', ($fragment ?? []) + [
                'description' => Str::limit(strip_tags((string) $a->short_description), 150),
                'instruction' => $a,
            ]);
        }));

        if (!$preview) {
            if (\Illuminate\Support\Facades\Schema::hasTable('inventory_items')) {
                $products = $source('inventory', fn () => \App\Models\InventoryItem::query()->where('active', true)->get(['id','main']))
                    ->filter(function ($product) use ($matches) {
                        $main = is_array($product->main) ? $product->main : [];
                        $variants = collect($main['variants'] ?? [])->flatten()->filter(fn ($value) => is_string($value))->implode(' ');
                        return $matches($product->name, $main['category'] ?? '', $main['description'] ?? '', $variants);
                    });
                $add('inventory', 'Инвентарь', $products->map(function ($product) {
                    $main = is_array($product->main) ? $product->main : [];
                    $photo = $main['photo'] ?? null;
                    return $this->item($product->name, (string) ($main['category'] ?? 'Инвентарь'), 'page-applications.inventory', ['product'=>$product->id], 'cube', [
                        'image'=>is_string($photo) && $photo !== '' ? Storage::disk('public')->url($photo) : null,
                        'description'=>Str::limit(strip_tags((string) ($main['description'] ?? '')), 140),
                    ]);
                }));
            }
            $requests = collect();
            foreach (RequestLifecycle::TYPES as $kind => [$model, $label]) {
                $records = $source('requests:'.$kind, fn () => $model::query()->with(RequestLifecycle::relations($kind))->where('user_id', $user->id)->latest()->get());
                foreach ($records as $record) {
                    if (!$matches($label, '#'.$record->id, $record->comment, $record->reason, $record->admin_comment)) {
                        continue;
                    }
                    $status = app(RequestLifecycle::class)->describe($record, $kind);
                    $requests->push($this->item($label, '№ '.$record->id.' · '.$record->created_at?->format('d.m.Y'), 'page-applications', ['request' => $kind.':'.$record->id], 'clipboard-document-list', [
                        'description' => Str::limit(strip_tags((string) ($record->comment ?? $record->reason)), 120),
                        'request_kind' => $kind,
                        'status' => $status['label'], 'tone' => $status['tone'],
                        'date' => $record->created_at?->getTimestamp() ?? 0,
                    ]));
                }
            }
            if (\App\Services\Apartments\ApartmentAccessRequests::available()) {
                foreach ($source('apartment-access-requests', fn () => \App\Models\ApartmentAccessRequest::query()->where('user_id', $user->id)->latest()->get()) as $record) {
                    if (!$matches('Доступ к квартире', '#'.$record->id, $record->apartment_name, $record->comment, $record->admin_comment)) continue;
                    $status = app(RequestLifecycle::class)->describe($record, 'apartment_access');
                    $requests->push($this->item('Доступ к квартире', '№ '.$record->id.' · '.$record->created_at?->format('d.m.Y'), 'page-applications', ['request' => 'apartment_access:'.$record->id], 'key', [
                        'description' => $record->apartment_name, 'request_kind' => 'apartment_access',
                        'status' => $status['label'], 'tone' => $status['tone'], 'date' => $record->created_at?->getTimestamp() ?? 0,
                    ]));
                }
            }
            $add('requests', 'Мои заявки', $requests->sortByDesc('date'));
            $controls = $source('controls', fn () => ControlResponse::query()->where('status', ControlResponse::STATUS_SENT)
                ->when(!$user->canViewAllStaffActivity(), fn ($q) => $q->where(fn ($q) => $q->where('cleaner_id', $user->id)->orWhere('supervisor_id', $user->id)))
                ->with(['apartment:id,name', 'cleaner:id,name'])
                ->latest()->get(['id', 'apartment_id', 'cleaner_id', 'result_zone', 'inspection_date', 'comment']))
                ->filter(fn ($c) => $matches('Контроль', '#'.$c->id, $c->apartment?->name, $c->cleaner?->name, $c->comment));
            $checks = $controls->map(fn ($c) => $this->item($c->apartment?->name ?? 'Контроль № '.$c->id, 'Контроль · '.$c->inspection_date?->format('d.m.Y'), 'page-profile.checks.result', [$c], 'clipboard-document-check', [
                'description' => $c->cleaner?->name,
                'status' => (!$user->canViewAllStaffActivity() && $c->result_zone === 'red') ? 'Есть замечания' : $c->result_zone_label,
                'tone' => match ($c->result_zone) { 'green' => 'green', 'red' => $user->canViewAllStaffActivity() ? 'red' : 'orange', 'yellow' => 'orange', default => 'neutral' },
                'check_kind' => 'control',
                'date' => $c->inspection_date?->getTimestamp() ?? 0,
            ]));
            $coachings = $source('coachings', fn () => \App\Models\Coaching::query()
                ->when(!$user->canViewAllStaffActivity(), fn ($q) => $q->where('user_id', $user->id))
                ->with(['apartment:id,name', 'cleaner:id,name'])->latest()->get())
                ->filter(fn ($row) => $matches('Коучинг', '#'.$row->id, $row->apartment?->name, $row->cleaner?->name, $row->reason));
            $checks = $checks->concat($coachings->map(fn ($row) => $this->item($row->apartment?->name ?? 'Коучинг № '.$row->id, 'Коучинг · '.$row->inspection_date?->format('d.m.Y'), 'page-coachings.show', [$row], 'academic-cap', [
                'description' => $row->cleaner?->name, 'check_kind' => 'coaching',
                'date' => $row->inspection_date?->getTimestamp() ?? 0,
            ])));
            $anti = $source('antigoccia', fn () => \App\Models\AntigocciaReport::query()
                ->when(!$user->canViewAllStaffActivity(), fn ($q) => $q->where('user_id', $user->id))
                ->with('apartment:id,name')->latest()->get())
                ->filter(fn ($row) => $matches('Антикапля', 'AntiGoccia', '#'.$row->id, $row->apartment?->name, $row->cleaner_name));
            $checks = $checks->concat($anti->map(fn ($row) => $this->item($row->apartment?->name ?? 'Антикапля № '.$row->id, 'Антикапля · '.$row->cleaning_date?->format('d.m.Y'), 'antigoccia.show', [$row], 'beaker', [
                'description' => $row->cleaner_name, 'check_kind' => 'anti',
                'date' => $row->cleaning_date?->getTimestamp() ?? 0,
            ])));
            $add('controls', 'Контроли', $checks->sortByDesc('date'));

            if (\Illuminate\Support\Facades\Schema::hasTable('knowledge_entities')) {
                $entities = $source('knowledge', fn () => \App\Models\KnowledgeEntity::query()->get(['id','slug','title','type','summary','body']))
                    ->filter(fn ($row) => $matches($row->title, $row->summary, $row->body));
                $add('knowledge', 'Справочник', $entities->map(fn ($row) => $this->item($row->title, \App\Models\KnowledgeEntity::TYPES[$row->type] ?? 'База знаний', 'knowledge.show', [$row], 'book-open', [
                    'description' => Str::limit(strip_tags((string) $row->summary), 140),
                ])));
            }

            // Match the detail pages' actual task/room/board visibility checks.
            if (\Illuminate\Support\Facades\Schema::hasTable('tasks') && \Illuminate\Support\Facades\Schema::hasTable('task_room_user') && \Illuminate\Support\Facades\Schema::hasTable('task_assignees')) {
                $manage = $user->canManageTasks();
                $rooms = \App\Models\TaskRoom::query()->when(!$manage, fn ($q) => $q->whereHas('users', fn ($members) => $members->where('users.id', $user->id)));
                $roomRows = $source('rooms', fn () => (clone $rooms)->get(['id','title','description']))
                    ->filter(fn ($row) => $matches($row->title, $row->description))
                    ->map(fn ($row) => $this->item($row->title, 'Рабочая комната', 'page-tasks.room', [$row], 'rectangle-group'));
                $boards = $source('boards', fn () => \App\Models\TaskBoard::query()->whereIn('task_room_id', (clone $rooms)->select('id'))
                    ->with('room:id,title')->get(['id','task_room_id','title','description']))
                    ->filter(fn ($row) => $matches($row->title, $row->description, $row->room?->title))
                    ->map(fn ($row) => $this->item($row->title, 'Доска · '.$row->room?->title, 'page-tasks.board', [$row], 'rectangle-group'));
                $tasks = $source('tasks', fn () => \App\Models\Task::query()
                    ->when(!$manage, fn ($q) => $q->where(fn ($scope) => $scope->where('assigned_to', $user->id)
                        ->orWhereHas('assignees', fn ($assignees) => $assignees->where('users.id', $user->id))
                        ->orWhereHas('room.users', fn ($members) => $members->where('users.id', $user->id))))
                    ->with('board:id,title')->latest()->get(['id','task_board_id','title','description','status','deadline_at']))
                    ->filter(fn ($row) => $matches($row->title, $row->description, $row->board?->title))
                    ->map(fn ($row) => $this->item($row->title, 'Задача'.($row->board ? ' · '.$row->board->title : ''), 'page-tasks.show', [$row], 'clipboard-document-list', [
                        'description' => Str::limit(strip_tags((string) $row->description), 140),
                        'status' => $row->isOverdue() ? 'Просрочена' : $row->displayStatus(),
                        'tone' => $row->isOverdue() ? 'orange' : match($row->status) { 'done'=>'green', 'in_progress'=>'blue', default=>'neutral' },
                    ]));
                $add('tasks', 'Задачи и комнаты', $tasks->concat($roomRows)->concat($boards));
            }
        }

        return collect($groups)->sortByDesc(fn ($group, $key) => self::rankScore($group['items'][0], $needle, $key, $role, $recentUrls))->all();
    }
}
