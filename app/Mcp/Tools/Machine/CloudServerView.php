<?php

namespace App\Mcp\Tools\Machine;

use App\Models\IntegrationOperation;
use App\Models\IntegrationServer;
use App\Support\Integrations\Servers\ServerOperations;

final class CloudServerView
{
    /** @return array<string, mixed> */
    public static function operation(IntegrationOperation $operation): array
    {
        $props = ServerOperations::props($operation);
        $enrolment = IntegrationServer::query()
            ->where('integration_id', $operation->integration_id)
            ->where('server_id', $operation->server_id)
            ->value('daemon_enrolment_id');

        return [
            'operation' => [
                'id' => $props['id'],
                'state' => $props['state'],
                'name' => $props['name'],
                'account' => $props['integrationId'],
                'serverId' => $props['serverId'],
                'steps' => $props['steps'],
                'error' => $props['error'],
                'createdAt' => $props['createdAt'],
                'finishedAt' => $props['finishedAt'],
            ],
            'machineId' => $props['machineId'],
            'enrolmentId' => $enrolment === null ? null : (int) $enrolment,
        ];
    }
}
