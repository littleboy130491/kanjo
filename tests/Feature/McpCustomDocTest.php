<?php

namespace Tests\Feature;

use App\Enums\ContentFormat;
use App\Enums\UserRole;
use App\Mcp\Servers\KanjoServer;
use App\Mcp\Tools\CreateCustomDocTool;
use App\Mcp\Tools\CreateSpkTool;
use App\Mcp\Tools\GetRecordTool;
use App\Mcp\Tools\GetSkeletonTool;
use App\Mcp\Tools\ReadGuideTool;
use App\Mcp\Tools\SearchRecordsTool;
use App\Mcp\Tools\UpdateRecordTool;
use App\Models\Client;
use App\Models\Company;
use App\Models\CustomDoc;
use App\Models\Spk;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SpkContentDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class McpCustomDocTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->editor = User::factory()->create();
        $this->editor->assignRole(Role::findByName(UserRole::Editor->value, 'web'));
        $this->company = Company::query()->create([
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
            'pic' => [['pic_name' => 'Company PIC Alpha', 'pic_role' => 'Director']],
        ]);

        config(['document_api.user_id' => null]);
    }

    public function test_skeleton_dry_run_and_create_a_markdown_custom_doc(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(GetSkeletonTool::class, ['type' => 'custom_doc'])
            ->assertHasNoErrors()
            ->assertSee(['content_format', 'markdown']);

        $payload = $this->payload();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => $payload, 'dry_run' => true])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('valid', true)
                ->where('would_create.document_number', 'DOC/001/'.\App\Services\DocumentNumberGenerator::toRoman(now()->month).'/'.now()->format('y').'/NEW')
                ->etc());

        $this->assertSame(0, CustomDoc::query()->count());

        $response = KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => $payload])
            ->assertHasNoErrors()
            ->assertSee(['/docs/', 'custom_doc']);

        $doc = CustomDoc::query()->sole();

        $this->assertSame($this->editor->id, $doc->user_id);
        $this->assertSame('published', $doc->status->value);
        $this->assertSame(ContentFormat::MARKDOWN, $doc->content_format);
        $this->assertSame("## Hello\n\nBody EN", $doc->getTranslation('content', 'en'));
        $this->assertSame('Surat', $doc->getTranslation('title', 'id'));
        $this->assertSame('PT Contoh', $doc->client_company);
        $this->assertSame('Director', $doc->client_pic_role);
        $this->assertSame('Company PIC Alpha', $doc->company_pic_name);
        $this->assertNotNull($doc->client_id, 'a client record is created from the snapshot');
        unset($response);
    }

    public function test_create_requires_title_and_known_content_modes(): void
    {
        $payload = $this->payload();
        unset($payload['title']);
        $payload['content']['content'] = ['mode' => 'default'];

        KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => $payload])
            ->assertHasErrors(['title']);

        $this->assertSame(0, CustomDoc::query()->count());
    }

    public function test_rich_text_create_converts_markdown_to_html(): void
    {
        $payload = [
            ...$this->payload(),
            'content_format' => 'rich_text',
            'title' => 'Same title',
        ];

        KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => $payload])
            ->assertHasNoErrors();

        $doc = CustomDoc::query()->sole();

        $this->assertSame(ContentFormat::RICH_TEXT, $doc->content_format);
        $this->assertStringContainsString('<h2>Hello</h2>', $doc->getTranslation('content', 'en'));
        $this->assertSame('Same title', $doc->getTranslation('title', 'id'));
    }

    public function test_search_get_and_update_custom_doc_through_record_tools(): void
    {
        $client = Client::query()->create(['company' => 'PT Lookup', 'name' => 'Ana']);

        KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => [
                ...array_diff_key($this->payload(), ['client' => true]),
                'client_id' => $client->id,
                'title' => ['en' => 'Handover Letter', 'id' => 'Surat Serah Terima'],
            ]])
            ->assertHasNoErrors();
        $doc = CustomDoc::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(SearchRecordsTool::class, ['type' => 'custom_doc', 'q' => 'Handover'])
            ->assertHasNoErrors()
            ->assertSee([$doc->document_number, 'PT Lookup']);

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'custom_doc', 'id' => $doc->id])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('data.content.content.en', "## Hello\n\nBody EN")
                ->where('data.content.content.id', 'Isi ID')
                ->where('data.titles.id', 'Surat Serah Terima')
                ->where('data.content_format', 'markdown')
                ->missing('data.access_password')
                ->etc());

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'client', 'id' => $client->id])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('counts.custom_docs', 1)
                ->where('custom_docs.0.id', $doc->id)
                ->etc());

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, ['type' => 'custom_doc', 'id' => $doc->id, 'dry_run' => true, 'payload' => [
                'status' => 'draft',
            ]])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->where('would_update.type', 'custom_doc')->etc());

        $this->assertSame('published', $doc->refresh()->status->value);

        $number = $doc->document_number;

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, ['type' => 'custom_doc', 'id' => $doc->id, 'payload' => [
                'status' => 'draft',
                'title' => 'Updated title',
                'client' => ['company' => 'PT Snapshot Only'],
                'content' => ['content' => ['mode' => 'override', 'value' => ['en' => '# New EN', 'id' => '# Baru ID']]],
            ]])
            ->assertHasNoErrors();

        $doc->refresh();

        $this->assertSame('draft', $doc->status->value);
        $this->assertSame('Updated title', $doc->getTranslation('title', 'id'));
        $this->assertSame('# New EN', $doc->getTranslation('content', 'en'));
        $this->assertSame('PT Snapshot Only', $doc->client_company);
        $this->assertSame('PT Lookup', $client->refresh()->company);
        $this->assertSame($number, $doc->document_number);
        $this->assertTrue(Activity::query()
            ->where('subject_type', CustomDoc::class)
            ->where('subject_id', $doc->id)
            ->where('description', 'updated')
            ->where('causer_id', $this->editor->id)
            ->exists());
    }

    public function test_custom_doc_number_edits_reject_duplicates_and_internal_fields(): void
    {
        foreach ([1, 2] as $i) {
            KanjoServer::actingAs($this->editor)->tool(CreateCustomDocTool::class, ['payload' => $this->payload()])
                ->assertHasNoErrors();
        }
        [$doc, $other] = CustomDoc::query()->orderBy('id')->get();
        $args = ['type' => 'custom_doc', 'id' => $doc->id];
        foreach ([['document_number' => $other->document_number], ['document_number' => '  '],
            ['document_number_raw' => 99], ['document_number_override' => true]] as $invalid) {
            KanjoServer::actingAs($this->editor)->tool(UpdateRecordTool::class, $args + ['payload' => $invalid])
                ->assertHasErrors([array_key_first($invalid)]);
        }
        $args['payload'] = ['document_number' => 'DOC/045/XII/26/REV'];
        KanjoServer::actingAs($this->editor)->tool(UpdateRecordTool::class, $args)->assertHasNoErrors();
        $this->assertSame('DOC/045/XII/26/REV', $doc->refresh()->document_number);
        $this->assertTrue($doc->document_number_override);
        KanjoServer::actingAs($this->editor)->tool(UpdateRecordTool::class, $args)->assertHasNoErrors();
    }

    public function test_changing_only_the_format_converts_the_stored_body(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(CreateCustomDocTool::class, ['payload' => $this->payload()])
            ->assertHasNoErrors();
        $doc = CustomDoc::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, ['type' => 'custom_doc', 'id' => $doc->id, 'payload' => [
                'content_format' => 'rich_text',
            ]])
            ->assertHasNoErrors();

        $doc->refresh();

        $this->assertSame(ContentFormat::RICH_TEXT, $doc->content_format);
        $this->assertStringContainsString('<h2>Hello</h2>', $doc->getTranslation('content', 'en'));
    }

    public function test_standalone_spk_is_creatable_searchable_readable_and_updatable(): void
    {
        $this->seed(SpkContentDefaultSeeder::class);

        KanjoServer::actingAs($this->editor)
            ->tool(GetSkeletonTool::class, ['type' => 'spk'])
            ->assertHasNoErrors();

        KanjoServer::actingAs($this->editor)
            ->tool(CreateSpkTool::class, ['payload' => [
                'company_id' => $this->company->id,
                'client' => ['company' => 'PT SPK Client', 'name' => 'Dewi', 'pic_role' => 'Owner'],
                'content' => [
                    'title' => ['mode' => 'default'],
                    'party_identification' => ['mode' => 'default'],
                    'subject' => ['mode' => 'override', 'value' => 'Website Build'],
                    'content' => ['mode' => 'override', 'value' => '## Scope'],
                    'signature' => ['mode' => 'empty'],
                ],
            ]])
            ->assertHasNoErrors()
            ->assertSee('/spk/');
        $spk = Spk::query()->sole();

        KanjoServer::actingAs($this->editor)
            ->tool(SearchRecordsTool::class, ['type' => 'spk', 'q' => 'SPK Client'])
            ->assertHasNoErrors()
            ->assertSee($spk->document_number);

        KanjoServer::actingAs($this->editor)
            ->tool(GetRecordTool::class, ['type' => 'spk', 'id' => $spk->id])
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('data.client_pic_role', 'Owner')
                ->where('data.content.subject.en', 'Website Build')
                ->etc());

        KanjoServer::actingAs($this->editor)
            ->tool(UpdateRecordTool::class, ['type' => 'spk', 'id' => $spk->id, 'payload' => [
                'content' => ['subject' => ['mode' => 'override', 'value' => ['en' => 'New subject', 'id' => 'Subjek baru']]],
            ]])
            ->assertHasNoErrors();

        $this->assertSame('Subjek baru', $spk->refresh()->getTranslation('subject', 'id'));
    }

    public function test_guide_lists_custom_doc_tools(): void
    {
        KanjoServer::actingAs($this->editor)
            ->tool(ReadGuideTool::class)
            ->assertSee(['create_custom_doc', '/custom-docs', 'custom_doc']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'company_id' => $this->company->id,
            'client' => [
                'company' => 'PT Contoh',
                'name' => 'Budi',
                'email' => 'budi@contoh.test',
                'pic_role' => 'Director',
            ],
            'title' => ['en' => 'Letter', 'id' => 'Surat'],
            'content_format' => 'markdown',
            'content' => [
                'content' => ['mode' => 'override', 'value' => ['en' => "## Hello\n\nBody EN", 'id' => 'Isi ID']],
            ],
        ];
    }
}
