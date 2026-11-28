<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\DocumentApiBridge;
use App\Mcp\Tools\Concerns\PresentsPortfolios;
use App\Models\Portfolio;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_portfolios')]
#[Description('List or search portfolio items (past projects shown in proposals), newest first. q matches the project name and link. Use the ids as portfolio_ids on create_proposal or update_record type=proposal.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SearchPortfoliosTool extends Tool
{
    use PresentsPortfolios;

    public function handle(Request $request): Response|ResponseFactory
    {
        return DocumentApiBridge::run($request, function () use ($request): array {
            DocumentApiBridge::authorize($request, 'viewAny', Portfolio::class);

            $validated = $request->validate([
                'q' => ['nullable', 'string', 'max:255'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            ]);
            $q = $validated['q'] ?? null;

            $portfolios = Portfolio::query()
                ->with('image')
                ->when(filled($q), fn ($query) => $query->where(fn ($query) => $query
                    ->where('name', 'like', "%{$q}%")
                    ->orWhere('url_link', 'like', "%{$q}%")))
                ->latest('id')
                ->limit($validated['limit'] ?? 50)
                ->get();

            return ['data' => $portfolios->map(fn (Portfolio $portfolio): array => $this->present($portfolio))->all()];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Search text matched against project name and link.'),
            'limit' => $schema->integer()->description('Max rows, 1-100. Default 50.'),
        ];
    }
}
