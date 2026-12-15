<?php

namespace App\Console\Commands;

use App\Models\InventoryRequest;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\TelegramOutboundOperation;
use App\Services\Forms\StaffFormAttachmentSyncService;
use App\Services\Forms\TelegramStructuredRequestService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecoverRejectedStaffRequests extends Command
{
    protected $signature = 'telegram:recover-rejected-staff {operations* : Explicit rejected outbound operation IDs}';

    protected $description = 'Recover explicitly rejected staff cards without a prior receipt';

    public function handle(): int
    {
        $types = [
            'SalaryQuestion' => [SalaryQuestion::class, 'salary'],
            'ScheduleQuestion' => [ScheduleQuestion::class, 'schedule'],
            'InventoryRequest' => [InventoryRequest::class, 'inventory'],
        ];
        $failed = false;
        foreach (array_unique($this->argument('operations')) as $id) {
            $claim = DB::transaction(function () use ($id, $types) {
                $op = TelegramOutboundOperation::query()->lockForUpdate()->find($id);
                if (! $op || $op->status !== 'failed' || (int) $op->error_code !== 400
                    || $op->telegram_message_id || ! isset($types[$op->source_type])) {
                    return null;
                }
                [$model, $kind] = $types[$op->source_type];
                $record = $model::query()->lockForUpdate()->find($op->source_id);
                if (! $record || $record->status !== 'pending' || $record->telegram_source_message_id) {
                    return null;
                }
                if (TelegramOutboundOperation::query()->where('source_type', $op->source_type)
                    ->where('source_id', $op->source_id)->whereKeyNot($op->id)
                    ->whereIn('status', ['sent', 'edited', 'pending', 'uncertain'])->exists()) {
                    return null;
                }
                $op->update(['status' => 'expected', 'error_code' => null, 'error_reason' => null]);
                return [$record, $kind, $op->operation_key];
            });
            if (! $claim) {
                $this->warn("{$id}: skipped");
                continue;
            }
            [$record, $kind, $key] = $claim;
            try {
                if ($kind === 'inventory') {
                    app(TelegramStructuredRequestService::class)->sendCreated($kind, $record);
                } else {
                    app(StaffFormAttachmentSyncService::class)->publish($kind, $record);
                }
            } catch (Throwable $exception) {
                $failed = true;
            }
            $status = TelegramOutboundOperation::query()->where('operation_key', $key)->value('status');
            $this->info("{$id}: {$status}");
            if ($status !== 'sent') $failed = true;
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
