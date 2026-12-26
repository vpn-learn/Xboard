<?php

namespace App\Observers;

use App\Models\ServerUserRoute;
use App\Services\NodeSyncService;

class ServerUserRouteObserver
{
    public bool $afterCommit = true;

    public function created(ServerUserRoute $route): void
    {
        $this->notifyGroup($route->group_id);
    }

    public function updated(ServerUserRoute $route): void
    {
        if (!$route->wasChanged(['user_id', 'outbound_tag', 'group_id', 'enabled'])) {
            return;
        }

        if ($route->wasChanged('group_id')) {
            $this->notifyGroup($route->getOriginal('group_id'));
            $this->notifyGroup($route->group_id);
            return;
        }

        $this->notifyGroup($route->group_id);
    }

    public function deleted(ServerUserRoute $route): void
    {
        $this->notifyGroup($route->group_id);
    }

    private function notifyGroup($groupId): void
    {
        if (!$groupId) {
            return;
        }

        NodeSyncService::notifyConfigUpdatedByGroup((int) $groupId);
    }
}
