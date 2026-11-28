<?php

namespace App\Filament\Admin\Resources\CustomDocs\Actions;

use App\Models\CustomDoc;
use Filament\Actions\Action;

class ViewCustomDocDocumentAction
{
    public static function make(bool $asLink = false): Action
    {
        $action = Action::make('view_document')
            ->label('View Document')
            ->icon('heroicon-o-eye')
            ->url(fn (CustomDoc $record): string => route('docs.show', [
                'slug' => $record->slug ?: str_replace('/', '-', $record->document_number),
            ]))
            ->openUrlInNewTab();

        if ($asLink) {
            $action->link();
        }

        return $action;
    }
}
