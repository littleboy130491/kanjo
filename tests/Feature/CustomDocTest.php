<?php

namespace Tests\Feature;

use App\Enums\ContentFormat;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\CustomDocs\Actions\DuplicateCustomDocAction;
use App\Filament\Admin\Resources\CustomDocs\CustomDocResource;
use App\Filament\Admin\Resources\CustomDocs\Pages\CreateCustomDoc;
use App\Filament\Admin\Resources\CustomDocs\Pages\EditCustomDoc;
use App\Filament\Admin\Resources\CustomDocs\Pages\ListCustomDocs;
use App\Http\Middleware\DocumentAccessMiddleware;
use App\Models\Client;
use App\Models\Company;
use App\Models\CustomDoc;
use App\Models\User;
use App\Support\CustomDocContent;
use Carbon\Carbon;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class CustomDocTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_custom_doc_gets_a_doc_number_slug_and_monthly_sequence(): void
    {
        Carbon::setTestNow('2026-11-28');
        $company = $this->makeCompany();

        $first = $this->makeDoc($company);
        $second = $this->makeDoc($company);

        $this->assertSame('DOC/001/XI/26/NEW', $first->document_number);
        $this->assertSame('DOC/002/XI/26/NEW', $second->document_number);
        $this->assertSame($first->id.'-1112026', $first->slug);
    }

    public function test_admin_can_create_a_rich_text_custom_doc_with_a_frozen_client_copy(): void
    {
        Carbon::setTestNow('2026-11-28');
        $this->actingAsAdmin();
        $company = $this->makeCompany();
        $client = Client::query()->create([
            'company' => 'PT Client Asli',
            'name' => 'Budi',
            'email' => 'budi@client.test',
            'phone' => '0811',
            'address' => 'Jl. Client 1',
        ]);

        Livewire::test(CreateCustomDoc::class)
            ->fillForm([
                'company_id' => $company->id,
                'client_id' => $client->id,
                'status' => DocumentStatus::PUBLISHED->value,
                'content_format' => ContentFormat::RICH_TEXT->value,
                'title.en' => 'Statement of Work',
                'title.id' => 'Pernyataan Pekerjaan',
                'content_rich_text.en' => '<h2>Scope</h2><p>Build the site.</p>',
                'content_rich_text.id' => '<h2>Lingkup</h2><p>Membangun situs.</p>',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $doc = CustomDoc::query()->sole();

        $this->assertSame('PT Client Asli', $doc->client_company);
        $this->assertSame('Budi', $doc->client_pic_name);
        $this->assertSame('budi@client.test', $doc->client_email);
        $this->assertSame('PT Test Agency', $doc->company_name);
        $this->assertSame(ContentFormat::RICH_TEXT, $doc->content_format);
        $this->assertSame('Statement of Work', $doc->getTranslation('title', 'en'));
        $this->assertStringContainsString('<h2>Scope</h2>', $doc->getTranslation('content', 'en'));
        $this->assertStringContainsString('Membangun situs.', $doc->getTranslation('content', 'id'));
        $this->assertStringStartsWith('DOC/', $doc->document_number);

        $client->update(['company' => 'PT Renamed']);

        $this->assertSame('PT Client Asli', $doc->refresh()->client_company);
    }

    public function test_admin_can_create_and_edit_a_markdown_custom_doc(): void
    {
        $this->actingAsAdmin();
        $company = $this->makeCompany();

        Livewire::test(CreateCustomDoc::class)
            ->fillForm([
                'company_id' => $company->id,
                'client_company' => 'PT Markdown',
                'client_pic_name' => 'Sari',
                'status' => DocumentStatus::PUBLISHED->value,
                'content_format' => ContentFormat::MARKDOWN->value,
                'title.en' => 'Notes',
                'content_markdown.en' => "## Heading\n\n- one\n- two",
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $doc = CustomDoc::query()->sole();

        $this->assertSame(ContentFormat::MARKDOWN, $doc->content_format);
        $this->assertSame("## Heading\n\n- one\n- two", $doc->getTranslation('content', 'en'));
        $this->assertStringContainsString('<h2>Heading</h2>', $doc->contentHtml('en'));

        Livewire::test(EditCustomDoc::class, ['record' => $doc->getRouteKey()])
            ->assertFormSet([
                'content_format' => ContentFormat::MARKDOWN->value,
                'content_markdown.en' => "## Heading\n\n- one\n- two",
            ])
            ->fillForm(['content_markdown.en' => "## Changed\n\nNew text"])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame("## Changed\n\nNew text", $doc->refresh()->getTranslation('content', 'en'));
        $this->assertTrue(Activity::query()
            ->where('subject_type', CustomDoc::class)
            ->where('subject_id', $doc->id)
            ->where('description', 'updated')
            ->exists());
    }

    public function test_switching_editor_format_converts_content(): void
    {
        $this->actingAsAdmin();
        $doc = $this->makeDoc($this->makeCompany(), [
            'content' => ['en' => '<h2>Scope</h2><p>Some <strong>bold</strong> text.</p>', 'id' => ''],
        ]);

        Livewire::test(EditCustomDoc::class, ['record' => $doc->getRouteKey()])
            ->fillForm(['content_format' => ContentFormat::MARKDOWN->value])
            ->assertFormSet(['content_markdown.en' => "## Scope\n\nSome **bold** text."])
            ->call('save')
            ->assertHasNoFormErrors();

        $doc->refresh();

        $this->assertSame(ContentFormat::MARKDOWN, $doc->content_format);
        $this->assertSame("## Scope\n\nSome **bold** text.", $doc->getTranslation('content', 'en'));

        Livewire::test(EditCustomDoc::class, ['record' => $doc->getRouteKey()])
            ->fillForm(['content_format' => ContentFormat::RICH_TEXT->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $doc->refresh();

        $this->assertSame(ContentFormat::RICH_TEXT, $doc->content_format);
        $this->assertStringContainsString('<h2>Scope</h2>', $doc->getTranslation('content', 'en'));
        $this->assertStringContainsString('<strong>bold</strong>', $doc->getTranslation('content', 'en'));
    }

    public function test_list_page_renders_and_duplicate_creates_a_draft_copy(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin();
        $doc = $this->makeDoc($this->makeCompany());

        Livewire::test(ListCustomDocs::class)
            ->assertCanSeeTableRecords([$doc]);

        $this->get(CustomDocResource::getUrl('edit', ['record' => $doc]))->assertOk();

        $copy = DuplicateCustomDocAction::duplicate($doc);

        $this->assertSame(DocumentStatus::DRAFT, $copy->status);
        $this->assertNotSame($doc->document_number, $copy->document_number);
        $this->assertSame($doc->getTranslation('title', 'en'), $copy->getTranslation('title', 'en'));
    }

    public function test_published_doc_requires_credentials_then_renders_markdown(): void
    {
        $this->withoutVite();
        config([
            'app.global_access_username' => 'client',
            'app.global_access_password' => 'secret',
        ]);
        $doc = $this->makeDoc($this->makeCompany(), [
            'content_format' => ContentFormat::MARKDOWN,
            'content' => ['en' => "## Agreement\n\n| A | B |\n|---|---|\n| 1 | 2 |", 'id' => ''],
        ]);

        $this->get('/docs/'.$doc->slug)
            ->assertOk()
            ->assertSee('Please sign in to view this document.');

        $this->post('/docs/'.$doc->slug.'/auth', ['username' => 'client', 'password' => 'wrong'])
            ->assertSessionHasErrors('credentials');

        $this->post('/docs/'.$doc->slug.'/auth', ['username' => 'client', 'password' => 'secret'])
            ->assertRedirect(route('docs.show', ['slug' => $doc->slug]));

        $this->get('/docs/'.$doc->slug)
            ->assertOk()
            ->assertSee('Letter of Intent')
            ->assertSee('PT Client Snapshot')
            ->assertSee('<h2>Agreement</h2>', false)
            ->assertSee('<table>', false)
            ->assertSee(route('pdf.docs', ['slug' => $doc->slug]), false);

        $this->assertDatabaseHas('document_views', [
            'viewable_type' => CustomDoc::class,
            'viewable_id' => $doc->id,
            'page_type' => 'html',
        ]);
    }

    public function test_pdf_body_may_flow_on_from_the_header_instead_of_starting_a_new_page(): void
    {
        $this->withoutVite();
        $doc = $this->makeDoc($this->makeCompany());

        $html = view('custom-docs.show', [
            'customDoc' => $doc,
            'locale' => 'en',
            'slug' => $doc->slug,
            'pdf' => false,
        ])->render();

        // The shared layout keeps every section on one page, so the body section needs the override below.
        $this->assertStringContainsString('section { break-inside: avoid; }', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*\bdocument-view\b[^"]*\bcustom-doc-document\b/', $html);
        $this->assertMatchesRegularExpression('/<section class="[^"]*\bcustom-doc-content-section\b(?![^"]*avoid-page-break)/', $html);

        $css = (string) file_get_contents(resource_path('css/documents/document-show.css'));
        $printCss = substr($css, (int) strpos($css, '@media print'));

        $this->assertMatchesRegularExpression(
            '/\.document-view\.custom-doc-document \.custom-doc-content-section \{[^}]*break-inside: auto;/',
            $printCss,
        );
        $this->assertMatchesRegularExpression(
            '/\.document-view \.custom-doc-content :is\(h1, h2, h3, h4, h5, h6\) \{[^}]*break-after: avoid;/',
            $printCss,
        );
    }

    public function test_document_number_url_and_session_key_resolve_the_doc(): void
    {
        $this->withoutVite();
        $doc = $this->makeDoc($this->makeCompany());

        $this->withSession([
            DocumentAccessMiddleware::sessionKey('docs', $doc->id) => true,
            DocumentAccessMiddleware::versionKey('docs', $doc->id) => DocumentAccessMiddleware::credentialVersion($doc),
        ])->get('/docs/'.str_replace('/', '-', $doc->document_number))
            ->assertOk()
            ->assertSee('Letter of Intent');
    }

    public function test_draft_doc_is_not_public_but_staff_can_preview_it(): void
    {
        $this->withoutVite();
        $doc = $this->makeDoc($this->makeCompany(), ['status' => DocumentStatus::DRAFT]);

        $this->get('/docs/'.$doc->slug)->assertNotFound();
        $this->get('/docs/missing-slug')->assertNotFound();

        $this->actingAsAdmin();

        $this->get('/docs/'.$doc->slug)
            ->assertOk()
            ->assertSee('has not been published yet', false);
    }

    public function test_translation_switch_uses_the_requested_language_only_when_enabled(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin();
        $doc = $this->makeDoc($this->makeCompany(), [
            'activate_translation' => true,
            'title' => ['en' => 'English Title', 'id' => 'Judul Indonesia'],
            'content' => ['en' => '<p>Hello</p>', 'id' => '<p>Halo</p>'],
        ]);

        $this->get('/docs/'.$doc->slug.'?lang=id')
            ->assertOk()
            ->assertSee('Judul Indonesia')
            ->assertSee('Halo');

        $doc->update(['activate_translation' => false]);
        app()->setLocale('en');

        $this->get('/docs/'.$doc->slug.'?lang=id')
            ->assertOk()
            ->assertSee('English Title')
            ->assertDontSee('Judul Indonesia');
    }

    public function test_content_converter_round_trips_markdown_and_html(): void
    {
        $html = CustomDocContent::markdownToHtml("## Title\n\n**bold**");

        $this->assertStringContainsString('<h2>Title</h2>', $html);
        $this->assertSame("## Title\n\n**bold**", CustomDocContent::htmlToMarkdown($html));
        $this->assertSame('', CustomDocContent::htmlToMarkdown('<p></p>'));
        $this->assertSame('', CustomDocContent::toHtml(null, ContentFormat::MARKDOWN));
    }

    private function actingAsAdmin(): User
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $this->actingAs($admin);

        return $admin;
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
            'pic' => [['pic_name' => 'Henry', 'pic_role' => 'Director']],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeDoc(Company $company, array $attributes = []): CustomDoc
    {
        $user = User::query()->first() ?? User::factory()->create();

        return CustomDoc::query()->create([
            'issue_date' => now()->toDateString(),
            'client_company' => 'PT Client Snapshot',
            'client_pic_name' => 'Rina',
            'company_name' => $company->company_name,
            'company_pic_name' => 'Henry',
            'title' => ['en' => 'Letter of Intent', 'id' => 'Surat Pernyataan'],
            'content_format' => ContentFormat::RICH_TEXT,
            'content' => ['en' => '<p>Body</p>', 'id' => '<p>Isi</p>'],
            'status' => DocumentStatus::PUBLISHED,
            'company_id' => $company->id,
            'user_id' => $user->id,
            ...$attributes,
        ]);
    }
}
