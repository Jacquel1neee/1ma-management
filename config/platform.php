<?php

return [

    'monitoring_enabled' => false,

    'session_key' => '1ma.platform_context',

    'developer_role' => 'developer',

    'technical_permissions' => [
        'platform.health.view',
        'platform.database.view',
        'platform.errors.view',
        'platform.queue.view',
        'platform.scheduler.view',
        'platform.backups.view',
        'platform.security.view',
        'platform.performance.view',
    ],

];
