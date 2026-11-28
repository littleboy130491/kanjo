<?php

namespace App\Models;

use App\Enums\ContentFormat;
use App\Enums\DocumentStatus;
use App\Models\Concerns\HasDocumentModelBehavior;
use App\Models\Concerns\HasLocks;
use App\Models\Concerns\LogsModelActivity;
use App\Support\CustomDocContent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\HasTranslations;

/**
 * A free-form document (letter, memo, statement, ...) issued by a company to a client.
 * Numbered DOC/..., public at /docs/{slug}.
 */
class CustomDoc extends Model
{
    use HasDocumentModelBehavior;
    use HasFactory;
    use HasLocks;
    use HasTranslations;
    use LogsModelActivity;
    use SoftDeletes;

    public const DOCUMENT_NUMBER_TYPE = 'DOC';

    public string $documentNumberSuffix = 'NEW';

    protected $fillable = [
        'document_number',
        'slug',
        'document_number_raw',
        'document_number_suffix',
        'document_number_override',
        'issue_month',
        'issue_year',
        'issue_date',
        'client_company',
        'client_pic_name',
        'client_pic_role',
        'client_email',
        'client_phone',
        'client_address',
        'company_name',
        'company_pic_name',
        'company_pic_role',
        'company_address',
        'title',
        'content_format',
        'content',
        'status',
        'activate_translation',
        'access_username',
        'access_password',
        'access_credentials_updated_at',
        'notes',
        'client_id',
        'company_id',
        'user_id',
        'updated_by',
    ];

    protected $translatable = [
        'title',
        'content',
    ];

    protected $attributes = [
        'content_format' => 'rich_text',
    ];

    protected $casts = [
        'document_number_override' => 'boolean',
        'activate_translation' => 'boolean',
        'issue_date' => 'date',
        'access_credentials_updated_at' => 'datetime',
        'status' => DocumentStatus::class,
        'content_format' => ContentFormat::class,
        'notes' => 'array',
    ];

    protected static function documentNumberType(): string
    {
        return self::DOCUMENT_NUMBER_TYPE;
    }

    protected static function resolveDocumentSuffixForCreate(Model $model): ?string
    {
        return self::extractSuffixFromDocumentNumber($model->document_number)
            ?? $model->document_number_suffix
            ?? $model->documentNumberSuffix
            ?? 'NEW';
    }

    protected static function resolveDocumentSuffixForUpdate(Model $model): ?string
    {
        return self::extractSuffixFromDocumentNumber($model->document_number)
            ?? $model->document_number_suffix
            ?? 'NEW';
    }

    protected static function beforeDocumentSaving(Model $model): void
    {
        $model->document_number_suffix = self::extractSuffixFromDocumentNumber($model->document_number)
            ?? $model->document_number_suffix
            ?? 'NEW';
    }

    public function contentFormat(): ContentFormat
    {
        return $this->content_format instanceof ContentFormat
            ? $this->content_format
            : (ContentFormat::tryFrom((string) $this->content_format) ?? ContentFormat::RICH_TEXT);
    }

    /**
     * The document body as HTML in the given locale, whichever format it is stored in.
     */
    public function contentHtml(string $locale): string
    {
        return CustomDocContent::toHtml(
            $this->getTranslation('content', $locale, useFallbackLocale: false),
            $this->contentFormat(),
        );
    }

    public function titleText(string $locale): string
    {
        $title = trim((string) $this->getTranslation('title', $locale, useFallbackLocale: false));

        return $title !== '' ? $title : trim((string) $this->getTranslation('title', config('app.locale', 'en')));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function documentViews(): MorphMany
    {
        return $this->morphMany(DocumentView::class, 'viewable')->latest('viewed_at');
    }

    /**
     * @return array<int, string>
     */
    protected function activityLogExceptAttributes(): array
    {
        return [
            'created_at',
            'updated_at',
            'deleted_at',
            'access_password',
        ];
    }
}
