<?php

namespace App\Filament\Admin\Resources\CustomDocs\Pages;

use App\Filament\Admin\Resources\Concerns\UsesResourceLock;
use App\Filament\Admin\Resources\CustomDocs\Actions\DownloadCustomDocPdfAction;
use App\Filament\Admin\Resources\CustomDocs\Actions\DuplicateCustomDocAction;
use App\Filament\Admin\Resources\CustomDocs\Actions\ViewCustomDocDocumentAction;
use App\Filament\Admin\Resources\CustomDocs\CustomDocResource;
use App\Filament\Admin\Resources\CustomDocs\Schemas\CustomDocForm;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditCustomDoc extends EditRecord
{
    use UsesResourceLock;

    protected static string $resource = CustomDocResource::class;

    protected function getHeaderActions(): array
    {
        return $this->mergeLockActions([
            Action::make('save')
                ->label('Save')
                ->icon('heroicon-o-check')
                ->color('primary')
                ->link()
                ->action('save'),
            DuplicateCustomDocAction::make(name: 'duplicate', asLink: true),
            ViewCustomDocDocumentAction::make(asLink: true),
            DownloadCustomDocPdfAction::make(name: 'create_pdf', label: 'Create PDF', asLink: true)
                ->icon('heroicon-o-document-arrow-down'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['content'] = $this->getRecord()->getTranslations('content');

        return CustomDocForm::fillContentState($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return CustomDocForm::dehydrateContentState($data);
    }
}
