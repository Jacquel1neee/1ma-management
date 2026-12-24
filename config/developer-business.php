<?php

return [
    /*
     * These are independent delegation scopes.
     * They are not Spatie role names or automatic Gate permissions.
     *
     * A future business endpoint must explicitly enforce
     * the corresponding scope before reading or writing data.
     */
    'scopes' => [
        'academy.profile.read',
        'academy.settings.read',
        'academy.settings.write',
        'academy.finance.read',
        'academy.finance.write',
        'academy.payroll.read',
        'academy.payroll.write',
    ],

    'maximum_hours' => 168,
];
