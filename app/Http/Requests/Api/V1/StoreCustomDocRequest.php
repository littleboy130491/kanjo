<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ContentFormat;
use App\Services\DocumentApi\CustomDocContentCatalog;
use Illuminate\Validation\Rule;

class StoreCustomDocRequest extends DocumentApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dry_run' => ['sometimes', 'boolean'],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'issue_date' => ['nullable', 'date'],
            'title' => ['required'],
            'title.en' => ['nullable', 'string', 'max:255'],
            'title.id' => ['nullable', 'string', 'max:255'],
            'content_format' => ['sometimes', Rule::enum(ContentFormat::class)],
            'company_pic_index' => ['nullable', 'integer', 'min:0'],
            'company_pic_name' => ['nullable', 'string', 'max:255'],
            'company_pic_role' => ['nullable', 'string', 'max:255'],
            'activate_translation' => ['sometimes', 'boolean'],
            ...$this->clientRules(),
            ...$this->contentRules(),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function contentFieldKeys(): array
    {
        return CustomDocContentCatalog::FIELD_KEYS;
    }

    /**
     * @return array<int, string>
     */
    protected function allowedModesFor(string $field): array
    {
        return CustomDocContentCatalog::MODES;
    }

    protected function validationHint(): string
    {
        return 'Fetch GET /api/v1/custom-docs/skeleton. Send title (string or {en, id}) and content.content with mode override or empty.';
    }
}
