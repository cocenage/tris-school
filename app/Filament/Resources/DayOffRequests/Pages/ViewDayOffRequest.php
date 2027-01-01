<?php

namespace App\Filament\Resources\DayOffRequests\Pages;

use App\Filament\Resources\DayOffRequests\DayOffRequestResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDayOffRequest extends ViewRecord
{
    protected static string $resource = DayOffRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('workflow')
                ->label('Переписка')
                ->visible(function (): bool {
                    if (!\App\Services\Forms\RequestWorkflowService::available()) return false;
                    $flow = \App\Models\RequestWorkflow::where('kind', 'day_off')->where('request_id', $this->record->id)->first();
                    return $flow && app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user());
                })
                ->url(fn () => route('page-applications.workflows', \App\Models\RequestWorkflow::where('kind', 'day_off')->where('request_id', $this->record->id)->value('id'))),
            Action::make('back')
                ->label('Назад')
                ->icon('heroicon-m-arrow-left')
                ->url(DayOffRequestResource::getUrl('index'))
                ->color('gray')
                ->outlined(),
            Action::make('compact_review')
                ->label(fn (): string => (int) $this->record->telegram_review_version > 0 ? 'Изменить решение' : 'Рассмотреть заявку')
                ->visible(fn (): bool => app(\App\Services\Forms\StructuredRequestReview::class)->canOpen('day_off', $this->record, auth()->user(), false))
                ->url(fn (): string => route('structured.admin.show', ['day_off', $this->record->id])),
            EditAction::make()->visible(fn (): bool => $this->record->telegram_review_version === null),
        ];
    }
}
