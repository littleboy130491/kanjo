<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Api\V1\CustomDocController;
use App\Http\Requests\Api\V1\StoreCustomDocRequest;
use App\Mcp\Support\DocumentApiBridge;
use App\Mcp\Tools\Concerns\AcceptsApiPayload;
use App\Models\CustomDoc;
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

#[Name('create_custom_doc')]
#[Description('Create a published custom doc: a free-form document (letter, memo, statement, notice) with a title and a Markdown or rich text body, numbered DOC/... and shown at /docs/{slug}. Get the template from get_skeleton type=custom_doc and dry-run first.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateCustomDocTool extends Tool
{
    use AcceptsApiPayload;

    public function handle(Request $request): Response|ResponseFactory
    {
        return DocumentApiBridge::run($request, function () use ($request): mixed {
            DocumentApiBridge::authorize($request, 'create', CustomDoc::class);

            return app()->call([app(CustomDocController::class), 'store'], [
                'request' => DocumentApiBridge::form(StoreCustomDocRequest::class, DocumentApiBridge::payload($request)),
            ]);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->payloadSchema($schema, 'Custom doc body in the get_skeleton type=custom_doc shape: company_id, client_id or client, title, content_format (markdown or rich_text), and content.content with mode override or empty.');
    }
}
