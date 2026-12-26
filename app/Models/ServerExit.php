<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServerExit extends Model
{
    public const PROTOCOLS = [
        'socks',
        'http',
        'shadowsocks',
        'vmess',
        'vless',
        'trojan',
        'wireguard',
    ];

    protected $table = 'v2_server_exit';

    protected $guarded = ['id'];

    protected $casts = [
        'settings' => 'array',
        'group_id' => 'integer',
        'enabled' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    public function toOutbound(): array
    {
        $outbound = [
            'tag' => $this->tag,
            'protocol' => $this->protocol,
            'settings' => $this->settings ?? [],
        ];

        if (!empty($this->proxy_tag)) {
            $outbound['proxy_tag'] = $this->proxy_tag;
        }

        return $outbound;
    }
}
