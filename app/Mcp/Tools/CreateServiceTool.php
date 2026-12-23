<?php

namespace App\Mcp\Tools;

use App\Enums\ServiceStatus;
use App\Mcp\Support\DocumentApiBridge;
use App\Models\Client;
use App\Models\Service;
use App\Services\DocumentApi\DocumentCatalog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_service')]
#[Description('Create a service: a recurring item such as hosting, a domain or maintenance, with its renewal date and price. Get client_id from search_records type=client. Dry-run first: it also lists existing services with the same domain, so you do not add a duplicate. To link an invoice to the service, use update_record type=invoice with service_id.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateServiceTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        return DocumentApiBridge::run($request, function () use ($request): array {
            DocumentApiBridge::authorize($request, 'create', Service::class);

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'domain' => ['nullable', 'string', 'max:255'],
                'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->withoutTrashed()],
                'price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
                'currency' => ['nullable', 'string', 'max:8'],
                'status' => ['nullable', Rule::enum(ServiceStatus::class)],
                'start_date' => ['nullable', 'date_format:Y-m-d'],
                'renewal_date' => ['nullable', 'date_format:Y-m-d'],
                'notes' => ['nullable', 'list'],
                'notes.*' => ['array:note'],
                'notes.*.note' => ['required', 'string', 'max:500'],
                'dry_run' => ['nullable', 'boolean'],
            ]);

            $attributes = [
                'name' => $validated['name'],
                'domain' => $validated['domain'] ?? null,
                'client_id' => $validated['client_id'] ?? null,
                'price' => $validated['price'] ?? 0,
                'currency' => ($validated['currency'] ?? null) ?: 'IDR',
                'status' => ($validated['status'] ?? null) ?: ServiceStatus::ON_GOING->value,
                'start_date' => $validated['start_date'] ?? null,
                'renewal_date' => $validated['renewal_date'] ?? null,
                'notes' => $validated['notes'] ?? [],
            ];

            if ($request->boolean('dry_run')) {
                return [
                    'dry_run' => true,
                    'valid' => true,
                    'would_create' => [
                        'type' => 'service',
                        ...$attributes,
                        'client_company' => Client::query()->find($attributes['client_id'])?->company,
                    ],
                    'existing_services_with_same_domain' => $this->sameDomain($attributes['domain']),
                ];
            }

            $service = Service::query()->create($attributes);

            return ['created' => true, 'data' => DocumentCatalog::service($service->refresh())];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sameDomain(?string $domain): array
    {
        $host = $this->host($domain);

        if ($host === '') {
            return [];
        }

        return Service::query()
            ->where('domain', 'like', '%'.$host.'%')
            ->get()
            ->filter(fn (Service $service): bool => $this->host($service->domain) === $host)
            ->map(fn (Service $service): array => DocumentCatalog::service($service))
            ->values()
            ->all();
    }

    /** "https://www.Example.com/page" and "example.com" are the same site. */
    private function host(?string $domain): string
    {
        return (string) preg_replace('~^(?:https?://)?(?:www\.)?([^/?#]*).*$~s', '$1', strtolower(trim((string) $domain)));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Service name, e.g. "Hosting & Domain".')->required(),
            'domain' => $schema->string()->description('Website URL, e.g. https://example.com.'),
            'client_id' => $schema->integer()->description('Client id from search_records type=client.'),
            'price' => $schema->number()->description('Renewal price. Default 0.'),
            'currency' => $schema->string()->description('Default IDR.'),
            'status' => $schema->string()->enum(array_column(ServiceStatus::cases(), 'value'))->description('Default on-going.'),
            'start_date' => $schema->string()->description('YYYY-MM-DD.'),
            'renewal_date' => $schema->string()->description('Next renewal, YYYY-MM-DD.'),
            'notes' => $schema->array()
                ->items($schema->object(['note' => $schema->string()->required()]))
                ->description('Internal notes, e.g. [{"note": "Business plan"}].'),
            'dry_run' => $schema->boolean()
                ->description('true = validate and preview only, nothing is saved. Always dry-run first, then repeat with false.')
                ->default(false),
        ];
    }
}
