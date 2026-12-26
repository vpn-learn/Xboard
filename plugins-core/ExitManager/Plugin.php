<?php

namespace Plugin\ExitManager;

use App\Models\ServerGroup;
use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->filter('plugin.admin_crud.schema', function ($schema, $pluginCode) {
            if ($pluginCode !== $this->getPluginCode() || !is_array($schema)) {
                return $schema;
            }

            if (!isset($schema['exits']['form']['group_id'])) {
                return $schema;
            }

            $options = [
                ['value' => '', 'label' => '未绑定（不下发）'],
            ];

            foreach (ServerGroup::query()->orderBy('id')->get(['id', 'name']) as $group) {
                $options[] = [
                    'value' => (string) $group->id,
                    'label' => $group->name,
                ];
            }

            $schema['exits']['form']['group_id']['options'] = $options;

            return $schema;
        });
    }
}
