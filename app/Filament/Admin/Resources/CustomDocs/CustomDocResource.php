<?php

namespace App\Filament\Admin\Resources\CustomDocs;

use App\Filament\Admin\Resources\CustomDocs\Pages\CreateCustomDoc;
use App\Filament\Admin\Resources\CustomDocs\Pages\EditCustomDoc;
use App\Filament\Admin\Resources\CustomDocs\Pages\ListCustomDocs;
use App\Filament\Admin\Resources\CustomDocs\RelationManagers\DocumentViewsRelationManager;
use App\Filament\Admin\Resources\CustomDocs\Schemas\CustomDocForm;
use App\Filament\Admin\Resources\CustomDocs\Tables\CustomDocsTable;
use App\Models\CustomDoc;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomDocResource extends Resource
{
    protected static ?string $model = CustomDoc::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document';

    protected static string|UnitEnum|null $navigationGroup = 'Documents';

    protected static ?int $navigationSort = 40;

    protected static ?string $modelLabel = 'Custom Doc';

    protected static ?string $pluralModelLabel = 'Custom Docs';

    protected static ?string $slug = 'custom-docs';

    public static function form(Schema $schema): Schema
    {
        return CustomDocForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomDocsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['resourceLock.user']);
    }

    public static function getRelations(): array
    {
        return [
            DocumentViewsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomDocs::route('/'),
            'create' => CreateCustomDoc::route('/create'),
            'edit' => EditCustomDoc::route('/{record}/edit'),
        ];
    }
}
