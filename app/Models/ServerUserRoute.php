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
        'user_id' => 'integer',
        'enabled' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function toRouteRule(): array
    {
        return [
            'type' => 'field',
            'user' => ['user@' . $this->user_id],
            'outboundTag' => $this->outbound_tag,
            'ruleTag' => 'user-route-' . $this->id,
        ];
    }
}
