<?php

namespace App\Filament\Admin\Resources\CustomDocs\Pages;

use App\Filament\Admin\Resources\Concerns\RefreshesListRecords;
use App\Filament\Admin\Resources\Concerns\UsesPolling;
use App\Filament\Admin\Resources\CustomDocs\CustomDocResource;
use Filament\Actions\CreateAction;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListCustomDocs extends ListRecords
{
    use RefreshesListRecords;
    use UsesPolling;

    protected static string $resource = CustomDocResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        return [
            'active' => Tab::make('Active')
                ->modifyQueryUsing(fn (Builder $query) => $query->withoutTrashed()),
            'trash' => Tab::make('Trash')
                ->modifyQueryUsing(fn (Builder $query) => $query->onlyTrashed()),
        ];
    }
}
