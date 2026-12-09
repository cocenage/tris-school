<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Throwable;

/** Read-only, secret-free observations of the expected single-VPS deployment. */
class TelegramInfrastructureHealth
{
    public function snapshot(): array
    {
        $checks = [
            'scheduler_timer' => $this->timer('tris-scheduler.timer', 180),
            'scheduler_service' => $this->service('tris-scheduler.service'),
        ];
        if (config('services.telegram.work_polling_systemd_enabled', false)) {
            $checks['work_timer'] = $this->timer('tris-work-poll.timer', 360);
            $checks['work_service'] = $this->service('tris-work-poll.service');
        }
        if (config('services.telegram.scheduled_delivery_systemd_enabled', false)) {
            $checks['delivery_timer'] = $this->timer('tris-scheduled-delivery.timer', 180);
            $checks['delivery_service'] = $this->service('tris-scheduled-delivery.service');
        }
        $workers = $this->workers();
        $checks = [...$checks, ...$workers];
        $depth = [];
        try {
            $driver = config('queue.connections.'.config('queue.default').'.driver');
            if (! in_array($driver, ['redis', 'database'], true)) {
                $checks['queue_backend'] = 'unknown';
            } else {
                foreach (['default', 'telegram'] as $name) {
                    $depth[$name] = Queue::size($name);
                }
                $checks['queue_backend'] = 'working';
            }
        } catch (Throwable) {
            $checks['queue_backend'] = 'unavailable';
            $depth = [];
        }

        return [
            'state' => in_array('unavailable', $checks, true) ? 'incident'
                : (in_array('unknown', $checks, true) ? 'warning' : 'ok'),
            'checks' => $checks,
            'queue_depth' => $depth,
        ];
    }

    protected function run(array $arguments): ?string
    {
        try {
            $process = new Process($arguments, env: ['LC_ALL' => 'C']);
            $process->setTimeout(3);
            $process->run();
            // Supervisor returns nonzero when some workers are stopped; its
            // stdout still contains valid status rows. Never expose raw output.
            $output = trim($process->getOutput());

            return $output === '' ? null : $output;
        } catch (Throwable) {
            return null;
        }
    }

    private function timer(string $unit, int $maxAge): string
    {
        $output = $this->run(['systemctl', 'show', $unit, '--property=LoadState,ActiveState,LastTriggerUSec']);
        if ($output === null) {
            return 'unknown';
        }
        $fields = [];
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $fields[$key] = $value;
            }
        }
        if (($fields['LoadState'] ?? '') === 'not-found') {
            return 'unavailable';
        }
        if (($fields['ActiveState'] ?? '') !== 'active') {
            return isset($fields['ActiveState']) ? 'unavailable' : 'unknown';
        }
        $last = strtotime($fields['LastTriggerUSec'] ?? '');
        if ($last === false || $last > time() + 30) {
            return 'unknown';
        }

        return time() - $last > $maxAge ? 'unavailable' : 'working';
    }

    private function service(string $unit): string
    {
        $output = $this->run(['systemctl', 'show', $unit, '--property=LoadState,Result']);
        if ($output === null) {
            return 'unknown';
        }
        if (str_contains($output, 'LoadState=not-found')) {
            return 'unavailable';
        }
        if (preg_match('/^Result=([^\r\n]+)$/m', $output, $matches)) {
            return $matches[1] === 'success' ? 'working' : 'unavailable';
        }

        return 'unknown';
    }

    private function workers(): array
    {
        $output = $this->run(['supervisorctl', 'status']);
        $checks = [];
        foreach (['tris-default', 'tris-telegram'] as $group) {
            $states = [];
            if ($output !== null) {
                foreach (explode("\n", $output) as $line) {
                    if (preg_match('/^'.preg_quote($group, '/').'(?:[:_-][^\s]+)?\s+([A-Z]+)\b/', trim($line), $match)) {
                        $states[] = $match[1];
                    }
                }
            }
            $checks[$group] = $states === [] ? 'unknown'
                : (array_diff($states, ['RUNNING']) === [] ? 'working' : 'unavailable');
        }

        return $checks;
    }
}
