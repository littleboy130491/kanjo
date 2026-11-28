<?php

namespace App\Filament\Admin\Resources\CustomDocs\Actions;

use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\CustomDocs\CustomDocResource;
use App\Models\CustomDoc;
use Filament\Actions\Action;

class DuplicateCustomDocAction
{
    public static function make(
        string $name = 'duplicate_custom_doc',
        string $label = 'Duplicate',
        bool $asLink = false,
    ): Action {
        $action = Action::make($name)
            ->label($label)
            ->icon('heroicon-o-document-duplicate')
            ->action(function (CustomDoc $record) {
                $duplicate = self::duplicate($record);

                return redirect(CustomDocResource::getUrl('edit', ['record' => $duplicate]));
            });

        if ($asLink) {
            $action->link();
        }

        return $action;
    }

    public static function duplicate(CustomDoc $record): CustomDoc
    {
        $duplicate = $record->replicate([
            'document_number',
            'slug',
            'document_number_raw',
            'document_number_override',
            'issue_month',
            'issue_year',
            'created_at',
            'updated_at',
            'deleted_at',
        ]);

        $duplicate->status = DocumentStatus::DRAFT;
        $duplicate->document_number = null;
        $duplicate->document_number_raw = null;
        $duplicate->issue_month = null;
        $duplicate->issue_year = null;
        $duplicate->document_number_override = false;
        $duplicate->issue_date = now()->toDateString();
        $duplicate->save();

        return $duplicate;
    }
}
