<?php

namespace Tests\Feature;

use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Mcp\Servers\KanjoServer;
use App\Mcp\Tools\CreateServiceTool;
use App\Mcp\Tools\DeleteServiceTool;
use App\Mcp\Tools\GetRecordTool;
use App\Mcp\Tools\SearchRecordsTool;
use App\Mcp\Tools\UpdateRecordTool;
use App\Models\Client;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class McpServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editor;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        $this->admin = $this->userWithRole(UserRole::SuperAdmin);
        $this->editor = $this->userWithRole(UserRole::Editor);
        $this->client = Client::query()->create(['company' => 'PT Contoh', 'name' => 'Budi']);
        config(['document_api.user_id' => null]);
    }

    public function test_editor_previews_then_creates_a_service(): void
    {
        $payload = [
            'name' => 'Hosting & Domain',
            'domain' => 'https://contoh.co.id',
            'client_id' => $this->client->id,
            'price' => 1500000,
            'start_date' => '2026-12-01',
            'renewal_date' => '2027-12-01',
            'notes' => [['note' => 'Paket Bisnis']],
        ];

        $this->callTool(CreateServiceTool::class, [...$payload, 'dry_run' => true])
            ->assertHasNoErrors()
            ->assertSee(['would_create', 'PT Contoh', '"existing_services_with_same_domain":[]']);
        $this->assertDatabaseCount('services', 0);

        $this->callTool(CreateServiceTool::class, $payload)->assertHasNoErrors()->assertSee('"created":true');

        $service = Service::query()->sole();
        $this->assertSame(
            ['Hosting & Domain', 'https://contoh.co.id', $this->client->id, '1500000.00', 'IDR', ServiceStatus::ON_GOING, '2026-12-01', '2027-12-01', [['note' => 'Paket Bisnis']]],
            [$service->name, $service->domain, $service->client_id, $service->price, $service->currency, $service->status, $service->start_date, $service->renewal_date, $service->notes],
        );
        $this->assertLogged($service, 'created', $this->editor);

        // The same site written differently is reported before a second service is made; a lookalike is not.
        Service::query()->create(['name' => 'Lookalike', 'domain' => 'bukancontoh.co.id']);
        $this->callTool(CreateServiceTool::class, ['name' => 'Lagi', 'domain' => 'www.contoh.co.id/', 'dry_run' => true])
            ->assertHasNoErrors()
            ->assertSee('"name":"Hosting & Domain"')
            ->assertDontSee('Lookalike');
    }

    public function test_create_rejects_invalid_values_and_saves_nothing(): void
    {
        $trashed = Client::query()->create(['company' => 'Lama', 'name' => 'Lama']);
        $trashed->delete();

        foreach ([
            'name' => ['name' => ''],
            'price' => ['price' => -1],
            'status' => ['status' => 'active'],
            'renewal date' => ['renewal_date' => '1 Desember 2027'],
            'start date' => ['start_date' => '2026-02-30'],
            'client id' => ['client_id' => $trashed->id],
            'notes' => ['notes' => ['Teks polos']],
        ] as $field => $bad) {
            $this->callTool(CreateServiceTool::class, ['name' => 'Hosting', ...$bad])->assertHasErrors([$field]);
        }

        $this->assertDatabaseCount('services', 0);
    }

    public function test_service_can_be_found_read_and_updated_with_an_activity_log(): void
    {
        $service = $this->service();
        Activity::query()->delete();

        $this->callTool(SearchRecordsTool::class, ['type' => 'service', 'q' => 'contoh.co.id'])->assertSee('Hosting');
        $this->callTool(GetRecordTool::class, ['type' => 'service', 'id' => $service->id])->assertSee('Catatan awal');

        $this->update($service, ['domain' => null, 'price' => 2000000], dryRun: true)
            ->assertHasNoErrors()
            ->assertSee('"fields":["domain","price"]');
        $this->assertSame('1000000.00', $service->fresh()->price);
        $this->assertSame(0, Activity::query()->count());

        $this->update($service, [
            'price' => 2000000, 'currency' => null, 'status' => 'suspended', 'renewal_date' => '2028-01-31',
            'client_id' => $this->client->id, 'notes' => [['note' => 'Baru']],
        ])->assertHasNoErrors();

        $service->refresh();
        $this->assertSame(
            ['2000000.00', 'IDR', ServiceStatus::SUSPENDED, '2028-01-31', $this->client->id, [['note' => 'Baru']], 'Hosting'],
            [$service->price, $service->currency, $service->status, $service->renewal_date, $service->client_id, $service->notes, $service->name],
        );
        $activity = $this->assertLogged($service, 'updated', $this->editor);
        $this->assertSame('2000000.00', $activity->properties['attributes']['price']);
        $this->assertSame('1000000.00', $activity->properties['old']['price']);

        foreach (['price' => null, 'renewal_date' => 'Februari', 'notes' => ['Teks polos']] as $field => $value) {
            $this->update($service, [$field => $value])->assertHasErrors();
        }
        $this->assertSame('2000000.00', $service->fresh()->price);
    }

    public function test_only_roles_that_may_delete_in_the_panel_can_move_a_service_to_the_trash(): void
    {
        $service = $this->service();

        foreach ([true, false] as $dryRun) {
            $this->callTool(DeleteServiceTool::class, ['id' => $service->id, 'dry_run' => $dryRun])
                ->assertHasErrors(['not allowed to delete service']);
        }
        $this->assertNotSoftDeleted($service);

        $this->callTool(DeleteServiceTool::class, ['id' => $service->id, 'dry_run' => true], $this->admin)
            ->assertHasNoErrors()
            ->assertSee(['would_delete', 'Hosting']);
        $this->assertNotSoftDeleted($service);

        $this->callTool(DeleteServiceTool::class, ['id' => $service->id], $this->admin)
            ->assertHasNoErrors()
            ->assertSee('"deleted":true');
        $this->assertSoftDeleted($service);
        $this->assertLogged($service, 'deleted', $this->admin);

        $this->callTool(DeleteServiceTool::class, ['id' => $service->id], $this->admin)->assertHasErrors(['No service with id']);
        $this->callTool(GetRecordTool::class, ['type' => 'service', 'id' => $service->id], $this->admin)->assertHasErrors();
        $this->assertTrue($service->fresh()->restore());
    }

    public function test_users_without_a_role_cannot_create_and_the_shared_api_gains_no_create_or_delete(): void
    {
        $this->callTool(CreateServiceTool::class, ['name' => 'Hosting'], User::factory()->create())
            ->assertHasErrors(['not allowed to create service']);
        $this->assertDatabaseCount('services', 0);

        $service = $this->service();
        config(['document_api.key' => 'test-key']);
        $this->withHeader('Authorization', 'Bearer test-key')->postJson('/api/v1/services', ['name' => 'X'])->assertStatus(405);
        $this->withHeader('Authorization', 'Bearer test-key')->deleteJson('/api/v1/services/'.$service->id)->assertStatus(405);
    }

    public function test_the_tools_work_over_http_as_the_connected_user(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $rpc = fn (string $method, array $params) => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ])->assertOk();

        $names = array_column($rpc('tools/list', [])->assertJsonMissingPath('result.nextCursor')->json('result.tools'), 'name');
        $this->assertContains('create_service', $names);
        $this->assertContains('delete_service', $names);

        $rpc('tools/call', ['name' => 'create_service', 'arguments' => ['name' => 'Hosting']])->assertJsonPath('result.isError', false);
        $service = Service::query()->sole();
        $this->assertLogged($service, 'created', $this->admin);
        $rpc('tools/call', ['name' => 'delete_service', 'arguments' => ['id' => $service->id]])->assertJsonPath('result.isError', false);
        $this->assertSoftDeleted($service);
    }

    private function callTool(string $tool, array $arguments, ?User $user = null): TestResponse
    {
        return KanjoServer::actingAs($user ?? $this->editor)->tool($tool, $arguments);
    }

    private function update(Service $service, array $payload, bool $dryRun = false): TestResponse
    {
        return $this->callTool(UpdateRecordTool::class, ['type' => 'service', 'id' => $service->id, 'payload' => $payload, 'dry_run' => $dryRun]);
    }

    private function service(): Service
    {
        return Service::query()->create([
            'name' => 'Hosting', 'domain' => 'https://contoh.co.id', 'price' => 1000000, 'currency' => 'IDR',
            'status' => ServiceStatus::ON_GOING, 'notes' => [['note' => 'Catatan awal']],
        ]);
    }

    private function userWithRole(UserRole $role): User
    {
        return User::factory()->create()->assignRole(Role::findByName($role->value, 'web'));
    }

    private function assertLogged(Service $service, string $event, User $causer): Activity
    {
        $activity = Activity::query()->whereMorphedTo('subject', $service)->where('event', $event)->sole();
        $this->assertSame($causer->id, $activity->causer_id);

        return $activity;
    }
}
