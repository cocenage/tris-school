<?php

namespace App\Filament\Resources\FeedbackSuggestions\Pages;

use App\Filament\Resources\FeedbackSuggestions\FeedbackSuggestionResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewFeedbackSuggestion extends ViewRecord
{
    protected static string $resource = FeedbackSuggestionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('workflow')
                ->label('Переписка')
                ->visible(function (): bool {
                    if (!\App\Services\Forms\RequestWorkflowService::available()) return false;
                    $flow = \App\Models\RequestWorkflow::where('kind', 'feedback')->where('request_id', $this->record->id)->first();
                    return $flow && app(\App\Services\Forms\RequestWorkflowService::class)->canView($flow, auth()->user());
                })
                ->url(fn () => route('page-applications.workflows', \App\Models\RequestWorkflow::where('kind', 'feedback')->where('request_id', $this->record->id)->value('id'))),
            EditAction::make(),
        ];
    }
}
