<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V2\Admin\Server\UserRouteController;
use App\Models\Server;
use App\Models\ServerExit;
use App\Models\ServerGroup;
use App\Models\ServerUserRoute;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServerUserRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
    }

    public function test_model_parses_and_normalizes_comma_separated_user_ids(): void
    {
        $route = new ServerUserRoute(['user_id' => '10, 2,6,2,invalid']);

        $this->assertSame([2, 6, 10], $route->userIds());
    }

    public function test_controller_saves_legacy_single_user_and_multi_user_routes(): void
    {
        $group = $this->makeGroup('Default');
        $users = [
            $this->makeUser('legacy@example.com', $group->id),
            $this->makeUser('multi-a@example.com', $group->id),
            $this->makeUser('multi-b@example.com', $group->id),
        ];
        $this->makeExit('exit-199', $group->id);

        $controller = app(UserRouteController::class);

        $legacyResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Legacy route',
            'group_id' => (string) $group->id,
            'user_id' => $users[0]->id,
            'outbound_tag' => 'exit-199',
            'enabled' => true,
        ]));
        $this->assertSame(200, $legacyResponse->getStatusCode());
        $this->assertDatabaseHas('v2_server_user_route', [
            'name' => 'Legacy route',
            'user_id' => (string) $users[0]->id,
        ]);

        $multiResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Multi route',
            'group_id' => (string) $group->id,
            'user_ids' => [$users[2]->id, $users[1]->id, $users[2]->id],
            'outbound_tag' => 'exit-199',
            'enabled' => true,
        ]));
        $this->assertSame(200, $multiResponse->getStatusCode());

        $expected = implode(',', [$users[1]->id, $users[2]->id]);
        $this->assertDatabaseHas('v2_server_user_route', [
            'name' => 'Multi route',
            'user_id' => $expected,
        ]);
    }

    public function test_controller_rejects_invalid_or_cross_group_users(): void
    {
        $groupA = $this->makeGroup('Group A');
        $groupB = $this->makeGroup('Group B');
        $groupAUser = $this->makeUser('a@example.com', $groupA->id);
        $groupBUser = $this->makeUser('b@example.com', $groupB->id);
        $this->makeExit('exit-a', $groupA->id);

        $controller = app(UserRouteController::class);

        $invalidResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Invalid route',
            'group_id' => (string) $groupA->id,
            'user_ids' => [$groupAUser->id, 'abc'],
            'outbound_tag' => 'exit-a',
        ]));
        $this->assertSame(422, $invalidResponse->getStatusCode());

        $crossGroupResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Cross group route',
            'group_id' => (string) $groupA->id,
            'user_ids' => [$groupAUser->id, $groupBUser->id],
            'outbound_tag' => 'exit-a',
        ]));
        $this->assertSame(422, $crossGroupResponse->getStatusCode());
    }

    public function test_controller_rejects_overlapping_users_in_same_group(): void
    {
        $group = $this->makeGroup('Default');
        $users = [
            $this->makeUser('one@example.com', $group->id),
            $this->makeUser('two@example.com', $group->id),
            $this->makeUser('three@example.com', $group->id),
        ];
        $this->makeExit('exit-199', $group->id);

        $controller = app(UserRouteController::class);
        $firstResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'First route',
            'group_id' => (string) $group->id,
            'user_ids' => [$users[0]->id, $users[1]->id],
            'outbound_tag' => 'exit-199',
        ]));
        $this->assertSame(200, $firstResponse->getStatusCode());

        $overlapResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Overlap route',
            'group_id' => (string) $group->id,
            'user_ids' => [$users[1]->id, $users[2]->id],
            'outbound_tag' => 'exit-199',
        ]));
        $this->assertSame(422, $overlapResponse->getStatusCode());

        $nonOverlapResponse = $controller->save($this->makeRequest('POST', [
            'name' => 'Non-overlap route',
            'group_id' => (string) $group->id,
            'user_ids' => [$users[2]->id],
            'outbound_tag' => 'exit-199',
        ]));
        $this->assertSame(200, $nonOverlapResponse->getStatusCode());
    }

    public function test_fetch_returns_multi_user_fields_and_searches_by_email(): void
    {
        $group = $this->makeGroup('Default');
        $alice = $this->makeUser('alice@example.com', $group->id);
        $bob = $this->makeUser('bob@example.com', $group->id);
        $this->makeExit('exit-199', $group->id);

        ServerUserRoute::create([
            'name' => 'Shared exit',
            'group_id' => $group->id,
            'user_id' => $alice->id . ',' . $bob->id,
            'outbound_tag' => 'exit-199',
            'enabled' => true,
        ]);

        $response = app(UserRouteController::class)->fetch($this->makeRequest('GET', [
            'current' => 1,
            'pageSize' => 20,
            'search' => 'bob@example.com',
        ]));
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(1, $payload['total']);
        $row = $payload['data'][0];
        $this->assertSame($alice->id . ',' . $bob->id, $row['user_id']);
        $this->assertSame([$alice->id, $bob->id], $row['user_ids']);
        $this->assertSame('alice@example.com, bob@example.com', $row['user_email']);
        $this->assertSame(['alice@example.com', 'bob@example.com'], $row['user_emails']);
        $this->assertSame('user@' . $alice->id . ', user@' . $bob->id, $row['user_tag']);
        $this->assertSame(['user@' . $alice->id, 'user@' . $bob->id], $row['user_tags']);
    }

    public function test_node_config_expands_multi_user_routes_and_filters_invalid_users(): void
    {
        $groupA = $this->makeGroup('Group A');
        $groupB = $this->makeGroup('Group B');
        $userA = $this->makeUser('a@example.com', $groupA->id);
        $userB = $this->makeUser('b@example.com', $groupA->id);
        $legacyUser = $this->makeUser('legacy@example.com', $groupA->id);
        $disabledUser = $this->makeUser('disabled@example.com', $groupA->id);
        $movedUser = $this->makeUser('moved@example.com', $groupB->id);

        $server = $this->makeServer([(string) $groupA->id], [
            [
                'type' => 'field',
                'user' => ['user@' . $userA->id, 'user@' . $legacyUser->id],
                'outboundTag' => 'legacy-exit',
            ],
            [
                'type' => 'field',
                'user' => ['user@' . $disabledUser->id],
                'outboundTag' => 'legacy-exit',
            ],
            [
                'type' => 'field',
                'user' => ['user@' . $movedUser->id],
                'outboundTag' => 'legacy-exit',
            ],
        ]);
        $this->makeExit('exit-a', $groupA->id);

        $enabledRoute = ServerUserRoute::create([
            'name' => 'Enabled multi route',
            'group_id' => $groupA->id,
            'user_id' => implode(',', [$userA->id, $userB->id, 999999]),
            'outbound_tag' => 'exit-a',
            'enabled' => true,
        ]);
        ServerUserRoute::create([
            'name' => 'Disabled route',
            'group_id' => $groupA->id,
            'user_id' => (string) $disabledUser->id,
            'outbound_tag' => 'exit-a',
            'enabled' => false,
        ]);
        ServerUserRoute::create([
            'name' => 'Moved user route',
            'group_id' => $groupA->id,
            'user_id' => (string) $movedUser->id,
            'outbound_tag' => 'exit-a',
            'enabled' => true,
        ]);

        $config = ServerService::buildNodeConfig($server);
        $rules = collect($config['custom_routes'] ?? []);

        $enabledRule = $rules->firstWhere('ruleTag', 'user-route-' . $enabledRoute->id);
        $this->assertNotNull($enabledRule);
        $this->assertSame(['user@' . $userA->id, 'user@' . $userB->id], $enabledRule['user']);
        $this->assertSame('exit-a', $enabledRule['outboundTag']);

        $legacyRule = $rules->first(fn ($rule) => ($rule['outboundTag'] ?? null) === 'legacy-exit' && in_array('user@' . $legacyUser->id, $rule['user'] ?? [], true));
        $this->assertNotNull($legacyRule);
        $this->assertSame(['user@' . $legacyUser->id], $legacyRule['user']);

        $this->assertFalse($rules->contains(fn ($rule) => ($rule['outboundTag'] ?? null) === 'legacy-exit' && in_array('user@' . $disabledUser->id, $rule['user'] ?? [], true)));
        $this->assertFalse($rules->contains(fn ($rule) => str_starts_with((string) ($rule['ruleTag'] ?? ''), 'user-route-') && in_array('user@' . $movedUser->id, $rule['user'] ?? [], true)));
        $this->assertCount(1, $rules->filter(fn ($rule) => str_starts_with((string) ($rule['ruleTag'] ?? ''), 'user-route-')));
    }

    private function makeGroup(string $name): ServerGroup
    {
        $group = new ServerGroup();
        $group->name = $name;
        $group->save();

        return $group;
    }

    private function makeUser(string $email, int $groupId): User
    {
        return User::create([
            'email' => $email,
            'password' => 'password',
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'group_id' => $groupId,
        ]);
    }

    private function makeExit(string $tag, int $groupId): ServerExit
    {
        return ServerExit::create([
            'name' => $tag,
            'tag' => $tag,
            'protocol' => 'socks',
            'settings' => ['servers' => [['address' => '127.0.0.1', 'port' => 1080]]],
            'group_id' => $groupId,
            'enabled' => true,
        ]);
    }

    private function makeServer(array $groupIds, array $customRoutes = []): Server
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
            'custom_routes' => $customRoutes,
        ]);
    }

    private function makeRequest(string $method, array $data): Request
    {
        return Request::create('/test', $method, $data);
    }
}
