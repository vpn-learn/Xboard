<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V2\Admin\Server\ExitController;
use App\Models\Server;
use App\Models\ServerExit;
use App\Models\ServerGroup;
use App\Models\ServerRoute;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ServerExitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
    }

    public function test_node_config_includes_enabled_exits_for_node_groups(): void
    {
        $groupA = $this->makeGroup('Group A');
        $groupB = $this->makeGroup('Group B');
        $server = $this->makeServer([(string) $groupA->id]);

        $this->makeExit('exit-a', $groupA->id, true);
        $this->makeExit('exit-disabled', $groupA->id, false);
        $this->makeExit('exit-b', $groupB->id, true);
        $this->makeExit('exit-unbound', null, true);

        $config = ServerService::buildNodeConfig($server);

        $this->assertCount(1, $config['custom_outbounds']);
        $this->assertSame('exit-a', $config['custom_outbounds'][0]['tag']);
        $this->assertSame('socks', $config['custom_outbounds'][0]['protocol']);
    }

    public function test_node_config_uses_union_of_groups_and_central_exit_wins_on_same_tag(): void
    {
        $groupA = $this->makeGroup('Group A');
        $groupB = $this->makeGroup('Group B');
        $server = $this->makeServer([(string) $groupA->id, (string) $groupB->id], [
            [
                'tag' => 'exit-a',
                'protocol' => 'http',
                'settings' => ['servers' => [['address' => 'node-local', 'port' => 8080]]],
            ],
        ]);

        $this->makeExit('exit-a', $groupA->id, true, [
            'servers' => [['address' => 'central-a', 'port' => 1080]],
        ]);
        $this->makeExit('exit-b', $groupB->id, true, [
            'servers' => [['address' => 'central-b', 'port' => 1081]],
        ]);

        $config = ServerService::buildNodeConfig($server);
        $outbounds = collect($config['custom_outbounds'])->keyBy('tag');

        $this->assertCount(2, $outbounds);
        $this->assertSame('socks', $outbounds['exit-a']['protocol']);
        $this->assertSame('central-a', $outbounds['exit-a']['settings']['servers'][0]['address']);
        $this->assertSame('central-b', $outbounds['exit-b']['settings']['servers'][0]['address']);
    }

    public function test_controller_creates_and_lists_exit_with_group(): void
    {
        $group = $this->makeGroup('Default');
        $controller = app(ExitController::class);

        $saveResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Exit 199',
            'tag' => 'exit-199',
            'protocol' => 'socks',
            'group_id' => (string) $group->id,
            'settings' => json_encode([
                'servers' => [[
                    'address' => '199.239.49.233',
                    'port' => 6728,
                ]],
            ]),
            'enabled' => true,
        ]));

        $this->assertSame(200, $saveResponse->getStatusCode());
        $this->assertDatabaseHas('v2_server_exit', [
            'tag' => 'exit-199',
            'group_id' => $group->id,
            'protocol' => 'socks',
        ]);

        $fetchResponse = $controller->fetch($this->makeRequest('GET', [
            'current' => 1,
            'pageSize' => 20,
        ]));
        $payload = json_decode($fetchResponse->getContent(), true);

        $this->assertSame(1, $payload['total']);
        $this->assertSame('Exit 199', $payload['data'][0]['name']);
        $this->assertSame('Default', $payload['data'][0]['group_name']);
        $this->assertSame((string) $group->id, $payload['data'][0]['group_id']);
    }

    public function test_controller_rejects_tag_change_and_referenced_delete(): void
    {
        $group = $this->makeGroup('Default');
        $exit = $this->makeExit('exit-199', $group->id, true);
        ServerRoute::create([
            'remarks' => 'route-to-199',
            'match' => ['example.com'],
            'action' => 'proxy',
            'action_value' => 'exit-199',
        ]);

        $controller = app(ExitController::class);

        $updateResponse = $controller->save($this->makeRequest('POST', [
            'id' => $exit->id,
            'name' => 'Exit 199',
            'tag' => 'exit-200',
            'protocol' => 'socks',
            'group_id' => (string) $group->id,
            'settings' => json_encode(['servers' => [['address' => '1.1.1.1', 'port' => 1080]]]),
            'enabled' => true,
        ]));
        $this->assertSame(422, $updateResponse->getStatusCode());

        $deleteResponse = $controller->drop($this->makeRequest('POST', ['id' => $exit->id]));
        $this->assertSame(422, $deleteResponse->getStatusCode());
        $this->assertDatabaseHas('v2_server_exit', ['id' => $exit->id]);

        ServerRoute::query()->delete();
        $deleteResponse = $controller->drop($this->makeRequest('POST', ['id' => $exit->id]));
        $this->assertSame(200, $deleteResponse->getStatusCode());
        $this->assertDatabaseMissing('v2_server_exit', ['id' => $exit->id]);
    }

    public function test_controller_validates_proxy_chain_group_and_cycle(): void
    {
        $groupA = $this->makeGroup('Group A');
        $groupB = $this->makeGroup('Group B');
        $this->makeExit('target-a', $groupA->id, true);

        $controller = app(ExitController::class);

        $wrongGroupResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Chained Exit',
            'tag' => 'chained-a',
            'protocol' => 'socks',
            'group_id' => (string) $groupB->id,
            'proxy_tag' => 'target-a',
            'settings' => json_encode(['servers' => [['address' => '1.1.1.1', 'port' => 1080]]]),
            'enabled' => true,
        ]));
        $this->assertSame(422, $wrongGroupResponse->getStatusCode());

        $validResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Chained Exit',
            'tag' => 'chained-a',
            'protocol' => 'socks',
            'group_id' => (string) $groupA->id,
            'proxy_tag' => 'target-a',
            'settings' => json_encode(['servers' => [['address' => '1.1.1.1', 'port' => 1080]]]),
            'enabled' => true,
        ]));
        $this->assertSame(200, $validResponse->getStatusCode());

        $target = ServerExit::where('tag', 'target-a')->firstOrFail();
        $cycleResponse = $controller->save($this->makeRequest('POST', [
            'id' => $target->id,
            'name' => 'Target A',
            'tag' => 'target-a',
            'protocol' => 'socks',
            'group_id' => (string) $groupA->id,
            'proxy_tag' => 'chained-a',
            'settings' => json_encode(['servers' => [['address' => '1.1.1.1', 'port' => 1080]]]),
            'enabled' => true,
        ]));
        $this->assertSame(422, $cycleResponse->getStatusCode());
    }

    private function makeGroup(string $name): ServerGroup
    {
        $group = new ServerGroup();
        $group->name = $name;
        $group->save();

        return $group;
    }

    private function makeServer(array $groupIds, array $customOutbounds = []): Server
    {
        return Server::create([
            'name' => 'test-node',
            'type' => Server::TYPE_VLESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_ids' => $groupIds,
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [
                'tls' => 0,
                'flow' => null,
                'tls_settings' => [],
                'multiplex' => null,
                'encryption' => ['enabled' => false],
            ],
            'custom_outbounds' => $customOutbounds,
        ]);
    }

    private function makeExit(string $tag, ?int $groupId, bool $enabled, array $settings = []): ServerExit
    {
        return ServerExit::create([
            'name' => $tag,
            'tag' => $tag,
            'protocol' => 'socks',
            'settings' => $settings ?: [
                'servers' => [['address' => '127.0.0.1', 'port' => 1080]],
            ],
            'group_id' => $groupId,
            'enabled' => $enabled,
        ]);
    }

    private function makeRequest(string $method, array $data): Request
    {
        return Request::create('/test', $method, $data);
    }
}
