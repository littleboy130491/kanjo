<?php

namespace App\Services\DocumentApi;

use App\Enums\ContentFormat;
use App\Enums\DocumentStatus;
use App\Models\Company;
use App\Models\CustomDoc;
use App\Services\DocumentNumberGenerator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomDocCreator
{
    public function __construct(
        private readonly ClientSnapshotResolver $clients,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $dryRun = (bool) ($payload['dry_run'] ?? false);
        $author = DocumentApiAuthor::user();
        $company = $this->company($payload);
        $pic = $this->companyPic($company, $payload);
        $issueDate = filled($payload['issue_date'] ?? null) ? Carbon::parse((string) $payload['issue_date']) : now();
        $format = ContentFormat::tryFrom((string) ($payload['content_format'] ?? '')) ?? ContentFormat::RICH_TEXT;
        $title = CustomDocContentCatalog::title($payload['title'] ?? '');
        $content = CustomDocContentCatalog::content(
            is_array(data_get($payload, 'content.content')) ? data_get($payload, 'content.content') : [],
            $format,
        );
        $warnings = $this->warnings($company, $payload, $title);

        if ($dryRun) {
            $snapshot = $this->clients->resolve($payload, persist: false);

            return [
                'dry_run' => true,
                'valid' => true,
                'would_create' => [
                    'type' => 'custom_doc',
                    'document_number' => DocumentNumberGenerator::preview(CustomDoc::DOCUMENT_NUMBER_TYPE, $issueDate)['document_number'],
                    'client' => [
                        'action' => $snapshot['action'],
                        'company' => $snapshot['client_company'],
                        'name' => $snapshot['client_name'],
                        'client_id' => $snapshot['client_id'],
                    ],
                    'company_pic_name' => $pic['pic_name'],
                    'company_pic_role' => $pic['pic_role'],
                    'content_format' => $format->value,
                ],
                'resolved_content_preview' => [
                    'title' => $title,
                    'content' => $content,
                ],
                'warnings' => $warnings,
            ];
        }

        return DB::transaction(function () use ($payload, $author, $company, $pic, $issueDate, $format, $title, $content): array {
            $snapshot = $this->clients->resolve($payload, persist: true);
            $doc = CustomDoc::query()->create([
                'issue_date' => $issueDate->toDateString(),
                'client_company' => $snapshot['client_company'],
                'client_pic_name' => $snapshot['client_name'],
                'client_pic_role' => $snapshot['client_pic_role'],
                'client_email' => $snapshot['client_email'],
                'client_phone' => $snapshot['client_phone'],
                'client_address' => $snapshot['client_address'],
                'company_name' => (string) $company->company_name,
                'company_pic_name' => $pic['pic_name'],
                'company_pic_role' => $pic['pic_role'],
                'company_address' => $company->address,
                'title' => $title,
                'content_format' => $format,
                'content' => $content,
                'status' => DocumentStatus::PUBLISHED,
                'activate_translation' => (bool) ($payload['activate_translation'] ?? false),
                'client_id' => $snapshot['client_id'],
                'company_id' => $company->id,
                'user_id' => $author->id,
                'updated_by' => $author->id,
                'notes' => [],
            ]);

            return DocumentApiResponse::document($doc->refresh());
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{pic_name: string, pic_role: string}
     */
    private function companyPic(Company $company, array $payload): array
    {
        if (filled($payload['company_pic_name'] ?? null)) {
            return [
                'pic_name' => (string) $payload['company_pic_name'],
                'pic_role' => (string) ($payload['company_pic_role'] ?? ''),
            ];
        }

        $pics = is_array($company->pic) ? $company->pic : [];
        $index = (int) ($payload['company_pic_index'] ?? 0);
        $pic = is_array($pics[$index] ?? null) ? $pics[$index] : (is_array($pics[0] ?? null) ? $pics[0] : []);

        return [
            'pic_name' => (string) ($pic['pic_name'] ?? ''),
            'pic_role' => (string) ($pic['pic_role'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $title
     * @return array<int, string>
     */
    private function warnings(Company $company, array $payload, array $title): array
    {
        $warnings = [];

        if (blank($payload['company_pic_name'] ?? null) && ! is_array($company->pic[0] ?? null)) {
            $warnings[] = 'Company has no PIC records. company_pic_name will be empty.';
        }

        if (blank($title[config('app.locale', 'en')] ?? null)) {
            $warnings[] = 'The title is empty in the default language.';
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function company(array $payload): Company
    {
        $company = Company::query()->find($payload['company_id'] ?? null);

        if (! $company instanceof Company) {
            throw ValidationException::withMessages([
                'company_id' => 'The selected company id is invalid.',
            ]);
        }

        return $company;
    }
}
