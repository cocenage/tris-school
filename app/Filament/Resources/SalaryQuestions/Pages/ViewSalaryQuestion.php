<?php

namespace App\Filament\Resources\SalaryQuestions\Pages;

use App\Filament\Resources\SalaryQuestions\SalaryQuestionResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSalaryQuestion extends ViewRecord
{
    protected static string $resource = SalaryQuestionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('workflow')
                ->label('Переписка')
                ->visible(function (): bool {
                    if (!\App\Services\Forms\RequestWorkflowService::available()) return false;
                    $flow = \App\Models\RequestWorkflow::where('kind', 'salary')->where('request_id', $this->record->id)->first();
                    return $flow && app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user());
                })
                ->url(fn () => route('page-applications.workflows', \App\Models\RequestWorkflow::where('kind', 'salary')->where('request_id', $this->record->id)->value('id'))),
            EditAction::make(),
        ];
    }
}
