<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class PlatformProvisioningAudit
{
    private const ACTIONS = [
        'academy_created',
        'owner_invitation_issued',
        'owner_invitation_reissued',
        'owner_invitation_revoked',
        'owner_activated',
    ];

    public function record(
        User $actor,
        string $action,
        int $organizationId,
        string $setupUuid,
        ?string $invitationUuid = null
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                'Provisioning audit requires a transaction.'
            );
        }

        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException(
                'Unsupported provisioning audit action.'
            );
        }

        if (
            ! $actor->exists
            || ! $actor->getKey()
            || $organizationId < 1
            || ! Str::isUuid($setupUuid)
        ) {
            throw new InvalidArgumentException(
                'Invalid provisioning audit identity.'
            );
        }

        $setup = DB::table('platform_academy_setups')
            ->where('organization_id', $organizationId)
            ->where('uuid', $setupUuid)
            ->first();

        if (! $setup) {
            throw new LogicException(
                'Provisioning setup mismatch.'
            );
        }

        if ($action === 'academy_created') {
            if (
                $invitationUuid !== null
                || (int) $setup->created_by !== (int) $actor->id
                || $setup->status !== 'pending_owner'
            ) {
                throw new LogicException(
                    'Invalid academy creation audit.'
                );
            }
        } else {
            if (
                $invitationUuid === null
                || ! Str::isUuid($invitationUuid)
            ) {
                throw new InvalidArgumentException(
                    'Invitation identifier required.'
                );
            }

            $invitation = DB::table('platform_owner_invitations')
                ->where('setup_id', $setup->id)
                ->where('uuid', $invitationUuid)
                ->first();

            if (! $invitation) {
                throw new LogicException(
                    'Provisioning invitation mismatch.'
                );
            }

            if ($action === 'owner_activated') {
                if (
                    $invitation->accepted_at === null
                    || (int) $invitation->accepted_by !== (int) $actor->id
                    || $setup->status !== 'active'
                    || $setup->activated_at === null
                ) {
                    throw new LogicException(
                        'Invalid Owner activation audit.'
                    );
                }
            } elseif ($action === 'owner_invitation_revoked') {
                if (
                    $invitation->revoked_at === null
                    || (int) $invitation->revoked_by !== (int) $actor->id
                ) {
                    throw new LogicException(
                        'Invalid invitation revocation audit.'
                    );
                }
            } elseif (
                (int) $invitation->issued_by !== (int) $actor->id
                || $invitation->revoked_at !== null
                || $invitation->accepted_at !== null
            ) {
                throw new LogicException(
                    'Invalid invitation issue audit.'
                );
            }
        }

        DB::table('platform_provisioning_audits')->insert([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'setup_uuid' => $setupUuid,
            'invitation_uuid' => $invitationUuid,
            'created_at' => now(),
        ]);
    }
}
