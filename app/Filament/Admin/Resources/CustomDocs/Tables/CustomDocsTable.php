<?php

namespace App\Filament\Admin\Resources\CustomDocs\Tables;

use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\CustomDocs\Actions\DownloadCustomDocPdfAction;
use App\Filament\Admin\Resources\CustomDocs\Actions\DuplicateCustomDocAction;
use App\Filament\Admin\Resources\CustomDocs\Actions\ViewCustomDocDocumentAction;
use App\Models\CustomDoc;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CustomDocsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('document_number')
                    ->label('Doc Number')
                    ->searchable()
                    ->sortable()
                    ->description(fn (CustomDoc $record): ?string => $record->resourceLock?->isActive()
                        ? (($record->resourceLock->user?->name ?? 'Someone').' is editing this record')
                        : null),
                TextColumn::make('title')
                    ->state(fn (CustomDoc $record): string => $record->titleText(config('app.locale', 'en')))
                    ->searchable()
                    ->limit(40),
                TextColumn::make('client_company')
                    ->searchable()
                    ->sortable()
                    ->limit(30),
                TextColumn::make('client_pic_name')
                    ->label('Client PIC')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('company_name')
                    ->searchable()
                    ->sortable()
                    ->limit(30),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (DocumentStatus $state): string => $state->getLabel())
                    ->color(fn (DocumentStatus $state): string => $state->getColor())
                    ->sortable(),
                TextColumn::make('content_format')
                    ->label('Format')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (CustomDoc $record): string => $record->contentFormat()->getLabel())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('issue_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(DocumentStatus::options(DocumentStatus::invoiceCases())),
                SelectFilter::make('company_id')
                    ->label('Company')
                    ->relationship('company', 'brand_name')
                    ->searchable()
                    ->preload(),
                Filter::make('issue_date')
                    ->form([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('issue_date', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('issue_date', '<=', $date))),
            ])
            ->recordActions([
                DuplicateCustomDocAction::make(),
                ViewCustomDocDocumentAction::make(),
                DownloadCustomDocPdfAction::make(),
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab !== 'trash'),
                RestoreAction::make()
                    ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab === 'trash'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('change_status')
                        ->label('Change Status')
                        ->icon('heroicon-o-pencil-square')
                        ->form([
                            Select::make('status')
                                ->label('Status')
                                ->options(DocumentStatus::options(DocumentStatus::invoiceCases()))
                                ->required(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $status = DocumentStatus::from((string) $data['status']);

                            $records->each(fn (CustomDoc $record): bool => $record->update(['status' => $status]));
                        })
                        ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab !== 'trash'),
                    DeleteBulkAction::make()
                        ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab !== 'trash'),
                    RestoreBulkAction::make()
                        ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab === 'trash'),
                    ForceDeleteBulkAction::make()
                        ->visible(fn (ListRecords $livewire): bool => $livewire->activeTab === 'trash'),
                ]),
            ]);
    }
}
