<?php

return [
    'management_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_GRADING_MANAGEMENT', false),

    'parent_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_GRADING_PARENT', false),

    'workflow_enabled' => env('APP_ENV') === 'local'
        && (bool) env('LOCAL_GRADING_WORKFLOW', false),
];
