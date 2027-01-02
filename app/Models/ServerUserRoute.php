<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServerUserRoute extends Model
{
    protected $table = 'v2_server_user_route';

    protected $guarded = ['id'];

    protected $casts = [
        'group_id' => 'integer',
        'user_id' => 'string',
        'enabled' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    public function userIds(): array
    {
        $ids = [];
        foreach (explode(',', (string) $this->user_id) as $value) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value)) {
                $ids[] = (int) $value;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    public function toRouteRule(?array $validUserIds = null): array
    {
        $userIds = $validUserIds ?? $this->userIds();

        return [
            'type' => 'field',
            'user' => array_map(fn (int $id) => 'user@' . $id, $userIds),
            'outboundTag' => $this->outbound_tag,
            'ruleTag' => 'user-route-' . $this->id,
        ];
    }
}
