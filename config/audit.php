<?php

return [

    'capture_ip_address' => true,

    'capture_user_agent' => true,

    'modules' => [
        'payment_retries' => [
            'actions' => [
                'authorized',
                'revoked',
                'consumed',
            ],
            'fields' => [
                'direction',
                'submission_id',
                'authorization_id',
                'payer_user_id',
                'recipient_user_id',
                'replacement_submission_id',
            ],
        ],

        'outgoing_payments' => [
            'actions' => [
                'obligation_created',
                'proof_submitted',
                'proof_downloaded',
                'bank_details_viewed',
                'proof_resubmitted',
                'receipt_confirmed',
                'issue_reported',
            ],
            'fields' => [
                'obligation_id',
                'submission_id',
                'receiving_bank_account_id',
                'access_type',
                'payer_user_id',
                'amount_minor',
                'actual_received_minor',
                'issue_code',
                'recipient_user_id',
                'category',
                'currency',
                'total_minor',
                'status',
            ],
        ],

        'payment_receipts' => [
            'actions' => [
                'proof_downloaded',
                'receipt_confirmed',
                'payer_authorized',
                'payer_revoked',
                'issue_reported',
            ],
            'fields' => [
                'access_type',
                'authorization_id',
                'payer_user_id',
                'recipient_user_id',
                'is_active',
                'submission_id',
                'payment_id',
                'invoice_id',
                'status',
                'invoice_status',
                'actual_received_minor',
                'currency',
                'issue_code',
            ],
        ],

        'membership_finance' => [
            'actions' => [
                'plan_created',
                'plan_disabled',
                'enrolled',
                'paused',
                'resumed',
                'invoice_issued',
            ],
            'fields' => [
                'plan_id',
                'membership_id',
                'student_id',
                'invoice_id',
                'status',
                'billing_mode',
                'billing_anchor_on',
                'next_billing_on',
                'monthly_fee_minor',
                'registration_fee_minor',
                'total_minor',
                'currency',
                'is_active',
            ],
        ],

        'bank_accounts' => [
            'actions' => ['create', 'default', 'disable'],
            'fields' => ['scope'],
        ],
        'schedule_operations' => [
            'actions' => [
                'series_created',
                'closure_created',
                'closure_exception_created',
                'closure_reopened',
                'class_rescheduled',
            ],
            'fields' => [
                'closure_date',
                'reason',
                'class_count',
                'session_id',
                'replacement_session_id',
            ],
        ],

        'payroll_settlement' => [
            'actions' => ['recorded'],
            'fields' => [
                'settlement_id',
                'coach_profile_id',
                'period_month',
                'class_count',
            ],
        ],

        'student_attendance' => [
            'actions' => [
                'recorded',
                'corrected',
                'policy_updated',
            ],
            'fields' => [
                'session_id',
                'student_id',
                'status',
                'reason',
                'owner_override',
                'correction_days',
            ],
        ],

        'teaching_attendance' => [
            'actions' => [
                'submitted',
                'approved',
                'rejected',
            ],
            'fields' => [
                'session_id',
                'status',
                'is_correction',
                'reason',
            ],
        ],

        'coaching' => [
            'actions' => [
                'profile_saved',
                'session_scheduled',
                'session_cancelled',
            ],
            'fields' => [
                'coach_user_id',
                'session_id',
                'grade',
                'is_active',
                'rate_changed',
                'cancellation_reason',
                'status',
            ],
        ],

        'developer_business' => [
            'actions' => ['accessed'],
            'fields' => [
                'developer_user_id',
                'scope',
                'status',
            ],
        ],

        'academy_invitation' => [
            'actions' => [
                'created',
                'accepted',
                'revoked',
            ],
            'fields' => [
                'target_user_id',
                'role',
                'status',
                'expires_at',
            ],
        ],

        'developer_grant' => [
            'actions' => [
                'created',
                'revoked',
            ],
            'fields' => [
                'developer_user_id',
                'permissions',
                'status',
                'expires_at',
            ],
        ],

        'academy_logo' => [
            'actions' => ['updated'],
            'fields' => ['logo_light', 'logo_dark'],
        ],

        'academy_settings' => [
            'actions' => ['updated'],
            'fields' => [
                'tagline',
                'primary_color',
                'secondary_color',
                'contact_email',
                'contact_phone',
                'whatsapp_number',
                'address',
            ],
        ],

        'academy_profile' => [
            'actions' => ['updated'],
            'fields' => ['name', 'locale'],
        ],

        'ownership' => [
            'actions' => [
                'owner_relinquished',
            ],
            'fields' => [
                'owner',
            ],
        ],

        'family' => [
            'actions' => ['linked', 'updated', 'unlinked'],
            'fields' => [
                'guardian_id',
                'student_id',
                'relationship',
                'is_primary_contact',
                'is_emergency_contact',
                'portal_access_enabled',
            ],
        ],

        'students' => [
            'actions' => [
                'created',
                'updated',
                'status_changed',
            ],
            'fields' => [
                'student_code',
                'belt_rank',
                'dan',
                'status',
                'joined_at',
            ],
        ],

        'access' => [
            'actions' => ['role_switched'],
            'fields' => ['active_role'],
        ],

        'staff' => [

            'actions' => [
                'created',
                'updated',
                'activated',
                'deactivated',
                'role_changed',
                'password_reset',
                'sessions_revoked',
            ],

            'fields' => [
                'name',
                'email',
                'roles',
                'is_active',
                'must_change_password',
                'created_by',
                'deactivated_by',
                'deactivated_at',
                'reason',
            ],

        ],

        'permissions' => [

            'actions' => [
                'granted',
                'revoked',
                'updated',
            ],

            'fields' => [
                'role',
                'permissions',
                'direct_permissions',
                'granted_permissions',
                'revoked_permissions',
            ],

        ],

    ],

];
