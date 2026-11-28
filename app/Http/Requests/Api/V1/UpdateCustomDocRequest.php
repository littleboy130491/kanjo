<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ContentFormat;
use App\Enums\DocumentStatus;
use App\Services\DocumentApi\CustomDocContentCatalog;
use Illuminate\Validation\Rule;

class UpdateCustomDocRequest extends DocumentApiRequest
{
    protected bool $requireAllContentKeys = false;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dry_run' => ['sometimes', 'boolean'],
            'company_id' => ['sometimes', 'integer', 'exists:companies,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'status' => ['sometimes', Rule::enum(DocumentStatus::class)->only(DocumentStatus::invoiceCases())],
            'issue_date' => ['nullable', 'date'],
            'title' => ['sometimes'],
            'title.en' => ['nullable', 'string', 'max:255'],
            'title.id' => ['nullable', 'string', 'max:255'],
            'content_format' => ['sometimes', Rule::enum(ContentFormat::class)],
            'client_company' => ['nullable', 'string', 'max:255'],
            'client_pic_name' => ['nullable', 'string', 'max:255'],
            'client_pic_role' => ['nullable', 'string', 'max:255'],
            'client_email' => ['nullable', 'email', 'max:255'],
            'client_phone' => ['nullable', 'string', 'max:255'],
            'client_address' => ['nullable', 'string'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'company_pic_name' => ['nullable', 'string', 'max:255'],
            'company_pic_role' => ['nullable', 'string', 'max:255'],
            'company_address' => ['nullable', 'string'],
            'activate_translation' => ['sometimes', 'boolean'],
            ...$this->clientRules(required: false),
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
        return 'PATCH /api/v1/custom-docs/{id}. Send only fields to change. content.content is optional; if sent it needs mode override or empty.';
    }
}
