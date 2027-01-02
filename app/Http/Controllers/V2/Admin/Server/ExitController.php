<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerExit;
use App\Models\ServerRoute;
use App\Models\ServerUserRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ExitController extends Controller
{
    public function fetch(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = min(100, max(1, (int) $request->input('pageSize', 20)));

        $query = ServerExit::query()->with('group');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('tag', 'like', "%{$search}%")
                    ->orWhere('protocol', 'like', "%{$search}%");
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
        $allowedSortFields = ['id', 'name', 'tag', 'protocol', 'group_id', 'enabled', 'created_at', 'updated_at'];
        if (!in_array($sortField, $allowedSortFields, true)) {
            $sortField = 'id';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortField, $sortOrder);

        $paginator = $query->paginate($pageSize, ['*'], 'page', $current);
        $paginator->getCollection()->transform(function (ServerExit $exit) {
            return [
                'id' => $exit->id,
                'name' => $exit->name,
                'tag' => $exit->tag,
                'protocol' => $exit->protocol,
                'settings' => $exit->settings ?? [],
                'proxy_tag' => $exit->proxy_tag,
                'group_id' => $exit->group_id === null ? '' : (string) $exit->group_id,
                'group_name' => $exit->group?->name ?? '未绑定',
                'enabled' => $exit->enabled,
                'description' => $exit->description,
                'created_at' => $this->timestampValue($exit->created_at),
                'updated_at' => $this->timestampValue($exit->updated_at),
            ];
        });

        return $this->paginate($paginator);
    }

    public function save(Request $request)
    {
        $request->merge([
            'group_id' => $request->filled('group_id') ? $request->input('group_id') : null,
            'proxy_tag' => $request->filled('proxy_tag') ? $request->input('proxy_tag') : null,
            'description' => $request->filled('description') ? $request->input('description') : null,
        ]);

        $params = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'tag' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'protocol' => 'required|string|in:' . implode(',', ServerExit::PROTOCOLS),
            'settings' => 'required',
            'proxy_tag' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'group_id' => 'nullable|integer|exists:v2_server_group,id',
            'enabled' => 'nullable|boolean',
            'description' => 'nullable|string',
        ], [
            'tag.regex' => 'Tag 只能包含小写字母、数字、点、下划线和短横线',
            'protocol.in' => '不支持的出口协议',
            'group_id.exists' => '权限组不存在',
        ]);

        $settings = $this->decodeSettings($params['settings']);
        if ($settings === null) {
            return $this->fail([422, '协议配置必须是合法的 JSON 对象']);
        }

        $exit = null;
        if (!empty($params['id'])) {
            $exit = ServerExit::find($params['id']);
            if (!$exit) {
                return $this->fail([404, '出口不存在']);
            }
            if ($params['tag'] !== $exit->tag) {
                return $this->fail([422, 'Tag 创建后不可修改']);
            }
        } elseif (ServerExit::where('tag', $params['tag'])->exists()) {
            return $this->fail([422, 'Tag 已存在']);
        }

        $groupId = array_key_exists('group_id', $params) && $params['group_id'] !== null
            ? (int) $params['group_id']
            : null;
        $proxyTag = $params['proxy_tag'] ?? null;
        $enabled = array_key_exists('enabled', $params) && $params['enabled'] !== null
            ? (bool) $params['enabled']
            : ($exit?->enabled ?? true);

        if ($proxyTag !== null) {
            if ($proxyTag === $params['tag']) {
                return $this->fail([422, '代理链不能引用自身']);
            }

            $target = ServerExit::where('tag', $proxyTag)->first();
            if (!$target) {
                return $this->fail([422, '代理链目标出口不存在']);
            }
            if (!$target->enabled) {
                return $this->fail([422, '代理链目标出口未启用']);
            }
            if ($target->group_id !== $groupId) {
                return $this->fail([422, '代理链目标必须与当前出口属于同一权限组']);
            }
            if ($this->wouldCreateProxyCycle($params['tag'], $proxyTag)) {
                return $this->fail([422, '代理链不能形成循环引用']);
            }
        }

        if ($exit) {
            if ($exit->group_id !== $groupId && $this->isTagReferenced($exit->tag, $exit->id)) {
                return $this->fail([422, '该出口仍被路由、用户路由或代理链引用，无法更换权限组']);
            }
            if ($exit->enabled && !$enabled && $this->isTagReferenced($exit->tag, $exit->id)) {
                return $this->fail([422, '该出口仍被路由、用户路由或代理链引用，无法禁用']);
            }
        }

        $data = [
            'name' => $params['name'],
            'tag' => $params['tag'],
            'protocol' => $params['protocol'],
            'settings' => $settings,
            'proxy_tag' => $proxyTag,
            'group_id' => $groupId,
            'enabled' => $enabled,
            'description' => $params['description'] ?? null,
        ];

        try {
            if ($exit) {
                $exit->update($data);
            } else {
                ServerExit::create($data);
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

        $exit = ServerExit::find($params['id']);
        if (!$exit) {
            return $this->fail([404, '出口不存在']);
        }
        if ($this->isTagReferenced($exit->tag, $exit->id)) {
            return $this->fail([422, '该出口仍被路由、用户路由或代理链引用，无法删除']);
        }

        try {
            $exit->delete();
            return $this->success(true);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }

    private function decodeSettings($settings): ?array
    {
        if (is_string($settings)) {
            $trimmed = trim($settings);
            if ($trimmed === '' || $trimmed[0] !== '{') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return null;
            }
            $settings = $decoded;
        }

        if (!is_array($settings)) {
            return null;
        }
        if (empty($settings) || array_is_list($settings)) {
            return null;
        }

        return $settings;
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

    private function wouldCreateProxyCycle(string $tag, string $targetTag): bool
    {
        $seen = [$tag => true];
        $current = $targetTag;

        while ($current !== null && $current !== '') {
            if (isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $current = ServerExit::where('tag', $current)->value('proxy_tag');
        }

        return false;
    }

    private function isTagReferenced(string $tag, ?int $ignoreExitId = null): bool
    {
        if (ServerRoute::where('action', 'proxy')->where('action_value', $tag)->exists()) {
            return true;
        }

        if (ServerUserRoute::where('outbound_tag', $tag)->exists()) {
            return true;
        }

        $proxyQuery = ServerExit::where('proxy_tag', $tag);
        if ($ignoreExitId !== null) {
            $proxyQuery->where('id', '!=', $ignoreExitId);
        }
        if ($proxyQuery->exists()) {
            return true;
        }

        $servers = Server::query()
            ->where(function ($query) {
                $query->whereNotNull('custom_outbounds')->orWhereNotNull('custom_routes');
            })
            ->get(['id', 'custom_outbounds', 'custom_routes']);

        foreach ($servers as $server) {
            if ($this->containsTag($server->custom_outbounds, $tag)
                || $this->containsTag($server->custom_routes, $tag)) {
                return true;
            }
        }

        return false;
    }

    private function containsTag($value, string $tag): bool
    {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (is_string($key)
                && in_array($key, ['outboundTag', 'outbound', 'target', 'proxy_tag'], true)
                && $item === $tag) {
                return true;
            }
            if (is_array($item) && $this->containsTag($item, $tag)) {
                return true;
            }
        }

        return false;
    }
}
