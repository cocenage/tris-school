<?php

namespace App\Observers;

use App\Services\Forms\RequestLifecycle;
use App\Services\Forms\RequestWorkflowService;
use Illuminate\Database\Eloquent\Model;

class RequestWorkflowObserver
{
    public function created(Model $record): void
    {
        $this->sync($record, true);
    }

    public function updated(Model $record): void
    {
        if ($record->wasChanged('status')) $this->sync($record, false);
    }

    private function sync(Model $record, bool $notify): void
    {
        foreach (RequestLifecycle::TYPES as $kind => [$model]) {
            if ($record instanceof $model) {
                app(RequestWorkflowService::class)->sync($kind, $record, $notify);
                return;
            }
        }
    }
}
