<?php

return [
    'session_key' => '1ma.active_organization',
    'default_slug' => '1ma-sungai-long',
    'switching_enabled' => env('APP_ENV') === 'local' && (bool) env('LOCAL_ORGANIZATION_SWITCHING', false),
    'authorization_enabled' => env('APP_ENV') === 'local' && (bool) env('LOCAL_ORGANIZATION_AUTHORIZATION', false),
    'staff_routes_enabled' => env('APP_ENV') === 'local' && (bool) env('LOCAL_ORGANIZATION_STAFF_ROUTES', false),
];
