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

        $query = ServerUserRoute::query()->with(['group', 'user']);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('outbound_tag', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($userQuery) => $userQuery->where('email', 'like', "%{$search}%"))
                    ->orWhereHas('group', fn ($groupQuery) => $groupQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $sortField = (string) $request->input('sort_field', 'id');
        $allowedSortFields = ['id', 'name', 'group_id', 'user_id', 'outbound_tag', 'enabled', 'created_at', 'updated_at'];
        if (!in_array($sortField, $allowedSortFields, true)) {
            $sortField = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortField, $sortOrder);

        $paginator = $query->paginate($pageSize, ['*'], 'page', $current);
        $paginator->getCollection()->transform(function (ServerUserRoute $route) {
            return [
                'id' => $route->id,
                'name' => $route->name,
                'group_id' => (string) $route->group_id,
                'group_name' => $route->group?->name ?? '未知分组',
                'user_id' => (string) $route->user_id,
                'user_email' => $route->user?->email ?? '未知用户',
                'user_tag' => 'user@' . $route->user_id,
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

        $params = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'group_id' => 'required|integer|exists:v2_server_group,id',
            'user_id' => 'required|integer|exists:v2_user,id',
            'outbound_tag' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'enabled' => 'nullable|boolean',
            'description' => 'nullable|string',
        ], [
            'group_id.exists' => '权限组不存在',
            'user_id.exists' => '用户不存在',
            'outbound_tag.regex' => '目标出口 Tag 只能包含小写字母、数字、点、下划线和短横线',
        ]);

        $user = User::find($params['user_id']);
        if (!$user) {
            return $this->fail([422, '用户不存在']);
        }
        if ((int) $user->group_id !== (int) $params['group_id']) {
            return $this->fail([422, '该用户不属于所选权限组']);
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

        $duplicateQuery = ServerUserRoute::query()
            ->where('group_id', $params['group_id'])
            ->where('user_id', $params['user_id']);
        if ($route) {
            $duplicateQuery->where('id', '!=', $route->id);
        }
        if ($duplicateQuery->exists()) {
            return $this->fail([422, '该用户在此权限组已存在用户路由']);
        }

        $data = [
            'name' => $params['name'],
            'group_id' => (int) $params['group_id'],
            'user_id' => (int) $params['user_id'],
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
