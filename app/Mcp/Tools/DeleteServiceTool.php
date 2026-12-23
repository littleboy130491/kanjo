<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\DocumentApiBridge;
use App\Models\Service;
use App\Services\DocumentApi\DocumentCatalog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_service')]
#[Description('Move one service to the Trash. It can be restored in the admin panel (Services > Trash); its invoices are not deleted. Dry-run first, show the user the service name, domain and invoice count, and delete only after they confirm. If the service has simply ended, use update_record with status=terminated instead. Needs a role that may delete services.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteServiceTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        return DocumentApiBridge::run($request, function () use ($request): array {
            $validated = $request->validate([
                'id' => ['required', 'integer', 'min:1'],
                'dry_run' => ['nullable', 'boolean'],
            ]);
            $service = Service::query()->withCount('invoices')->findOrFail((int) $validated['id']);
            DocumentApiBridge::authorize($request, 'delete', $service);

            $summary = [
                ...DocumentCatalog::service($service),
                'client_company' => $service->client?->company,
            ];

            if ($request->boolean('dry_run')) {
                return ['dry_run' => true, 'valid' => true, 'would_delete' => $summary];
            }

            $service->delete();

            return ['deleted' => true, 'restore' => 'Admin panel: Services > Trash.', 'data' => $summary];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Service id from search_records type=service.')->required(),
            'dry_run' => $schema->boolean()
                ->description('true = check and preview only, nothing is deleted. Always dry-run first, then repeat with false.')
                ->default(false),
        ];
    }
}
