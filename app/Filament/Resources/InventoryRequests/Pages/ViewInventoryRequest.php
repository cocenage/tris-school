<?php

namespace App\Filament\Resources\InventoryRequests\Pages;

use App\Filament\Resources\InventoryRequests\InventoryRequestResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInventoryRequest extends ViewRecord
{
    protected static string $resource = InventoryRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('workflow')
                ->label('Переписка')
                ->visible(function (): bool {
                    if (!\App\Services\Forms\RequestWorkflowService::available()) return false;
                    $flow = \App\Models\RequestWorkflow::where('kind', 'inventory')->where('request_id', $this->record->id)->first();
                    return $flow && app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user());
                })
                ->url(fn () => route('page-applications.workflows', \App\Models\RequestWorkflow::where('kind', 'inventory')->where('request_id', $this->record->id)->value('id'))),
            Action::make('compact_review')
                ->label(fn (): string => (int) $this->record->telegram_review_version > 0 ? 'Изменить решение' : 'Рассмотреть заявку')
                ->visible(fn (): bool => app(\App\Services\Forms\StructuredRequestReview::class)->canOpen('inventory', $this->record, auth()->user(), false))
                ->url(fn (): string => route('structured.admin.show', ['inventory', $this->record->id])),
            EditAction::make()->visible(fn (): bool => $this->record->telegram_review_version === null),
        ];
    }
}
