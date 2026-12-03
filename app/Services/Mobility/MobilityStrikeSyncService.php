<?php

namespace App\Services\Mobility;

use App\Jobs\DeliverMobilityAlert;
use App\Models\MobilityAlert;
use App\Models\MobilityAlertMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MobilityStrikeSyncService
{
    public array $previewItems = [];

    public ?string $sourceIssue = null;

    public function __construct(private MitStrikeSource $source) {}

    public function sync(bool $dryRun = false): array
    {
        $this->previewItems = [];
        $this->sourceIssue = null;
        $counts = array_fill_keys(['fetched', 'normalized', 'relevant', 'new', 'updated', 'cancelled', 'unchanged', 'queued', 'already_notified', 'would_queue', 'failed'], 0);
        $counts['targets_configured'] = count($this->targets());
        $counts['analytics_bot_configured'] = filled(config('services.telegram.analytics_bot_token'));
        try {
            $result = $this->source->fetch();
        } catch (\Throwable $error) {
            $counts['failed']++;
            $this->sourceIssue = match (true) {
                $error instanceof \Illuminate\Http\Client\ConnectionException => str_contains($error->getMessage(), 'cURL error 28') ? 'connection_timeout' : 'connection_failed',
                $error instanceof \Illuminate\Http\Client\RequestException => 'http_'.$error->response->status(),
                $error instanceof \RuntimeException && str_contains($error->getMessage(), 'registry table was not recognized') => 'registry_structure_unrecognized',
                default => 'fetch_or_parse_failed',
            };
            if (! $dryRun) {
                Log::warning('Mobility MIT fetch/parse failed; ledger unchanged', $counts + ['error_class' => get_class($error), 'issue' => $this->sourceIssue]);
            }

            return $counts;
        }
        $counts['normalized'] = count($result['items']);
        $counts['failed'] = $result['invalid'];
        $counts['fetched'] = $result['fetched'];
        $relevantItems = collect($result['items'])
            ->filter(fn (array $item): bool => $this->source->relevant($item))
            ->values()
            ->all();
        $this->previewItems = $relevantItems;
        foreach ($relevantItems as $item) {
            if ($item['status'] !== 'cancelled' && $item['ends_at'] < now('Europe/Rome')->toDateString()) {
                continue;
            }
            $counts['relevant']++;
            $before = $counts;
            try {
                $apply = function () use ($item, $dryRun, &$counts): void {
                    $query = MobilityAlert::query()->where('external_hash', $item['identity']);
                    $alert = ($dryRun ? $query : $query->lockForUpdate())->first();
                    $old = $alert?->strike_metadata ?? [];
                    $kind = ! $alert ? 'new' : (($old['version'] ?? null) === $item['version'] ? 'unchanged' : 'updated');
                    if ($item['status'] === 'cancelled' && $kind !== 'unchanged') {
                        $kind = 'cancelled';
                    }
                    $counts[$kind]++;
                    $revision = $kind === 'unchanged' ? ($old['revision'] ?? 1) : ($old['revision'] ?? 0) + 1;
                    $districts = app(MobilityStrikeCoverage::class)->districts('mit', $item);
                    if ($dryRun) {
                        if ($districts === [] || ! $this->shouldNotify($item, $kind, $old)) {
                            if ($alert) {
                                $counts['already_notified'] += MobilityAlertMessage::query()
                                    ->where('mobility_alert_id', $alert->id)
                                    ->where('message_type', 'strike_alert')
                                    ->whereNotNull('sent_at')->count();
                            }

                            return;
                        }
                        foreach ($this->targets() as $target) {
                            $key = $this->deliveryKey($alert?->id ?? 0, $revision, $item['version'], $target);
                            $existing = MobilityAlertMessage::query()->where('delivery_key', $key)->first();
                            if ($existing?->sent_at) {
                                $counts['already_notified']++;
                            } elseif (! $existing || ! $existing->queued_at || $existing->queued_at->lte(now()->subHour())) {
                                $counts['would_queue']++;
                            }
                        }

                        return;
                    }
                    if ($kind !== 'unchanged') {
                        $item['notification_kind'] = $kind;
                        $item['revision'] = $revision;
                        $item['previous'] = array_intersect_key($old, array_flip(['starts_at', 'ends_at', 'duration', 'scope', 'operator', 'sector', 'region', 'province', 'notes']));
                        $alert ??= new MobilityAlert(['external_hash' => $item['identity']]);
                        $alert->fill([
                            'source' => 'mit', 'title' => Str::limit('Sciopero '.$item['operator'], 250, ''),
                            'description' => trim($item['duration'].' '.$item['notes']),
                            'type' => 'strike', 'risk' => $item['status'] === 'cancelled' ? 'low' : 'high',
                            'district' => $item['region'] ?: $item['province'],
                            'starts_at' => $item['starts_at'], 'ends_at' => $item['ends_at'],
                            'url' => config('mobility.strike_source_url'), 'strike_metadata' => $item,
                        ])->save();
                    }
                    if ($districts === [] || ! $this->shouldNotify($item, $kind, $old)) {
                        return;
                    }
                    foreach ($this->targets() as $target) {
                        $key = $this->deliveryKey($alert->id, $revision, $item['version'], $target);
                        $message = MobilityAlertMessage::firstOrCreate(['delivery_key' => $key], [
                            'mobility_alert_id' => $alert->id, 'message_type' => 'strike_alert',
                            'chat_id' => $target['chat'], 'thread_id' => $target['thread'],
                            'telegram_message_id' => '', 'text' => app(MobilityStrikesSummaryFormatter::class)->formatTelegramAlert($alert, $districts),
                        ]);
                        $message = MobilityAlertMessage::query()->lockForUpdate()->findOrFail($message->id);
                        $counts['queued'] += $this->enqueue($message);
                    }
                };
                if ($dryRun) {
                    $apply();
                } else {
                    // Persist the durable reservation first. The queued job is added
                    // after commit and stale reservations are recovered below.
                    DB::transaction($apply);
                }
            } catch (\Throwable $error) {
                if (! $dryRun) {
                    Log::warning('Mobility strike persistence/queue failed', ['error_class' => get_class($error)]);
                }
                $counts = $before;
                $counts['failed']++;
            }
        }
        if (! $dryRun && ($activation = $this->notificationActivation())) {
            MobilityAlertMessage::query()->where('message_type', 'strike_alert')->whereNull('sent_at')->whereNull('deleted_at')
                ->where('created_at', '>=', $activation)
                ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subHour()))
                ->each(function (MobilityAlertMessage $message) use (&$counts): void {
                    try {
                        $counts['queued'] += DB::transaction(function () use ($message): int {
                            return $this->enqueue(MobilityAlertMessage::query()->lockForUpdate()->findOrFail($message->id));
                        });
                    } catch (\Throwable) {
                        $counts['failed']++;
                    }
                });
            Log::info('Mobility strike sync completed', $counts);
        }

        return $counts;
    }

    /**
     * Persist an official operator notice using the existing alert and delivery
     * ledger. Rolling operator pages also need the date of each announcement.
     */
    public function syncExternalNotice(array $event): int
    {
        $source = (string) ($event['source'] ?? '');
        $url = (string) ($event['url'] ?? '');
        if (! in_array($source, ['atm', 'trenord'], true) || $url === '') {
            return 0;
        }

        $metadata = (array) ($event['metadata'] ?? []);
        $status = (string) ($metadata['status'] ?? 'unknown');
        $urlKey = $source.'|'.mb_strtolower((string) ($event['identity_url'] ?? $url));
        $noticeDate = $event['notice_date'] ?? null;
        $identity = sha1($noticeDate === null ? $urlKey : $urlKey.'|'.$noticeDate);
        $version = hash('sha256', json_encode([
            $event['title'] ?? '', $event['description'] ?? '', $status,
            $event['starts_at'] ?? null, $event['ends_at'] ?? null, $metadata['duration'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $created = false;

        DB::transaction(function () use ($event, $source, $url, $metadata, $status, $identity, $version, $urlKey, $noticeDate, &$created): void {
            $alert = MobilityAlert::query()->where('external_hash', $identity)->lockForUpdate()->first();
            if ($alert === null && $noticeDate !== null) {
                $alert = MobilityAlert::query()
                    ->where('external_hash', sha1($urlKey))
                    ->whereDate('starts_at', $noticeDate)
                    ->lockForUpdate()
                    ->first();
            }
            $old = $alert?->strike_metadata ?? [];
            $rfi = ($metadata['notice_provider'] ?? null) === 'rfi';
            $wasRfi = ($old['notice_provider'] ?? null) === 'rfi';
            if ($rfi && $status === 'scheduled' && in_array($old['status'] ?? null, ['cancelled', 'postponed'], true)) {
                return;
            }
            if ($rfi !== $wasRfi && $status === 'scheduled' && ($old['status'] ?? null) === 'scheduled'
                && $alert?->starts_at?->toDateString() === ($event['starts_at'] ?? null)
                && $alert?->ends_at?->toDateString() === ($event['ends_at'] ?? null)
                && ($old['duration'] ?? null) === ($metadata['duration'] ?? null)) {
                $version = $old['version'];
                $metadata['publication_date'] = max($old['publication_date'] ?? null, $metadata['publication_date'] ?? null);
            }
            if (($old['version'] ?? null) === $version) {
                $kind = (string) ($old['notification_kind'] ?? 'new');
                $revision = (int) ($old['revision'] ?? 1);
            } else {
                $kind = $alert === null
                    ? 'new'
                    : match ($status) {
                        'postponed' => 'postponed',
                        'cancelled' => 'cancelled',
                        default => 'updated',
                    };
                $revision = (int) ($old['revision'] ?? 0) + 1;
                $metadata = array_merge($metadata, [
                    'identity' => $identity,
                    'version' => $version,
                    'revision' => $revision,
                    'notification_kind' => $kind,
                    'previous' => array_intersect_key($old, array_flip(['status', 'starts_at', 'ends_at', 'duration', 'notes'])),
                ]);

                $alert ??= new MobilityAlert;
                $alert->fill([
                    'external_hash' => $identity,
                    'source' => $source,
                    'title' => Str::limit((string) ($event['title'] ?? 'Transport strike notice'), 250, ''),
                    'description' => $event['description'] ?? null,
                    'url' => $url,
                    'type' => 'strike',
                    'risk' => $event['risk'] ?? 'medium',
                    'district' => $event['district'] ?? null,
                    'starts_at' => $event['starts_at'] ?? null,
                    'ends_at' => $event['ends_at'] ?? null,
                    'strike_metadata' => $metadata,
                ])->save();
                $created = $created || $alert->wasRecentlyCreated;
            }

            $districts = app(MobilityStrikeCoverage::class)->districts($source, $metadata, $alert->district);
            if ($districts === [] || ! $this->shouldNotifyExternal(
                $metadata,
                $kind,
                $alert->starts_at?->toDateString(),
                $alert->ends_at?->toDateString(),
            )) {
                return;
            }

            foreach ($this->targets() as $target) {
                $key = $this->deliveryKey($alert->id, $revision, $version, $target);
                $message = MobilityAlertMessage::firstOrCreate(['delivery_key' => $key], [
                    'mobility_alert_id' => $alert->id,
                    'message_type' => 'strike_alert',
                    'chat_id' => $target['chat'],
                    'thread_id' => $target['thread'],
                    'telegram_message_id' => '',
                    'text' => app(MobilityStrikesSummaryFormatter::class)->formatTelegramAlert($alert, $districts),
                ]);
                $message = MobilityAlertMessage::query()->lockForUpdate()->findOrFail($message->id);
                $this->enqueue($message);
            }
        });

        return $created ? 1 : 0;
    }

    private function shouldNotifyExternal(array $metadata, string $kind, ?string $eventDate, ?string $endDate): bool
    {
        $activation = $this->notificationActivation();
        if (! $activation || ! in_array($metadata['status'] ?? null, ['scheduled', 'updated', 'postponed', 'cancelled'], true)) {
            return false;
        }

        $now = CarbonImmutable::now('Europe/Rome');
        if ($now->lt($activation)) {
            return false;
        }

        try {
            $published = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($metadata['publication_date'] ?? ''), 'Europe/Rome');
        } catch (\Throwable) {
            return false;
        }
        // Keep active strikes even if they were first announced before monitoring was enabled.
        if (! $published || $published->toDateString() !== ($metadata['publication_date'] ?? null)
            || $published->gt($now)) {
            return false;
        }

        if ($kind === 'new') {
            return ($metadata['status'] ?? null) === 'scheduled'
                && $eventDate !== null
                && ($endDate ?? $eventDate) >= $now->toDateString()
                && $eventDate <= $now->addDays(30)->toDateString();
        }

        return true;
    }

    private function enqueue(MobilityAlertMessage $message): int
    {
        if ($message->sent_at || $message->deleted_at || in_array($message->delivery_status, ['uncertain', 'superseded'], true)
            || ($message->queued_at && $message->queued_at->gt(now()->subHour()))) {
            return 0;
        }
        $message->forceFill(['queued_at' => now()])->save();
        DeliverMobilityAlert::dispatch($message->id)->onConnection('database')->onQueue('default')->afterCommit();

        return 1;
    }

    private function shouldNotify(array $item, string $kind, array $old): bool
    {
        $activation = $this->notificationActivation();
        $now = CarbonImmutable::now('Europe/Rome');
        if (! $activation || $now->lt($activation)) {
            return false;
        }

        if ($item['ends_at'] < $now->toDateString()
            || $item['starts_at'] > $now->addDays(30)->toDateString()) {
            return false;
        }

        if ($kind === 'unchanged') {
            if (in_array($old['notification_kind'] ?? null, ['updated', 'cancelled'], true)) {
                return true;
            }
        } elseif ($kind !== 'new') {
            return true;
        }

        if ($item['status'] === 'cancelled') {
            return false;
        }

        try {
            $announced = CarbonImmutable::createFromFormat('!d/m/Y', (string) ($item['proclaimed_at'] ?? ''), 'Europe/Rome');
        } catch (\Throwable) {
            return false;
        }

        return $announced && $announced->lte($now);
    }

    private function notificationActivation(): ?CarbonImmutable
    {
        if (! config('mobility.strike_notifications_enabled')) {
            return null;
        }

        $date = config('mobility.strike_notifications_active_since');
        try {
            $activation = CarbonImmutable::createFromFormat('!Y-m-d', (string) $date, 'Europe/Rome');
        } catch (\Throwable) {
            return null;
        }

        return $activation && $activation->toDateString() === $date ? $activation : null;
    }

    private function deliveryKey(int $alertId, int $revision, string $version, array $target): string
    {
        return hash('sha256', implode('|', [$alertId, $revision, $version, $target['chat'], $target['thread'] ?? '']));
    }

    private function targets(): array
    {
        $chat = trim((string) config('services.telegram.mobility_strike_chat_id'));
        $thread = trim((string) config('services.telegram.mobility_strike_thread_id'));

        return $chat !== '' && $thread !== '' ? [['chat' => $chat, 'thread' => $thread]] : [];
    }
}
