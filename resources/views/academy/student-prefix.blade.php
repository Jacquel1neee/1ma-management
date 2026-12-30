<section id="student-id"
         class="dashboard-panel panel settings-card"
         data-ui="student-id-settings">

    <h2 data-en="Student ID Settings"
        data-zh="学生编号设置">
        Student ID Settings
    </h2>

    <div class="prefix-current">
        <div>
            <small data-en="Current Prefix"
                   data-zh="当前学号前缀">Current Prefix</small>

            <strong>{{ $profile['student_code_prefix'] }}</strong>
        </div>

        <div>
            <small data-en="Existing Student IDs"
                   data-zh="已有学生编号">Existing Student IDs</small>

            <strong data-en="Preserved"
                    data-zh="保持不变">Preserved</strong>
        </div>
    </div>

    <form method="POST"
          action="{{ route('academy.settings.student-prefix') }}"
          class="prefix-form">

        @csrf

        <input type="hidden"
               name="organization_id"
               value="{{ $profile['id'] }}">

        <input type="hidden"
               name="current_prefix"
               value="{{ $profile['student_code_prefix'] }}">

        <label class="block" for="new-student-prefix">

            <span data-en="New Student Prefix"
                  data-zh="新学生编号前缀">
                New Student Prefix
            </span>

            <input id="new-student-prefix"
                   name="prefix"
                   type="text"
                   required
                   maxlength="15"
                   pattern="[A-Z0-9]{1,15}"
                   autocomplete="off"
                   autocapitalize="characters"
                   spellcheck="false"
                   placeholder="1MASL">

            <small data-en="1–15 characters. Uppercase letters and numbers only."
                   data-zh="允许 1 至 15 个大写英文字母及数字。">
                1–15 characters. Uppercase letters and numbers only.
            </small>

        </label>

        <div class="prefix-preview">
            <small data-en="Student ID format preview"
                   data-zh="学生编号格式预览">
                Student ID format preview
            </small>

            <strong id="student-prefix-preview"
                    aria-live="polite"
                    data-period="{{ now($profile['timezone'])->format('Ym') }}"
                    data-current="{{ $profile['student_code_prefix'] }}">
                {{ $profile['student_code_prefix'] }}-{{ now($profile['timezone'])->format('Ym') }}0001
            </strong>

            <small data-en="Example only. The existing monthly sequence will continue."
                   data-zh="仅为格式示例，实际编号将延续当前月份的流水号。">
                Example only. The existing monthly sequence will continue.
            </small>
        </div>

        <div class="prefix-notice">
            <span data-en="Existing student IDs will remain unchanged. Previous prefixes remain reserved for this academy."
                  data-zh="已有学生编号不会更改。历史前缀将永久保留给本道馆。">
                Existing student IDs will remain unchanged.
                Previous prefixes remain reserved for this academy.
            </span>
        </div>

        <label class="block" for="prefix-password">

            <span data-en="Confirm Current Password"
                  data-zh="确认当前密码">
                Confirm Current Password
            </span>

            <input id="prefix-password"
                   type="password"
                   name="password"
                   required
                   maxlength="255"
                   autocomplete="current-password">

        </label>

        <button type="submit"
                class="academy-primary px-5 py-3">

            <span data-en="Update Student Prefix"
                  data-zh="更新学生编号前缀">
                Update Student Prefix
            </span>

        </button>

    </form>

    <div class="prefix-history">

        <h3 data-en="Prefix History"
            data-zh="前缀修改记录">
            Prefix History
        </h3>

        @forelse($prefixHistory as $change)

            <div class="prefix-history-row">
                <strong>
                    {{ $change->old_prefix }}
                    →
                    {{ $change->new_prefix }}
                </strong>

                <small>
                    {{ \Illuminate\Support\Carbon::parse($change->changed_at)
                        ->timezone($profile['timezone'])
                        ->format('d M Y, H:i') }}
                </small>
            </div>

        @empty

            <p data-en="No previous changes."
               data-zh="暂无修改记录。">
                No previous changes.
            </p>

        @endforelse

    </div>

    <style>
        .ui-settings .prefix-current {
            display: grid;
            grid-template-columns: repeat(2,minmax(0,1fr));
            gap: 12px;
            margin-bottom: 24px;
        }

        .ui-settings .prefix-current > div,
        .ui-settings .prefix-preview {
            padding: 18px;
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 14px;
            overflow-wrap: anywhere;
        }

        .ui-settings .prefix-current strong,
        .ui-settings .prefix-preview strong {
            display: block;
            font-size: 21px;
            font-weight: 700;
            margin: 7px 0;
        }

        .ui-settings .prefix-preview strong {
            color: var(--brand);
            font-family: ui-monospace, monospace;
        }

        .ui-settings .prefix-form {
            display: grid;
            gap: 20px;
        }

        .ui-settings .prefix-form small,
        .ui-settings .prefix-current small,
        .ui-settings .prefix-history small {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .ui-settings .prefix-notice {
            padding: 15px;
            border-radius: 12px;
            border: 1px solid var(--border);
            font-size: 13px;
            line-height: 1.7;
        }

        .ui-settings .prefix-form button {
            justify-self: start;
        }

        .ui-settings .prefix-history {
            margin-top: 30px;
            padding-top: 22px;
            border-top: 1px solid var(--border);
        }

        .ui-settings .prefix-history h3 {
            font-size: 17px;
            font-weight: 650;
            margin-bottom: 16px;
        }

        .ui-settings .prefix-history-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 12px;
            padding: 15px 0;
            border-bottom: 1px solid var(--border);
            overflow-wrap: anywhere;
        }

        @media(max-width: 560px) {
            .ui-settings .prefix-current {
                grid-template-columns: 1fr;
            }

            .ui-settings .prefix-form button {
                width: 100%;
            }

            .ui-settings .prefix-preview strong {
                font-size: 17px;
            }
        }
    </style>

    <script>
    (() => {
        const input = document.getElementById(
            'new-student-prefix'
        );

        const preview = document.getElementById(
            'student-prefix-preview'
        );

        if (!input || !preview) {
            return;
        }

        input.addEventListener('input', () => {
            input.value = input.value
                .toUpperCase()
                .replace(/[^A-Z0-9]/g, '')
                .slice(0, 15);

            const prefix = input.value
                || preview.dataset.current;

            preview.textContent =
                prefix + '-' + preview.dataset.period + '0001';
        });
    })();
    </script>

</section>
