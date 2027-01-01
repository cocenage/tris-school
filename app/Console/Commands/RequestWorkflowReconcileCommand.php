<?php

namespace App\Console\Commands;

use App\Models\RequestWorkflow;
use App\Services\Forms\RequestLifecycle;
use App\Services\Forms\RequestWorkflowService;
use Illuminate\Console\Command;

class RequestWorkflowReconcileCommand extends Command
{
    protected $signature = 'requests:reconcile-workflows';
    protected $description = 'Reconcile request workflow state and notify overdue participants';

    public function handle(RequestWorkflowService $service): int
    {
        if (!RequestWorkflowService::available()) return self::SUCCESS;
        foreach (RequestLifecycle::TYPES as $kind => [$model]) {
            $model::query()->whereIn('status', ['pending', 'in_progress'])->chunkById(100, function ($records) use ($service, $kind) {
                foreach ($records as $record) $service->sync($kind, $record);
            });
        }
        RequestWorkflow::where('stage', '!=', 'closed')->chunkById(100, function ($flows) use ($service) {
            foreach ($flows as $flow) {
                $model = RequestLifecycle::TYPES[$flow->kind][0];
                $record = $model::find($flow->request_id);
                if (!$record) {
                    $flow->update(['stage' => 'closed', 'due_at' => null]);
                    continue;
                }
                $service->sync($flow->kind, $record);
                $service->checkDeadline($flow);
            }
        });
        return self::SUCCESS;
    }
}
