<?php

namespace App\Filament\Admin\Resources\CustomDocs\Schemas;

use App\Enums\ContentFormat;
use App\Enums\DocumentStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Clients\Schemas\ClientForm;
use App\Filament\Support\RichEditorHtml;
use App\Models\Client;
use App\Models\Company;
use App\Models\CustomDoc;
use App\Services\DocumentNumberGenerator;
use App\Support\CustomDocContent;
use App\Support\RichTextHtmlNormalizer;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use SolutionForest\FilamentTranslateField\Forms\Component\Translate;

class CustomDocForm
{
    /**
     * Form-only state keys holding the body for each editor. The model stores one `content`
     * field; these are mapped to and from it by fillContentState() and dehydrateContentState().
     */
    public const RICH_TEXT_STATE = 'content_rich_text';

    public const MARKDOWN_STATE = 'content_markdown';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Custom Doc')
                    ->tabs([
                        Tab::make('Document Info')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make('Document Numbering')
                                    ->schema([
                                        TextInput::make('document_number')
                                            ->label('Doc Number')
                                            ->helperText('Auto-generated unless edited manually.')
                                            ->maxLength(255)
                                            ->default(fn (Get $get): string => self::generateDocumentNumberPreview($get('issue_date')))
                                            ->placeholder('Auto-generated')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('document_number_override', filled($state))),
                                        Hidden::make('document_number_override')
                                            ->default(false)
                                            ->dehydrated(),
                                        TextInput::make('document_number_raw')
                                            ->label('Raw Number')
                                            ->numeric()
                                            ->minValue(1)
                                            ->default(fn (Get $get): int => self::generateNextDocumentRaw(self::resolveIssueDate($get('issue_date'))))
                                            ->required(fn (): bool => self::canEditDocumentRawNumber())
                                            ->visible(fn (): bool => self::canEditDocumentRawNumber())
                                            ->dehydrated(fn (): bool => self::canEditDocumentRawNumber())
                                            ->rules(fn (Get $get, ?CustomDoc $record): array => self::canEditDocumentRawNumber() ? [
                                                Rule::unique('custom_docs', 'document_number_raw')
                                                    ->where(fn ($query) => $query
                                                        ->where('issue_month', self::resolveDocumentNumberDate($record, $get('issue_date'))->month)
                                                        ->where('issue_year', self::resolveDocumentNumberDate($record, $get('issue_date'))->year))
                                                    ->ignore($record?->getKey()),
                                            ] : []),
                                        TextInput::make('slug')
                                            ->label('Public Slug')
                                            ->placeholder('Auto-generated')
                                            ->helperText(fn (Get $get): string => 'Public URL: '.url('/docs/'.Str::slug((string) ($get('slug') ?: self::generateSlugPreview($get('issue_date'))))))
                                            ->default(fn (Get $get): string => self::generateSlugPreview($get('issue_date')))
                                            ->maxLength(255)
                                            ->unique(ignoreRecord: true)
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', filled($state) ? Str::slug($state) : null))
                                            ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? Str::slug($state) : null),
                                    ])
                                    ->columns(3),

                                Section::make('Document Details')
                                    ->schema([
                                        DatePicker::make('issue_date')
                                            ->label('Document Date')
                                            ->required()
                                            ->default(now())
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(function ($state, Get $get, Set $set, ?CustomDoc $record): void {
                                                if ($record || $get('document_number_override')) {
                                                    return;
                                                }

                                                $set('document_number', self::generateDocumentNumberFromRaw($get('document_number_raw'), $state));
                                            }),
                                        Select::make('status')
                                            ->options(DocumentStatus::options(DocumentStatus::invoiceCases()))
                                            ->enum(DocumentStatus::class)
                                            ->default(DocumentStatus::PUBLISHED)
                                            ->required(),
                                    ])
                                    ->columns(2),
                            ]),

                        Tab::make('Parties')
                            ->icon('heroicon-o-user-group')
                            ->schema([
                                Section::make('Client')
                                    ->description('These client details are frozen on this document. Editing the client record later does not change them.')
                                    ->schema([
                                        Select::make('client_id')
                                            ->label('Load from Client Database')
                                            ->options(fn () => Client::query()
                                                ->orderBy('company')
                                                ->get()
                                                ->mapWithKeys(fn (Client $client) => [
                                                    $client->getKey() => (string) ($client->company ?: $client->name ?: 'Client #'.$client->getKey()),
                                                ]))
                                            ->searchable()
                                            ->preload()
                                            ->live()
                                            ->createOptionUsing(fn (array $data): int => Client::create($data)->getKey())
                                            ->createOptionForm(schema: [
                                                ClientForm::getClientInformationSection(),
                                                ClientForm::getNotesSection(),
                                            ])
                                            ->afterStateUpdated(function ($state, Set $set): void {
                                                $client = $state ? Client::find($state) : null;

                                                if (! $client) {
                                                    return;
                                                }

                                                $set('client_company', $client->company);
                                                $set('client_pic_name', $client->name);
                                                $set('client_email', $client->email);
                                                $set('client_phone', $client->phone);
                                                $set('client_address', $client->address);
                                            })
                                            ->columnSpanFull(),
                                        TextInput::make('client_company')
                                            ->label('Company Name')
                                            ->required()
                                            ->maxLength(255),
                                        TextInput::make('client_pic_name')
                                            ->label('PIC Name')
                                            ->required()
                                            ->maxLength(255),
                                        TextInput::make('client_pic_role')
                                            ->label('PIC Role')
                                            ->maxLength(255),
                                        TextInput::make('client_email')
                                            ->label('Email')
                                            ->email()
                                            ->maxLength(255),
                                        TextInput::make('client_phone')
                                            ->label('Phone')
                                            ->maxLength(255),
                                        Textarea::make('client_address')
                                            ->label('Company Address')
                                            ->rows(3)
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2),

                                Section::make('Our Company')
                                    ->schema([
                                        Select::make('company_id')
                                            ->label('Load from Company Database')
                                            ->options(fn () => Company::query()
                                                ->orderBy('brand_name')
                                                ->get()
                                                ->mapWithKeys(fn (Company $company) => [
                                                    $company->getKey() => (string) ($company->brand_name ?: $company->company_name ?: 'Company #'.$company->getKey()),
                                                ]))
                                            ->default(fn () => Company::first()?->id)
                                            ->required()
                                            ->searchable()
                                            ->preload()
                                            ->live()
                                            ->afterStateUpdated(function ($state, Set $set): void {
                                                $company = $state ? Company::find($state) : null;

                                                if (! $company) {
                                                    return;
                                                }

                                                $set('company_name', $company->company_name);
                                                $set('company_pic_name', (string) data_get($company->pic, '0.pic_name', ''));
                                                $set('company_pic_role', (string) data_get($company->pic, '0.pic_role', ''));
                                                $set('company_address', $company->address);
                                            })
                                            ->columnSpanFull(),
                                        TextInput::make('company_name')
                                            ->label('Company Name')
                                            ->default(fn (): string => (string) (Company::first()?->company_name ?? ''))
                                            ->required()
                                            ->maxLength(255),
                                        TextInput::make('company_pic_name')
                                            ->label('PIC Name')
                                            ->default(fn (): string => (string) data_get(Company::first()?->pic, '0.pic_name', ''))
                                            ->maxLength(255),
                                        TextInput::make('company_pic_role')
                                            ->label('PIC Role')
                                            ->default(fn (): string => (string) data_get(Company::first()?->pic, '0.pic_role', ''))
                                            ->maxLength(255),
                                        Textarea::make('company_address')
                                            ->label('Company Address')
                                            ->default(fn (): string => (string) (Company::first()?->address ?? ''))
                                            ->rows(3)
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2),
                            ]),

                        Tab::make('Content')
                            ->icon('heroicon-o-pencil-square')
                            ->schema([
                                Section::make('Content Settings')
                                    ->schema([
                                        ToggleButtons::make('content_format')
                                            ->label('Editor')
                                            ->helperText('Rich text uses the visual (Tiptap) editor. Markdown stores the Markdown source. Switching converts the current content.')
                                            ->options(ContentFormat::options())
                                            ->icons([
                                                ContentFormat::RICH_TEXT->value => 'heroicon-o-pencil',
                                                ContentFormat::MARKDOWN->value => 'heroicon-o-hashtag',
                                            ])
                                            ->default(ContentFormat::RICH_TEXT->value)
                                            ->inline()
                                            ->required()
                                            ->live()
                                            ->afterStateUpdated(function (mixed $old, mixed $state, Get $get, Set $set): void {
                                                self::convertEditorState($old, $state, $get, $set);
                                            }),
                                        Toggle::make('activate_translation')
                                            ->label('Activate Translation')
                                            ->helperText('Enable EN/ID document language switching for this document.')
                                            ->default(false),
                                    ])
                                    ->columns(2),
                                Section::make('Document Content')
                                    ->schema([
                                        Translate::make()
                                            ->exclude(self::translatedFieldPaths(['title', self::RICH_TEXT_STATE, self::MARKDOWN_STATE]))
                                            ->schema(fn (string $locale): array => [
                                                TextInput::make("title.{$locale}")
                                                    ->label('Title')
                                                    ->required(fn (): bool => $locale === config('app.locale', 'en'))
                                                    ->maxLength(255)
                                                    ->columnSpanFull(),
                                                RichEditorHtml::configure(
                                                    RichEditor::make(self::RICH_TEXT_STATE.".{$locale}")
                                                        ->label('Content'),
                                                )
                                                    ->enableToolbarButtons([
                                                        'table',
                                                        'tableAddColumnBefore',
                                                        'tableAddColumnAfter',
                                                        'tableDeleteColumn',
                                                        'tableAddRowBefore',
                                                        'tableAddRowAfter',
                                                        'tableDeleteRow',
                                                        'tableDelete',
                                                        'horizontalRule',
                                                    ])
                                                    ->helperText('Markdown shortcuts work while typing, e.g. "## " for a heading, "- " for a list, **bold**.')
                                                    ->extraAttributes(['style' => 'min-height: 480px'])
                                                    ->visible(fn (Get $get): bool => self::formatFromState($get('content_format')) === ContentFormat::RICH_TEXT)
                                                    ->columnSpanFull(),
                                                MarkdownEditor::make(self::MARKDOWN_STATE.".{$locale}")
                                                    ->label('Content (Markdown)')
                                                    ->minHeight('480px')
                                                    ->visible(fn (Get $get): bool => self::formatFromState($get('content_format')) === ContentFormat::MARKDOWN)
                                                    ->columnSpanFull(),
                                            ])
                                            ->suffixLocaleLabel(),
                                    ]),
                            ]),

                        Tab::make('Access & Notes')
                            ->icon('heroicon-o-lock-closed')
                            ->schema([
                                Section::make('Client Access Override')
                                    ->schema([
                                        TextInput::make('access_username')
                                            ->label('Username')
                                            ->maxLength(255)
                                            ->helperText('Leave blank to use global document credentials.'),
                                        TextInput::make('access_password')
                                            ->label('Password')
                                            ->password()
                                            ->revealable()
                                            ->maxLength(255)
                                            ->helperText('Leave blank to use global document credentials.'),
                                    ])
                                    ->columns(2),
                                Section::make('Internal Notes')
                                    ->schema([
                                        Repeater::make('notes')
                                            ->schema([
                                                TextInput::make('note')
                                                    ->label('Note')
                                                    ->maxLength(500),
                                            ])
                                            ->columns(1)
                                            ->addActionLabel('Add Note'),
                                    ]),
                            ]),
                    ])
                    ->persistTabInQueryString()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Spread the stored `content` into the state key of the editor that matches its format.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fillContentState(array $data): array
    {
        $format = self::formatFromState($data['content_format'] ?? null);
        $content = is_array($data['content'] ?? null) ? $data['content'] : [];
        $translations = [];

        foreach (config('translatable.locales', ['en', 'id']) as $locale) {
            $translations[$locale] = is_string($content[$locale] ?? null) ? $content[$locale] : '';
        }

        $data['content_format'] = $format->value;
        $data[self::RICH_TEXT_STATE] = $format === ContentFormat::RICH_TEXT
            ? array_map(fn (string $value): ?string => $value !== '' ? $value : null, $translations)
            : [];
        $data[self::MARKDOWN_STATE] = $format === ContentFormat::MARKDOWN ? $translations : [];
        unset($data['content']);

        return $data;
    }

    /**
     * Collapse the active editor's state back into the stored `content` field.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function dehydrateContentState(array $data): array
    {
        $format = self::formatFromState($data['content_format'] ?? null);
        $key = $format === ContentFormat::MARKDOWN ? self::MARKDOWN_STATE : self::RICH_TEXT_STATE;
        $state = is_array($data[$key] ?? null) ? $data[$key] : [];
        $content = [];

        foreach (config('translatable.locales', ['en', 'id']) as $locale) {
            $value = is_string($state[$locale] ?? null) ? $state[$locale] : '';
            $content[$locale] = $format === ContentFormat::RICH_TEXT && RichTextHtmlNormalizer::isBlankHtml($value) ? '' : $value;
        }

        $data['content_format'] = $format->value;
        $data['content'] = $content;
        unset($data[self::RICH_TEXT_STATE], $data[self::MARKDOWN_STATE]);

        return $data;
    }

    public static function formatFromState(mixed $state): ContentFormat
    {
        if ($state instanceof ContentFormat) {
            return $state;
        }

        return ContentFormat::tryFrom((string) $state) ?? ContentFormat::RICH_TEXT;
    }

    /**
     * Carry the content across when the editor format changes, converting HTML <-> Markdown.
     */
    protected static function convertEditorState(mixed $old, mixed $state, Get $get, Set $set): void
    {
        $from = self::formatFromState($old);
        $to = self::formatFromState($state);

        if ($from === $to) {
            return;
        }

        $sourceKey = $from === ContentFormat::MARKDOWN ? self::MARKDOWN_STATE : self::RICH_TEXT_STATE;
        $targetKey = $to === ContentFormat::MARKDOWN ? self::MARKDOWN_STATE : self::RICH_TEXT_STATE;

        foreach (config('translatable.locales', ['en', 'id']) as $locale) {
            $value = $get("{$sourceKey}.{$locale}");
            $converted = CustomDocContent::convertTranslations(
                [$locale => is_string($value) ? $value : ''],
                $from,
                $to,
            );

            // The rich editor cannot parse an empty string, so blank content is passed as null.
            $set("{$targetKey}.{$locale}", $converted[$locale] !== '' ? $converted[$locale] : null);
        }
    }

    protected static function generateDocumentNumberPreview(mixed $issueDate): string
    {
        return DocumentNumberGenerator::generate(CustomDoc::DOCUMENT_NUMBER_TYPE, self::resolveIssueDate($issueDate))['document_number'];
    }

    protected static function generateDocumentNumberFromRaw(mixed $raw, mixed $issueDate): string
    {
        $date = self::resolveIssueDate($issueDate);
        $raw = filled($raw) ? (int) $raw : self::generateNextDocumentRaw($date);

        return DocumentNumberGenerator::regenerate(CustomDoc::DOCUMENT_NUMBER_TYPE, $raw, $date);
    }

    protected static function generateSlugPreview(mixed $issueDate): string
    {
        $date = self::resolveIssueDate($issueDate);
        $nextId = ((int) CustomDoc::query()->withTrashed()->max('id')) + 1;
        $raw = self::generateNextDocumentRaw($date);

        return sprintf('%d-%d%d%d', $nextId, $raw, $date->month, $date->year);
    }

    protected static function generateNextDocumentRaw(Carbon $date): int
    {
        $maxRaw = CustomDoc::query()
            ->withTrashed()
            ->where('issue_month', $date->month)
            ->where('issue_year', $date->year)
            ->max('document_number_raw');

        return $maxRaw ? ((int) $maxRaw + 1) : 1;
    }

    protected static function resolveIssueDate(mixed $issueDate): Carbon
    {
        return filled($issueDate) ? Carbon::parse($issueDate) : now();
    }

    protected static function resolveDocumentNumberDate(?CustomDoc $record, mixed $issueDate): Carbon
    {
        if ($record && filled($record->issue_month) && filled($record->issue_year)) {
            return Carbon::create((int) $record->issue_year, (int) $record->issue_month, 1);
        }

        return self::resolveIssueDate($issueDate);
    }

    protected static function canEditDocumentRawNumber(): bool
    {
        return auth()->user()?->hasRole(UserRole::SuperAdmin->value) ?? false;
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    protected static function translatedFieldPaths(array $fields): array
    {
        return collect($fields)
            ->flatMap(fn (string $field): array => collect(config('translatable.locales', ['en', 'id']))
                ->map(fn (string $locale): string => "{$field}.{$locale}")
                ->all())
            ->all();
    }
}
