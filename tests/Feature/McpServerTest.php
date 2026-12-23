<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mcp\Servers\KanjoServer;
use App\Mcp\Tools\CreateInvoiceFromProposalTool;
use App\Mcp\Tools\CreatePortfolioTool;
use App\Mcp\Tools\CreateProposalTool;
use App\Mcp\Tools\CreateSpkFromProposalTool;
use App\Mcp\Tools\GetRecordTool;
use App\Mcp\Tools\GetSkeletonTool;
use App\Mcp\Tools\ReadGuideTool;
use App\Mcp\Tools\SearchPortfoliosTool;
use App\Mcp\Tools\SearchRecordsTool;
use App\Mcp\Tools\UpdateRecordTool;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Portfolio;
use App\Models\Proposal;
use App\Models\Spk;
use App\Models\User;
use App\Services\DocumentApi\ProposalContentCatalog;
use Awcodes\Curator\Models\Media;
use Database\Seeders\ProposalContentDefaultSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(ProposalContentDefaultSeeder::class);

        $this->editor = User::factory()->create();
        $this->editor->assignRole(Role::findByName(UserRole::Editor->value, 'web'));
        $this->company = $this->makeCompany();

        // MCP documents are authored by the connected user, so the shared API author is not needed.
        config(['document_api.user_id' => null]);
    }

    public function test_unauthenticated_requests_get_an_oauth_challenge(): void
    {
        $this->postJson('/mcp', $this->rpc('tools/list'))
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'));
    }

    public function test_discovery_documents_are_also_served_without_a_dot_path(): void
    {
        $this->getJson('/oauth-discovery/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertExactJson($this->getJson('/.well-known/oauth-protected-resource/mcp')->json());

        $this->getJson('/oauth-discovery/oauth-authorization-server')
            ->assertOk()
            ->assertExactJson($this->getJson('/.well-known/oauth-authorization-server')->json());
    }

    public function test_client_registration_only_accepts_allowed_redirect_domains(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->assertCreated()->assertJsonPath('scope', 'mcp:use');

        $this->postJson('/oauth/register', [
            'client_name' => 'Local MCP client',
            'redirect_uris' => ['http://localhost:6274/oauth/callback'],
        ])->assertCreated();

        $this->postJson('/oauth/register', [
            'client_name' => 'Unknown',
            'redirect_uris' => ['https://evil.example/callback'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_full_oauth_flow_connects_an_mcp_client(): void
    {
        $this->useFreshPassportKeys();
        $this->withoutVite();

        $clientId = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->assertCreated()->json('client_id');

        $verifier = str_repeat('v', 64);
        $authorizeUrl = '/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state-123',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);

        $this->get($authorizeUrl)->assertRedirect(route('filament.admin.auth.login'));

        $consent = $this->actingAs($this->editor)->get($authorizeUrl)
            ->assertOk()
            ->assertSee('Connect Claude to')
            ->assertSee('Authorize');
        preg_match('/name="auth_token" value="([^"]+)"/', $consent->getContent(), $matches);

        $callback = $this->post(route('passport.authorizations.approve'), [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $matches[1],
        ])->assertRedirect();
        parse_str((string) parse_url($callback->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('state-123', $query['state']);

        $accessToken = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'code_verifier' => $verifier,
            'code' => $query['code'],
        ])->assertOk()->json('access_token');

        $this->app['auth']->forgetGuards();

        $this->withToken($accessToken)
            ->postJson('/mcp', $this->rpc('tools/call', [
                'name' => 'search_records',
                'arguments' => ['type' => 'company'],
            ]))
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.data.0.company_name', 'PT Test Agency');
    }

    public function test_consent_screen_blocks_users_without_panel_access(): void
    {
        $this->useFreshPassportKeys();
        $this->withoutVite();

        $clientId = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->json('client_id');

        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
                'response_type' => 'code',
                'scope' => 'mcp:use',
                'code_challenge' => str_repeat('c', 43),
                'code_challenge_method' => 'S256',
            ]))
            ->assertOk()
            ->assertSee('does not have admin panel access')
            ->assertDontSee('>Authorize</button>', false);
    }

    public function test_users_without_panel_access_are_rejected(): void
    {
        Passport::actingAs(User::factory()->create(), ['mcp:use']);

        $this->postJson('/mcp', $this->rpc('tools/list'))->assertForbidden();
    }

    public function test_editor_creates_a_proposal_over_http_as_themselves(): void
    {
        Passport::actingAs($this->editor, ['mcp:use']);

        $tools = $this->postJson('/mcp', $this->rpc('tools/list'))->assertOk()->json('result.tools');
        $this->assertEqualsCanonicalizing([
            'read_guide',
            'search_records',
            'get_record',
            'get_content_defaults',
            'get_skeleton',
            'create_proposal',
            'create_invoice',
            'create_spk',
            'create_custom_doc',
            'create_invoice_from_proposal',
            'create_spk_from_proposal',
            'update_record',
            'search_portfolios',
            'create_portfolio',
            'create_service',
            'delete_service',
        ], array_column($tools, 'name'));

        $response = $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'create_proposal',
            'arguments' => ['payload' => $this->proposalPayload()],
        ]))->assertOk();

        $this->assertFalse($response->json('result.isError'));
        $proposal = Proposal::query()->findOrFail($response->json('result.structuredContent.data.id'));
        $this->assertSame($this->editor->id, $proposal->user_id);
        $this->assertSame('published', $proposal->status->value);
        $this->assertSame('PT Contoh', $proposal->client_company);
        $this->assertStringContainsString('/proposal/', $response->json('result.structuredContent.data.public_url'));
    }

    public function test_dry_run_validates_without_writing(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload(), 'dry_run' => true])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('valid', true)->etc());

        $this->assertSame(0, Proposal::query()->count());
    }

    public function test_api_validation_errors_are_returned_to_the_agent(): void
    {
        $payload = $this->proposalPayload();
        unset($payload['content']['brief']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $payload])
            ->assertHasErrors(['missing_content_fields', 'brief']);

        $this->assertSame(0, Proposal::query()->count());
    }

    public function test_editor_can_look_up_companies_needed_for_creates(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(SearchRecordsTool::class, ['type' => 'company'])
            ->assertHasNoErrors()
            ->assertSee('PT Test Agency');
    }

    public function test_writes_follow_panel_permissions(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'company',
                'id' => $this->company->id,
                'payload' => ['brand_name' => 'Renamed'],
            ])
            ->assertHasErrors(['not allowed to update company']);

        $this->assertSame('Test Brand', $this->company->refresh()->brand_name);
    }

    public function test_invoice_from_proposal_and_lookup(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload()])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateInvoiceFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => []])
            ->assertHasNoErrors();

        $invoice = Invoice::query()->sole();
        $this->assertSame($proposal->id, $invoice->proposal_id);
        $this->assertSame($this->editor->id, $invoice->user_id);

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'proposal', 'id' => $proposal->id])
            ->assertHasNoErrors()
            ->assertSee($invoice->document_number);

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'invoice', 'id' => 999999])
            ->assertHasErrors(['No invoice with id 999999']);
    }

    public function test_update_saves_and_clears_proposal_valid_until(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload()])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['valid_until' => '2031-01-31'],
            ])
            ->assertHasNoErrors();
        $this->assertSame('2031-01-31', $proposal->refresh()->valid_until->toDateString());

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['valid_until' => null],
            ])
            ->assertHasNoErrors();
        $this->assertNull($proposal->refresh()->valid_until);
    }

    public function test_mcp_can_preview_and_override_document_numbers_without_changing_links_or_sequences(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload()])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateInvoiceFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => []])
            ->assertHasNoErrors();
        $invoice = Invoice::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateSpkFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => [
                'content' => [
                    'title' => ['mode' => 'empty'],
                    'party_identification' => ['mode' => 'empty'],
                    'subject' => ['mode' => 'override', 'value' => 'Subject'],
                    'content' => ['mode' => 'override', 'value' => 'Body'],
                    'signature' => ['mode' => 'empty'],
                ],
            ]])
            ->assertHasNoErrors();
        $spk = Spk::query()->sole();

        foreach (['invoice' => $invoice, 'proposal' => $proposal, 'spk' => $spk] as $type => $record) {
            $original = $record->document_number;
            $slug = $record->slug;
            $raw = $record->document_number_raw;
            $number = $original.'-REV';
            $args = ['type' => $type, 'id' => $record->id, 'payload' => ['document_number' => $number]];
            KanjoServer::actingAs($this->editor)->tool(UpdateRecordTool::class, $args + ['dry_run' => true])
                ->assertHasNoErrors()
                ->assertStructuredContent(fn ($json) => $json->where('would_update.fields', ['document_number'])->etc());
            $this->assertSame($original, $record->refresh()->document_number);
            KanjoServer::actingAs($this->editor)->tool(UpdateRecordTool::class, $args)->assertHasNoErrors();
            $this->assertSame($number, $record->refresh()->document_number);
            $this->assertSame($slug, $record->slug);
            $this->assertSame($raw, $record->document_number_raw);
        }
    }

    public function test_get_record_returns_full_document_content_without_credentials(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload()])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateInvoiceFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => []])
            ->assertHasNoErrors();
        $invoice = Invoice::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateSpkFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => [
                'content' => [
                    'title' => ['mode' => 'empty'],
                    'party_identification' => ['mode' => 'empty'],
                    'subject' => ['mode' => 'override', 'value' => 'Subject'],
                    'content' => ['mode' => 'override', 'value' => 'Body'],
                    'signature' => ['mode' => 'empty'],
                ],
            ]])
            ->assertHasNoErrors();
        $spk = Spk::query()->sole();

        $bilingual = ['en' => 'ENGLISH_TEXT', 'id' => 'TEKS_INDONESIA'];
        $edits = [
            'proposal' => [$proposal->id, ['content' => [
                'brief' => ['mode' => 'override', 'value' => $bilingual],
                'add_on' => ['mode' => 'override', 'value' => [
                    'en' => [['name' => 'Hosting', 'description' => 'Yearly', 'price' => '100']],
                    'id' => [['name' => 'Hosting ID', 'description' => 'Tahunan', 'price' => '100']],
                ]],
                'client_logos' => ['mode' => 'override', 'value' => [['url' => 'https://example.test/logo.png']]],
            ]]],
            'invoice' => [$invoice->id, [
                'items' => [
                    'en' => [['title' => 'Website', 'price' => 1000, 'description' => 'Build']],
                    'id' => [['title' => 'Situs', 'price' => 1000, 'description' => 'Bangun']],
                ],
                'content' => ['additional_info' => ['mode' => 'override', 'value' => $bilingual]],
            ]],
            'spk' => [$spk->id, ['content' => ['content' => ['mode' => 'override', 'value' => $bilingual]]]],
        ];

        foreach ($edits as $type => [$id, $payload]) {
            KanjoServer::actingAs($this->editor)
                ->tool(UpdateRecordTool::class, ['type' => $type, 'id' => $id, 'payload' => $payload])
                ->assertHasNoErrors();
        }

        foreach ([$proposal, $invoice, $spk] as $document) {
            $document->forceFill(['access_username' => 'SECRET_USER', 'access_password' => 'SECRET_PASS'])->saveQuietly();
        }

        Passport::actingAs($this->editor, ['mcp:use']);
        $read = fn (string $type, int $id) => $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'get_record',
            'arguments' => ['type' => $type, 'id' => $id],
        ]))->assertOk();

        $proposalResponse = $read('proposal', $proposal->id);
        $data = $proposalResponse->json('result.structuredContent.data');
        $this->assertStringContainsString('ENGLISH_TEXT', $data['content']['brief']['en']);
        $this->assertStringContainsString('TEKS_INDONESIA', $data['content']['brief']['id']);
        $this->assertSame('Hosting ID', $data['content']['add_on']['id'][0]['name']);
        $this->assertSame([['url' => 'https://example.test/logo.png']], $data['content']['client_logos']);
        $this->assertEqualsCanonicalizing(ProposalContentCatalog::fieldKeys(), array_keys($data['content']));

        $invoiceResponse = $read('invoice', $invoice->id);
        $data = $invoiceResponse->json('result.structuredContent.data');
        $this->assertSame('Situs', $data['items']['id'][0]['title']);
        $this->assertStringContainsString('ENGLISH_TEXT', $data['content']['additional_info']['en']);

        $spkResponse = $read('spk', $spk->id);
        $data = $spkResponse->json('result.structuredContent.data');
        $this->assertStringContainsString('TEKS_INDONESIA', $data['content']['content']['id']);
        $this->assertSame('', $data['content']['title']['en']);

        foreach ([$proposalResponse, $invoiceResponse, $spkResponse] as $response) {
            $this->assertStringNotContainsString('SECRET_', $response->getContent());
            $this->assertStringNotContainsString('access_password', $response->getContent());
        }

        $listed = $this->postJson('/mcp', $this->rpc('tools/call', [
            'name' => 'search_records',
            'arguments' => ['type' => 'spk'],
        ]))->assertOk();
        $this->assertStringNotContainsString('TEKS_INDONESIA', $listed->getContent());
    }

    public function test_document_updates_are_saved_through_the_model_and_logged(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, ['payload' => $this->proposalPayload()])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateInvoiceFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => []])
            ->assertHasNoErrors();
        $invoice = Invoice::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateSpkFromProposalTool::class, ['proposal_id' => $proposal->id, 'payload' => [
                'content' => [
                    'title' => ['mode' => 'empty'],
                    'party_identification' => ['mode' => 'empty'],
                    'subject' => ['mode' => 'override', 'value' => 'Subject'],
                    'content' => ['mode' => 'override', 'value' => 'Body'],
                    'signature' => ['mode' => 'empty'],
                ],
            ]])
            ->assertHasNoErrors();
        $spk = Spk::query()->sole();

        $numbers = [$proposal->document_number, $invoice->document_number, $spk->document_number];
        $other = User::factory()->create();
        Proposal::query()->whereKey($proposal->id)->update(['updated_by' => $other->id]);
        Activity::query()->delete();

        $update = fn (string $type, int $id, array $payload) => KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, ['type' => $type, 'id' => $id, 'payload' => $payload])
            ->assertHasNoErrors();

        $update('proposal', $proposal->id, [
            'offer_1_price' => 7777,
            'issue_date' => '2026-11-20',
            'content' => ['brief' => ['mode' => 'override', 'value' => ['en' => 'New EN', 'id' => 'New ID']]],
        ]);
        $update('invoice', $invoice->id, [
            'tax_rate' => 10,
            'payment_status' => 'paid',
            'items' => [['title' => 'Website', 'price' => 1000, 'description' => 'Build']],
        ]);
        $update('spk', $spk->id, [
            'content' => ['content' => ['mode' => 'override', 'value' => ['en' => 'New EN', 'id' => 'New ID']]],
        ]);

        $proposal->refresh();
        $this->assertSame('7777.00', $proposal->offer_1_price);
        $this->assertSame('2026-11-20', $proposal->issue_date->toDateString());
        $this->assertStringContainsString('New ID', $proposal->getTranslation('brief', 'id'));
        $this->assertSame($this->editor->id, $proposal->updated_by);

        $invoice->refresh();
        $this->assertSame('1000.00', $invoice->subtotal);
        $this->assertSame('100.00', $invoice->tax_amount);
        $this->assertSame('1100.00', $invoice->total);
        $this->assertNotNull($invoice->paid_at);

        $spk->refresh();
        $this->assertStringContainsString('New EN', $spk->getTranslation('content', 'en'));
        $this->assertSame($numbers, [$proposal->document_number, $invoice->document_number, $spk->document_number]);

        foreach ([$proposal, $invoice, $spk] as $document) {
            $activity = Activity::query()
                ->where('subject_type', $document::class)
                ->where('subject_id', $document->id)
                ->where('event', 'updated')
                ->sole();

            $this->assertSame($this->editor->id, $activity->causer_id);
            $this->assertNotEmpty($activity->properties['attributes']);
        }

        $this->assertArrayHasKey('offer_1_price', Activity::query()
            ->where('subject_type', Proposal::class)
            ->sole()
            ->properties['attributes']);
    }

    public function test_client_registration_accepts_antigravity_redirect(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Antigravity',
            'redirect_uris' => ['https://antigravity.google/oauth-callback'],
        ])->assertCreated();
    }

    public function test_create_portfolio_uploads_a_base64_image_to_the_media_library(): void
    {
        Storage::fake('public');
        $image = imagecreatetruecolor(60, 80);
        ob_start();
        imagepng($image);
        $png = base64_encode((string) ob_get_clean());

        $arguments = [
            'name' => 'PT Bima Sakti Bahari',
            'url_link' => 'https://bimasaktibahari.co.id',
            'image_base64' => 'data:image/png;base64,'.$png,
            'image_filename' => 'bimasaktibahari.co.id-600x768.png',
        ];

        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, [...$arguments, 'dry_run' => true])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('valid', true)->where('image.width', 60)->where('image.height', 80)->etc());
        $this->assertSame(0, Portfolio::query()->count());
        $this->assertSame(0, Media::query()->count());

        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, $arguments)
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('created', true)
                ->where('portfolio.name', 'PT Bima Sakti Bahari')
                ->where('portfolio.image_source', 'media_library')
                ->etc());

        $portfolio = Portfolio::query()->sole();
        $media = Media::query()->findOrFail($portfolio->image_media_id);
        $this->assertSame('image/png', $media->type);
        $this->assertSame(60, $media->width);
        $this->assertSame('PT Bima Sakti Bahari', $media->alt);
        Storage::disk('public')->assertExists($media->path);

        KanjoServer::actingAs($this->editor)
            ->tool(SearchPortfoliosTool::class, ['q' => 'bimasakti'])
            ->assertHasNoErrors()
            ->assertSee('PT Bima Sakti Bahari');
    }

    public function test_create_portfolio_accepts_an_external_image_url_and_rejects_non_images(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, ['name' => 'Bad', 'image_base64' => base64_encode('not an image')])
            ->assertHasErrors(['must be a PNG']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, ['name' => 'Hosted', 'image_url' => 'https://cdn.example.test/shot.jpg'])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('portfolio.image_source', 'external_url')->etc());

        $this->assertSame('https://cdn.example.test/shot.jpg', Portfolio::query()->sole()->image_url_external);
        $this->assertSame(0, Media::query()->count());
    }

    public function test_create_portfolio_rejects_a_cut_off_image_in_the_dry_run_and_stores_nothing(): void
    {
        Storage::fake('public');
        mt_srand(7);
        $image = imagecreatetruecolor(60, 80);
        for ($x = 0; $x < 60; $x++) {
            for ($y = 0; $y < 80; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagewebp($image, null, 80);
        $webp = (string) ob_get_clean();

        // A cut-off upload keeps its header, so the image type and size still read correctly.
        $cutOff = substr($webp, 0, (int) (strlen($webp) * 0.89));
        $this->assertSame([60, 80], array_slice((array) getimagesizefromstring($cutOff), 0, 2));

        $arguments = [
            'name' => 'Cut-off Upload',
            'url_link' => 'https://cut-off.example.test',
            'image_base64' => base64_encode($cutOff),
        ];

        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, [...$arguments, 'dry_run' => true])
            ->assertHasErrors(['incomplete or corrupt', number_format(strlen($cutOff)).' bytes received']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreatePortfolioTool::class, $arguments)
            ->assertHasErrors(['incomplete or corrupt']);

        $this->assertSame(0, Portfolio::query()->count());
        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_proposal_portfolios_can_be_set_on_create_and_update_and_read_back(): void
    {
        $first = Portfolio::query()->create(['name' => 'First Project']);
        $second = Portfolio::query()->create(['name' => 'Second Project']);
        $deleted = Portfolio::query()->create(['name' => 'Deleted Project']);
        $deleted->delete();

        KanjoServer::actingAs($this->editor)
            ->tool(GetSkeletonTool::class, ['type' => 'proposal'])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('payload.portfolio_ids', [])->etc());

        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, [
                'payload' => [...$this->proposalPayload(), 'portfolio_ids' => [$first->id, 999999]],
                'dry_run' => true,
            ])
            ->assertHasErrors(['portfolio_ids.1']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, [
                'payload' => [...$this->proposalPayload(), 'portfolio_ids' => [$deleted->id]],
                'dry_run' => true,
            ])
            ->assertHasErrors(['portfolio_ids.0']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, [
                'payload' => [...$this->proposalPayload(), 'portfolio_ids' => [$first->id, $second->id]],
                'dry_run' => true,
            ])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('would_create.portfolio_ids', [$first->id, $second->id])->etc());
        $this->assertSame(0, Proposal::query()->count());

        KanjoServer::actingAs($this->editor)
            ->tool(CreateProposalTool::class, [
                'payload' => [...$this->proposalPayload(), 'portfolio_ids' => [$first->id, $second->id]],
            ])
            ->assertHasNoErrors();
        $proposal = Proposal::query()->sole();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $proposal->portfolios()->pluck('portfolios.id')->all());

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'proposal', 'id' => $proposal->id])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('data.portfolio_ids', [$first->id, $second->id])->etc());

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['portfolio_ids' => [999999]],
            ])
            ->assertHasErrors(['portfolio_ids.0']);

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['portfolio_ids' => [$second->id]],
            ])
            ->assertHasNoErrors();
        $this->assertSame([$second->id], $proposal->portfolios()->pluck('portfolios.id')->all());

        // Updating other fields leaves the attached portfolios alone.
        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['offer_name_1' => 'Renamed'],
            ])
            ->assertHasNoErrors();
        $this->assertSame([$second->id], $proposal->portfolios()->pluck('portfolios.id')->all());

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, [
                'type' => 'proposal',
                'id' => $proposal->id,
                'payload' => ['portfolio_ids' => []],
            ])
            ->assertHasNoErrors();
        $this->assertSame(0, $proposal->portfolios()->count());
    }

    public function test_guide_explains_tool_mapping(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(ReadGuideTool::class)
            ->assertSee(['create_invoice_from_proposal', 'Kanjo Document API']);
    }

    private function useFreshPassportKeys(): void
    {
        $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false) {
            $this->markTestSkipped('This PHP build cannot generate RSA keys, so the OAuth flow cannot run.');
        }

        openssl_pkey_export($key, $privateKey);

        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
    }

    /**
     * @return array<string, mixed>
     */
    private function proposalPayload(): array
    {
        $content = [];

        foreach (ProposalContentCatalog::fieldKeys() as $field) {
            $content[$field] = ['mode' => 'default'];
        }

        return [
            'company_id' => $this->company->id,
            'client' => [
                'company' => 'PT Contoh',
                'name' => 'Budi',
                'email' => 'budi@contoh.test',
            ],
            'offer_name_1' => 'Business Package',
            'offer_1_price' => 25000000,
            'offer_1_renewal_price' => 3000000,
            'content' => $content,
        ];
    }

    private function makeCompany(): Company
    {
        return Company::query()->create([
            'company_name' => 'PT Test Agency',
            'brand_name' => 'Test Brand',
            'address' => 'Example City',
            'email_1' => 'hello@example.test',
            'phone_1' => '08123456789',
            'tax_id' => 'NPWP-001',
            'default_currency' => 'IDR',
            'color_primary' => '#111111',
            'color_secondary' => '#222222',
            'footer_text' => ['en' => 'Footer', 'id' => 'Footer'],
            'bank' => [],
            'pic' => [
                ['pic_name' => 'Company PIC Alpha', 'pic_role' => 'Director'],
            ],
        ]);
    }
}
