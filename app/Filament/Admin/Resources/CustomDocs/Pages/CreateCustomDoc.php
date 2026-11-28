<?php

namespace App\Filament\Admin\Resources\CustomDocs\Pages;

use App\Filament\Admin\Resources\CustomDocs\CustomDocResource;
use App\Filament\Admin\Resources\CustomDocs\Schemas\CustomDocForm;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomDoc extends CreateRecord
{
    protected static string $resource = CustomDocResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Create')
                ->icon('heroicon-o-plus')
                ->color('primary')
                ->action('create'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return CustomDocForm::dehydrateContentState($data);
    }
}
