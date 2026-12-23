<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read_guide')]
#[Description('Read the Kanjo operating manual: domain model, field names, content modes, client snapshot rules, and create/update recipes. Call this once per conversation before creating or updating anything.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ReadGuideTool extends Tool
{
    private const PREAMBLE = <<<'MD'
        # Using this manual through MCP

        The manual below was written for the Kanjo REST API. Through this MCP server, use these tools instead of HTTP calls:

        | REST endpoint | MCP tool |
        |---|---|
        | `GET /companies`, `/clients`, `/proposals`, `/invoices`, `/spks`, `/custom-docs`, `/services` | `search_records` with `type` |
        | `GET /{type}/{id}` | `get_record` |
        | `GET /content-defaults/proposal`, `/content-defaults/spk` | `get_content_defaults` |
        | `GET /proposals/skeleton`, `/invoices/skeleton`, `/spks/skeleton`, `/custom-docs/skeleton` | `get_skeleton` |
        | `POST /proposals` | `create_proposal` |
        | `POST /invoices` | `create_invoice` |
        | `POST /spks` | `create_spk` |
        | `POST /custom-docs` | `create_custom_doc` |
        | `POST /proposals/{id}/invoices` | `create_invoice_from_proposal` |
        | `POST /proposals/{id}/spks` | `create_spk_from_proposal` |
        | `PATCH /{type}/{id}` | `update_record` |
        | (MCP only) list portfolio items | `search_portfolios` |
        | (MCP only) add a portfolio item with an image | `create_portfolio` |
        | (MCP only) create a service | `create_service` |
        | (MCP only) move a service to the Trash | `delete_service` |

        - Proposal `portfolio_ids` take ids from `search_portfolios`.
        - The record `type` for `/custom-docs` is `custom_doc` (in `search_records`, `get_record`, `update_record`, `get_skeleton`).
        - Send the JSON request body as `payload`. Pass `dry_run` as its own tool argument.
        - Skip the manual's auth and HTTP sections: you are signed in as a Kanjo user, and documents you create or update are attributed to that user (not `DOCUMENT_API_USER_ID`).
        - The manual says services cannot be created and nothing can be deleted. Through MCP, services can be created and deleted with the tools above; other records still cannot be deleted. Dry-run a delete and get the user's confirmation first.
        - A 4xx in the manual comes back here as a tool error with the same JSON body.

        ---

        MD;

    public function handle(Request $request): Response
    {
        $path = base_path('docs/api/agent-guide.md');

        if (! is_file($path)) {
            return Response::error('The agent guide is not installed on this server.');
        }

        return Response::text(self::PREAMBLE.file_get_contents($path));
    }
}
