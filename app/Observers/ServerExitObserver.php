<?php

namespace App\Observers;

use App\Models\Server;
use App\Models\ServerExit;
use App\Services\NodeSyncService;

class ServerExitObserver
{
    public bool $afterCommit = true;

    public function created(ServerExit $exit): void
    {
        $this->notifyGroup($exit->group_id);
    }

    public function updated(ServerExit $exit): void
    {
        if (!$exit->wasChanged(['tag', 'protocol', 'settings', 'proxy_tag', 'group_id', 'enabled'])) {
            return;
        }

        if ($exit->wasChanged('group_id')) {
            $this->notifyGroup($exit->getOriginal('group_id'));
            $this->notifyGroup($exit->group_id);
            return;
        }

        $this->notifyGroup($exit->group_id);
    }

    public function deleted(ServerExit $exit): void
    {
        $this->notifyGroup($exit->group_id);
    }

    private function notifyGroup($groupId): void
    {
        if (!$groupId) {
            return;
        }

        $servers = Server::whereJsonContains('group_ids', (string) $groupId)->get();
        foreach ($servers as $server) {
            NodeSyncService::notifyConfigUpdated($server->id);
        }
    }
}
