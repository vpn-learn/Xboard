<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerExit;
use App\Models\ServerGroup;
use App\Models\ServerUserRoute;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class UserRouteController extends Controller
{
    public function fetch(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = min(100, max(1, (int) $request->input('pageSize', 20)));

        $query = ServerUserRoute::query()->with(['group']);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $matchedUserIds = User::query()
                ->where('email', 'like', "%{$search}%")
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $query->where(function ($query) use ($search, $matchedUserIds) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('outbound_tag', 'like', "%{$search}%")
                    ->orWhereHas('group', fn ($groupQuery) => $groupQuery->where('name', 'like', "%{$search}%"));

                if (!empty($matchedUserIds)) {
                    $query->orWhere(function ($userQuery) use ($matchedUserIds) {
                        $first = true;
                        foreach ($matchedUserIds as $userId) {
                            $id = (string) $userId;
                            $method = $first ? 'where' : 'orWhere';
                            $userQuery->{$method}(function ($tokenQuery) use ($id) {
                                $tokenQuery->where('user_id', $id)
                                    ->orWhere('user_id', 'like', $id . ',%')
                                    ->orWhere('user_id', 'like', '%,' . $id)
                                    ->orWhere('user_id', 'like', '%,' . $id . ',%');
                            });
                            $first = false;
                        }
                    });
                }
            });
        }

        $groupFilter = $request->input('group_ids');
        if ($groupFilter === null || $groupFilter === '') {
            $groupFilter = $request->input('group_id');
        }
        if ($groupFilter !== null && $groupFilter !== '') {
            $rawGroupIds = is_array($groupFilter) ? $groupFilter : explode(',', (string) $groupFilter);
            $groupIds = array_values(array_unique(array_filter(
                array_map('intval', $rawGroupIds),
                fn ($id) => $id > 0
            )));
            if (!empty($groupIds)) {
                $query->whereIn('group_id', $groupIds);
            }
        }

        $sortField = (string) $request->input('sort_field', 'id');
        $allowedSortFields = ['id', 'name', 'group_id', 'user_id', 'outbound_tag', 'enabled', 'created_at', 'updated_at'];
        if (!in_array($sortField, $allowedSortFields, true)) {
            $sortField = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortField, $sortOrder);

        $paginator = $query->paginate($pageSize, ['*'], 'page', $current);
        $routes = $paginator->getCollection();
        $allUserIds = $routes
            ->flatMap(fn (ServerUserRoute $route) => $route->userIds())
            ->unique()
            ->values();
        $usersById = User::query()->whereIn('id', $allUserIds)->get()->keyBy('id');

        $routes->transform(function (ServerUserRoute $route) use ($usersById) {
            $userIds = $route->userIds();
            $userEmails = collect($userIds)
                ->map(fn ($id) => $usersById->get($id)?->email)
                ->filter()
                ->values()
                ->all();
            $userTags = array_map(fn (int $id) => 'user@' . $id, $userIds);

            return [
                'id' => $route->id,
                'name' => $route->name,
                'group_id' => (string) $route->group_id,
                'group_name' => $route->group?->name ?? '未知分组',
                'user_id' => (string) $route->user_id,
                'user_ids' => $userIds,
                'user_email' => !empty($userEmails) ? implode(', ', $userEmails) : '未知用户',
                'user_emails' => $userEmails,
                'user_tag' => implode(', ', $userTags),
                'user_tags' => $userTags,
                'outbound_tag' => $route->outbound_tag,
                'enabled' => $route->enabled,
                'description' => $route->description,
                'created_at' => $this->timestampValue($route->created_at),
                'updated_at' => $this->timestampValue($route->updated_at),
            ];
        });

        return $this->paginate($paginator);
    }

    public function options(Request $request)
    {
        $groups = ServerGroup::query()->orderBy('id')->get(['id', 'name']);
        $users = User::query()
            ->whereNotNull('group_id')
            ->orderBy('id')
            ->get(['id', 'email', 'group_id'])
            ->groupBy('group_id');
        $exits = ServerExit::query()
            ->where('enabled', true)
            ->whereNotNull('group_id')
            ->orderBy('id')
            ->get(['id', 'name', 'tag', 'group_id'])
            ->groupBy('group_id');

        $data = $groups->map(function (ServerGroup $group) use ($users, $exits) {
            $groupUsers = ($users->get($group->id) ?? collect())->map(fn (User $user) => [
                'id' => (string) $user->id,
                'email' => $user->email,
                'xray_user' => 'user@' . $user->id,
            ])->values()->all();

            $groupOutbounds = [];
            foreach (($exits->get($group->id) ?? collect()) as $exit) {
                $groupOutbounds[] = [
                    'value' => $exit->tag,
                    'label' => $exit->tag . '（' . $exit->name . '）',
                ];
            }

            return [
                'id' => (string) $group->id,
                'name' => $group->name,
                'users' => $groupUsers,
                'outbounds' => $groupOutbounds,
            ];
        })->values()->all();

        return $this->success([
            'groups' => $data,
        ]);
    }

    public function save(Request $request)
    {
        $request->merge([
            'description' => $request->filled('description') ? $request->input('description') : null,
        ]);

        $rawUserIds = $request->input('user_ids');
        if ($rawUserIds === null) {
            $rawUserIds = $request->input('user_id');
        }

        $parts = is_array($rawUserIds) ? $rawUserIds : explode(',', (string) $rawUserIds);
        $userIds = [];
        $hasInvalidUserId = false;
        foreach ($parts as $part) {
            if (is_int($part)) {
                $value = (string) $part;
            } elseif (is_string($part)) {
                $value = trim($part);
            } else {
                $hasInvalidUserId = true;
                continue;
            }

            if ($value === '' || !ctype_digit($value)) {
                $hasInvalidUserId = true;
                continue;
            }
            $userIds[] = (int) $value;
        }

        if ($hasInvalidUserId || empty($userIds)) {
            return $this->fail([422, '用户 ID 格式不正确']);
        }

        $userIds = array_values(array_unique($userIds));
        sort($userIds, SORT_NUMERIC);
        $normalizedUserId = implode(',', $userIds);

        $request->merge([
            'user_id' => $normalizedUserId,
        ]);

        $params = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'group_id' => 'required|integer|exists:v2_server_group,id',
            'user_id' => ['required', 'string', 'max:255', 'regex:/^\d+(,\d+)*$/'],
            'outbound_tag' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'enabled' => 'nullable|boolean',
            'description' => 'nullable|string',
        ], [
            'group_id.exists' => '权限组不存在',
            'user_id.required' => '请至少选择一个用户',
            'user_id.max' => '用户数量过多',
            'user_id.regex' => '用户 ID 格式不正确',
            'outbound_tag.regex' => '目标出口 Tag 只能包含小写字母、数字、点、下划线和短横线',
        ]);

        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        if ($users->count() !== count($userIds)) {
            return $this->fail([422, '部分用户不存在']);
        }
        if ($users->contains(fn (User $user) => (int) $user->group_id !== (int) $params['group_id'])) {
            return $this->fail([422, '部分用户不属于所选权限组']);
        }

        $outboundTag = $params['outbound_tag'];
        $exitExists = ServerExit::query()
            ->where('tag', $outboundTag)
            ->where('group_id', $params['group_id'])
            ->where('enabled', true)
            ->exists();
        if (!$exitExists) {
            return $this->fail([422, '目标出口不存在、未启用或不属于所选权限组']);
        }

        $route = null;
        if (!empty($params['id'])) {
            $route = ServerUserRoute::find($params['id']);
            if (!$route) {
                return $this->fail([404, '用户路由不存在']);
            }
        }

        $duplicateQuery = ServerUserRoute::query()->where('group_id', $params['group_id']);
        if ($route) {
            $duplicateQuery->where('id', '!=', $route->id);
        }

        $conflictingUserIds = $duplicateQuery
            ->get()
            ->flatMap(fn (ServerUserRoute $existing) => $existing->userIds())
            ->intersect($userIds)
            ->unique()
            ->values();
        if ($conflictingUserIds->isNotEmpty()) {
            return $this->fail([422, '部分用户在此权限组已存在用户路由']);
        }

        $data = [
            'name' => $params['name'],
            'group_id' => (int) $params['group_id'],
            'user_id' => $normalizedUserId,
            'outbound_tag' => $outboundTag,
            'enabled' => array_key_exists('enabled', $params) && $params['enabled'] !== null
                ? (bool) $params['enabled']
                : ($route?->enabled ?? true),
            'description' => $params['description'] ?? null,
        ];

        try {
            if ($route) {
                $route->update($data);
            } else {
                ServerUserRoute::create($data);
            }
            return $this->success(true);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
    }

    public function drop(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
        ]);

        $route = ServerUserRoute::find($params['id']);
        if (!$route) {
            return $this->fail([404, '用户路由不存在']);
        }

        try {
            $route->delete();
            return $this->success(true);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }

    private function timestampValue($value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        return null;
    }
}
