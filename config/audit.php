<?php

return [

    'capture_ip_address' => true,

    'capture_user_agent' => true,

    'modules' => [

        'equipment_preorder' => [
            'actions' => [
                'invoice_issued',
                'payment_cleared',
                'ordered',
                'ready_for_collection',
                'collected',
                'placed',
                'cancelled',
            ],
            'fields' => [
                'invoice_id',
                'preorder_id',
                'student_id',
                'status',
                'currency',
                'total_quantity',
                'item_count',
                'total_minor',
            ],
        ],

        'equipment_enquiry' => [
            'actions' => [
                'submitted',
                'quoted',
                'requote',
                'accepted',
                'declined',
                'cancelled',
            ],
            'fields' => [
                'enquiry_id',
                'student_id',
                'variant_id',
                'quantity',
                'status',
                'quote_version',
                'quoted_unit_minor',
                'quoted_total_minor',
                'currency',
                'quote_valid_until',
            ],
        ],

        'equipment' => [
            'actions' => [
                'product_image_updated',
                'order_reserved',
                'order_cancelled',
                'order_stock_reserved',
                'order_stock_released',
                'category_created',
                'product_created',
                'variant_created',
                'variant_pricing_updated',
                'product_published',
                'product_archived',
                'stock_moved',
            ],
            'fields' => [
                'order_id',
                'student_id',
                'total_quantity',
                'item_count',
                'category_id',
                'product_id',
                'variant_id',
                'movement_id',
                'name',
                'code',
                'sku',
                'status',
                'currency',
                'price_changed',
                'cost_changed',
                'movement_type',
                'stock_before',
                'stock_after',
                'reserved_before',
                'reserved_after',
                'stock_delta',
                'reserved_delta',
            ],
        ],

        'competitions' => [
            'actions' => [
                'team_invoice_issued',
                'team_result_recorded',
                'team_created',
                'team_member_invited',
                'team_member_confirmed',
                'team_member_withdrawn',
                'team_member_removed',
                'team_locked',
                'result_recorded',
                'invoice_issued',
                'invoice_deferred',
                'registration_submitted',
                'registration_approved',
                'registration_rejected',
                'reviewer_assigned',
                'reviewer_removed',
                'competition_created',
                'competition_published',
                'registration_closed',
                'division_created',
            ],
            'fields' => [
                'fee_mode',
                'team_result_id',
                'participant_count',
                'team_id',
                'team_member_id',
                'minimum_members',
                'maximum_members',
                'member_count',
                'confirmed_by',
                'locked_by',
                'result_id',
                'result',
                'recorded_by',
                'recorded_at_utc',
                'competition_date',
                'invoice_id',
                'registration_id',
                'student_id',
                'guardian_id',
                'submitted_by',
                'assigned_coach_profile_id',
                'reviewed_by',
                'reviewed_at',
                'belt_rank',
                'dan',
                'competition_id',
                'division_id',
                'title',
                'status',
                'discipline',
                'name',
                'starts_at_utc',
                'registration_closes_at_utc',
                'fee_minor',
                'currency',
                'minimum_age',
                'maximum_age',
                'gender',
                'minimum_belt',
                'maximum_belt',
                'minimum_weight_g',
                'maximum_weight_g',
            ],
        ],

        'grading' => [
            'actions' => [
                'application_submitted',
                'application_approved',
                'application_rejected',
                'event_created',
                'event_published',
                'registration_closed',
                'rule_created',
                'reviewer_assigned',
                'reviewer_removed',
                'result_recorded',
                'invoice_issued',
                'invoice_deferred',
                'belt_promoted',
            ],
            'fields' => [
                'invoice_id',
                'grading_event_id',
                'grading_rule_id',
                'student_id',
                'status',
                'from_belt_rank',
                'from_dan',
                'to_belt_rank',
                'to_dan',
                'attendance_count',
                'fee_minor',
                'currency',
                'reviewed_by',
                'reviewed_at',
                'review_reason',
                'title',
                'starts_at_utc',
                'registration_closes_at_utc',
                'minimum_attendance',
                'attendance_lookback_days',
                'guardian_id',
                'assigned_coach_profile_id',
                'reviewer_assigned_by',
                'result',
                'exam_attendance',
                'result_recorded_by',
                'promotion_id',
                'grading_application_id',
                'promoted_by',
            ],
        ],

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

        'student_prefix' => [
            'actions' => ['changed'],
            'fields' => ['student_code_prefix'],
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
