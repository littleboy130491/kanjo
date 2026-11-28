<?php

namespace App\Filament\Admin\Resources\CustomDocs\Actions;

use App\Models\CustomDoc;
use Filament\Actions\Action;

class DownloadCustomDocPdfAction
{
    public static function make(
        string $name = 'download_pdf',
        string $label = 'Download PDF',
        bool $asLink = false,
    ): Action {
        $action = Action::make($name)
            ->label($label)
            ->icon('heroicon-o-arrow-down-tray')
            ->url(fn (CustomDoc $record): string => route('pdf.docs', [
                'slug' => $record->slug ?: str_replace('/', '-', $record->document_number),
            ]))
            ->openUrlInNewTab();

        if ($asLink) {
            $action->link();
        }

        return $action;
    }
}
