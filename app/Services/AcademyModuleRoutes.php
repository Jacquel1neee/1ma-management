<?php

namespace App\Services;

class AcademyModuleRoutes
{
    public function modulesForRoute(?string $name): array
    {
        if ($name === null || $name === '') {
            return [];
        }

        $exact = [
            'member.dashboard' => ['member_portal'],
            'academy.operations.payroll' => ['payroll'],
            'academy.operations.settle' => ['payroll'],
            'academy.operations.history' => ['attendance'],
            'academy.competitions.history' => ['competitions'],
            'academy.grading.parent' => ['grading', 'member_portal'],
            'academy.grading.apply' => ['grading', 'member_portal'],
            'academy.competitions.parent' => ['competitions', 'member_portal'],
            'academy.competitions.apply' => ['competitions', 'member_portal'],
            'academy.competitions.teams.parent' => [
                'competitions',
                'member_portal',
            ],
            'academy.grading.parent.payment' => [
                'grading',
                'finance',
                'member_portal',
            ],
            'academy.equipment.store.payment' => [
                'equipment',
                'finance',
                'member_portal',
            ],
            'academy.equipment.invoice' => ['equipment', 'finance'],
        ];

        if (array_key_exists($name, $exact)) {
            return $exact[$name];
        }

        $prefixes = [
            'admin.students.' => ['students'],
            'academy.attendance.' => ['attendance'],
            'academy.coaching.' => ['coaching'],
            'academy.teaching.' => ['teaching'],
            'academy.memberships.' => ['membership'],
            'academy.operations.outgoing.' => ['finance'],
            'academy.operations.' => ['coaching'],
            'academy.payments.' => ['finance'],
            'academy.payer.notifications.' => ['member_portal'],
            'academy.payer.' => ['finance', 'member_portal'],
            'academy.grading.parent.' => ['grading', 'member_portal'],
            'academy.grading.' => ['grading'],
            'academy.competitions.payments.' => [
                'competitions',
                'finance',
                'member_portal',
            ],
            'academy.competitions.' => ['competitions'],
            'academy.equipment.store.' => [
                'equipment',
                'member_portal',
            ],
            'academy.equipment.' => ['equipment'],
        ];

        if ($name === 'academy.equipment.store') {
            return ['equipment', 'member_portal'];
        }

        foreach ($prefixes as $prefix => $modules) {
            if (str_starts_with($name, $prefix)) {
                return $modules;
            }
        }

        return [];
    }

    public function allows(
        int $organizationId,
        ?string $routeName
    ): bool {
        $runtime = app(AcademyModuleRuntime::class);

        foreach ($this->modulesForRoute($routeName) as $module) {
            if (! $runtime->enabled($organizationId, $module)) {
                return false;
            }
        }

        return true;
    }
}
