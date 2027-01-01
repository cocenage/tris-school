<?php

namespace App\Filament\Resources\VacationRequests\Pages;

use App\Filament\Resources\VacationRequests\VacationRequestResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewVacationRequest extends ViewRecord
{
    protected static string $resource = VacationRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('workflow')
                ->label('Переписка')
                ->visible(function (): bool {
                    if (!\App\Services\Forms\RequestWorkflowService::available()) return false;
                    $flow = \App\Models\RequestWorkflow::where('kind', 'vacation')->where('request_id', $this->record->id)->first();
                    return $flow && app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user());
                })
                ->url(fn () => route('page-applications.workflows', \App\Models\RequestWorkflow::where('kind', 'vacation')->where('request_id', $this->record->id)->value('id'))),
            Action::make('back')
                ->label('Назад')
                ->icon('heroicon-m-arrow-left')
                ->url(VacationRequestResource::getUrl('index'))
                ->color('gray')
                ->outlined(),

            Action::make('compact_review')
                ->label(fn (): string => (int) $this->record->telegram_review_version > 0 ? 'Изменить решение' : 'Рассмотреть заявку')
                ->visible(fn (): bool => app(\App\Services\Forms\StructuredRequestReview::class)->canOpen('vacation', $this->record, auth()->user(), false))
                ->url(fn (): string => route('structured.admin.show', ['vacation', $this->record->id])),
            EditAction::make()->visible(fn (): bool => $this->record->telegram_review_version === null),
        ];
    }
}