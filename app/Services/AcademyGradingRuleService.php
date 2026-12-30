<?php

namespace App\Services;

use App\Models\AcademyGradingEvent;
use App\Models\AcademyGradingRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademyGradingRuleService
{
    public function __construct(
        private AcademyGradingAuthorization $authorization,
        private AuditLogService $audit,
    ) {}

    public function create(
        Request $request,
        int $organizationId,
        int $eventId,
        array $input
    ): AcademyGradingRule {
        return $this->authorization->manageFinancialRules(
            $request,
            $organizationId,
            function ($organization, $actor) use ($eventId, $input, $request) {
                $event = AcademyGradingEvent::query()
                    ->forOrganization((int) $organization->id)
                    ->whereKey($eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $event->status === 'draft',
                    409,
                    'Published examination rules are locked.'
                );

                $data = $this->validateRule($input);

                $duplicate = AcademyGradingRule::query()
                    ->forOrganization((int) $organization->id)
                    ->where('grading_event_id', $event->id)
                    ->where('from_belt_rank', $data['from_belt_rank'])
                    ->where('from_dan', $data['from_dan'])
                    ->where('to_belt_rank', $data['to_belt_rank'])
                    ->where('to_dan', $data['to_dan'])
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'to_belt_rank' => 'This grading transition already exists.',
                    ]);
                }

                $rule = new AcademyGradingRule;

                $rule->forceFill(array_merge($data, [
                    'organization_id' => $organization->id,
                    'grading_event_id' => $event->id,
                ]));

                $rule->saveOrFail();

                $this->audit->record(
                    module: 'grading',
                    action: 'rule_created',
                    actor: $actor,
                    subject: $rule,
                    oldValues: [],
                    newValues: [
                        'grading_event_id' => $rule->grading_event_id,
                        'grading_rule_id' => $rule->getKey(),
                        'from_belt_rank' => $rule->from_belt_rank,
                        'from_dan' => $rule->from_dan,
                        'to_belt_rank' => $rule->to_belt_rank,
                        'to_dan' => $rule->to_dan,
                        'minimum_attendance' => $rule->minimum_attendance,
                        'attendance_lookback_days' => $rule->attendance_lookback_days,
                        'fee_minor' => $rule->fee_minor,
                        'currency' => $rule->currency,
                    ],
                    request: $request,
                    organizationId: (int) $organization->getKey(),
                );

                return $rule;
            }
        );
    }

    public function validateRule(array $input): array
    {
        $belts = array_keys(config('academy.belts', []));

        $data = Validator::make($input, [
            'from_belt_rank' => [
                'required',
                Rule::in($belts),
            ],
            'to_belt_rank' => [
                'required',
                Rule::in($belts),
            ],
            'from_dan' => [
                'required',
                'integer',
                'min:0',
                'max:10',
            ],
            'to_dan' => [
                'required',
                'integer',
                'min:0',
                'max:10',
            ],
            'minimum_attendance' => [
                'nullable',
                'integer',
                'min:0',
                'max:100000',
            ],
            'attendance_lookback_days' => [
                'nullable',
                'integer',
                'min:1',
                'max:36500',
            ],
            'fee_minor' => [
                'required',
                'integer',
                'min:0',
                'max:999999999',
            ],
            'currency' => [
                'required',
                Rule::in(['MYR']),
            ],
        ])->validate();

        $fromDan = (int) $data['from_dan'];
        $toDan = (int) $data['to_dan'];

        foreach ([
            'from' => $fromDan,
            'to' => $toDan,
        ] as $side => $dan) {
            $belt = $data[$side.'_belt_rank'];

            if (
                ($belt !== 'black' && $dan !== 0)
                || ($belt === 'black' && $dan < 1)
            ) {
                throw ValidationException::withMessages([
                    $side.'_dan' => 'Dan is only applicable to black belts.',
                ]);
            }
        }

        $fromIndex = array_search(
            $data['from_belt_rank'],
            $belts,
            true
        );

        $toIndex = array_search(
            $data['to_belt_rank'],
            $belts,
            true
        );

        if (
            $toIndex < $fromIndex
            || (
                $toIndex === $fromIndex
                && $toDan <= $fromDan
            )
        ) {
            throw ValidationException::withMessages([
                'to_belt_rank' => 'A grading rule must represent a promotion.',
            ]);
        }

        $minimum = isset($data['minimum_attendance'])
            ? (int) $data['minimum_attendance']
            : null;

        $lookback = isset($data['attendance_lookback_days'])
            ? (int) $data['attendance_lookback_days']
            : null;

        if ($minimum > 0 && $lookback === null) {
            throw ValidationException::withMessages([
                'attendance_lookback_days' => 'An attendance period is required.',
            ]);
        }

        if (($minimum === null || $minimum === 0)
            && $lookback !== null) {
            throw ValidationException::withMessages([
                'attendance_lookback_days' => 'An attendance period requires a positive minimum.',
            ]);
        }

        return [
            'from_belt_rank' => $data['from_belt_rank'],
            'from_dan' => $fromDan,
            'to_belt_rank' => $data['to_belt_rank'],
            'to_dan' => $toDan,
            'minimum_attendance' => $minimum,
            'attendance_lookback_days' => $lookback,
            'fee_minor' => (int) $data['fee_minor'],
            'currency' => $data['currency'],
        ];
    }
}
