<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AuditLogService
{
    public function record(
        string $module,
        string $action,
        ?User $actor = null,
        ?Model $subject = null,
        array $oldValues = [],
        array $newValues = [],
        ?Request $request = null,
        ?int $organizationId = null
    ): AuditLog {

        $configuration = config('audit.modules', []);

        if (! array_key_exists($module, $configuration)) {
            throw new InvalidArgumentException(
                'Unsupported audit module.'
            );
        }

        $moduleConfig = $configuration[$module];

        if (! in_array(
            $action,
            $moduleConfig['actions'],
            true
        )) {
            throw new InvalidArgumentException(
                'Unsupported audit action.'
            );
        }

        $allowedFields = $moduleConfig['fields'];

        if (config('organization.authorization_enabled', false)) {
            $contextId = $request?->attributes->get('organization_id');

            if ($request !== null && $actor !== null) {
                if (
                    ! is_int($contextId)
                    || $request->user()?->getKey() !== $actor->getKey()
                    || app(OrganizationStaffAuthorization::class)
                        ->organizationId($actor) !== $contextId
                ) {
                    throw new InvalidArgumentException(
                        'Missing or invalid organization audit context.'
                    );
                }

                if ($organizationId !== null && $organizationId !== $contextId) {
                    throw new InvalidArgumentException(
                        'Organization audit context mismatch.'
                    );
                }

                $organizationId = $contextId;
            }
        } elseif ($organizationId === null) {
            $organizationId = Organization::query()
                ->where('slug', config('organization.default_slug'))
                ->value('id');
        }

        if (
            $organizationId !== null
            && ! Organization::query()
                ->whereKey($organizationId)
                ->exists()
        ) {
            throw new InvalidArgumentException(
                'Invalid audit organization.'
            );
        }

        $log = new AuditLog;

        $log->forceFill([
            'organization_id' => $organizationId,
            'actor_id' => $actor?->getKey(),

            'actor_name' => $actor
                ? Str::limit($actor->name, 255, '')
                : null,

            'module' => $module,

            'action' => $action,

            'subject_type' => $subject?->getMorphClass(),

            'subject_id' => $subject?->getKey(),

            'subject_label' => $subject instanceof User
                ? Str::limit($subject->name, 255, '')
                : null,

            'old_values' => $this->sanitize(
                $oldValues,
                $allowedFields
            ),

            'new_values' => $this->sanitize(
                $newValues,
                $allowedFields
            ),

            'ip_address' => config('audit.capture_ip_address')
                ? $request?->ip()
                : null,

            'user_agent' => config('audit.capture_user_agent')
                ? Str::limit(
                    $request?->userAgent() ?? '',
                    1000,
                    ''
                )
                : null,

            'created_at' => now(),
        ]);

        $log->saveOrFail();

        return $log;
    }

    private function sanitize(
        array $values,
        array $allowedFields
    ): ?array {

        $result = [];

        $listFields = [
            'roles',
            'permissions',
            'direct_permissions',
            'granted_permissions',
            'revoked_permissions',
        ];

        foreach ($allowedFields as $field) {

            if (! array_key_exists($field, $values)) {
                continue;
            }

            $value = $values[$field];

            if ($value === null) {
                $result[$field] = null;

                continue;
            }

            if (in_array($field, $listFields, true)) {

                if (! is_array($value) || ! array_is_list($value)) {
                    throw new InvalidArgumentException(
                        'Invalid audit list field: '.$field
                    );
                }

                $items = [];

                foreach ($value as $item) {

                    if (
                        ! is_string($item)
                        || ! preg_match(
                            '/\A[a-z0-9][a-z0-9._-]{0,149}\z/',
                            $item
                        )
                    ) {
                        throw new InvalidArgumentException(
                            'Invalid audit list item.'
                        );
                    }

                    $items[] = $item;
                }

                $items = array_values(array_unique($items));

                sort($items);

                $result[$field] = $items;

                continue;
            }

            if (is_string($value)) {

                $result[$field] = Str::limit(
                    $value,
                    500,
                    ''
                );

                continue;
            }

            if (
                is_bool($value)
                || is_int($value)
                || is_float($value)
            ) {
                $result[$field] = $value;

                continue;
            }

            throw new InvalidArgumentException(
                'Unsupported audit field value: '.$field
            );
        }

        return $result === [] ? null : $result;
    }
}
