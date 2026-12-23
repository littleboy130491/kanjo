<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateCustomDocTool;
use App\Mcp\Tools\CreateInvoiceFromProposalTool;
use App\Mcp\Tools\CreateInvoiceTool;
use App\Mcp\Tools\CreatePortfolioTool;
use App\Mcp\Tools\CreateProposalTool;
use App\Mcp\Tools\CreateServiceTool;
use App\Mcp\Tools\CreateSpkFromProposalTool;
use App\Mcp\Tools\CreateSpkTool;
use App\Mcp\Tools\DeleteServiceTool;
use App\Mcp\Tools\GetContentDefaultsTool;
use App\Mcp\Tools\GetRecordTool;
use App\Mcp\Tools\GetSkeletonTool;
use App\Mcp\Tools\ReadGuideTool;
use App\Mcp\Tools\SearchPortfoliosTool;
use App\Mcp\Tools\SearchRecordsTool;
use App\Mcp\Tools\UpdateRecordTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Kanjo')]
#[Version('1.0.0')]
#[Instructions(<<<'TXT'
    Kanjo is a web design agency's quotation and invoicing system. It issues proposals (quotations, numbered QUO/...), invoices (INV/...), SPKs (work orders, SPK/...), and custom docs (free-form letters and notices, DOC/...) from several issuing companies (brands) to clients.

    Before creating or updating anything, call read_guide once and follow it.

    Rules:
    - Never invent ids. Get company, client, proposal, invoice, service, SPK, and custom doc ids from search_records or get_record.
    - To create a document: get_skeleton, fill in every field, call the create tool with dry_run=true, fix any errors, then call it again with dry_run=false.
    - Created documents are published immediately and attributed to the signed-in Kanjo user. Give the user the public_url and pdf_url from the response.
    - To edit a document's content: get_record, change the current text, and send it back with mode=override in every language. An override replaces the whole field, and a language left out is blanked.
    - Documents store a frozen copy of the client's details. Editing a client does not change existing documents.
    - Portfolio items (past projects shown in proposals) use search_portfolios and create_portfolio. Send a local screenshot as image_base64 with image_filename; dry-run first. Attach them to a proposal with portfolio_ids on create_proposal or update_record.
    - Services (hosting, domains, maintenance) use create_service, update_record type=service, and delete_service. Dry-run first. Delete only after the user confirms; it moves the service to the Trash.
    - Nothing except services can be deleted through this server.
    TXT)]
class KanjoServer extends Server
{
    /** One page for every tool: some MCP clients do not ask for the next page. */
    public int $defaultPaginationLength = 50;

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        ReadGuideTool::class,
        SearchRecordsTool::class,
        GetRecordTool::class,
        GetContentDefaultsTool::class,
        GetSkeletonTool::class,
        CreateProposalTool::class,
        CreateInvoiceTool::class,
        CreateSpkTool::class,
        CreateCustomDocTool::class,
        CreateInvoiceFromProposalTool::class,
        CreateSpkFromProposalTool::class,
        UpdateRecordTool::class,
        SearchPortfoliosTool::class,
        CreatePortfolioTool::class,
        CreateServiceTool::class,
        DeleteServiceTool::class,
    ];
}
