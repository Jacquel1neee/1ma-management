<section class="card">

    <details @if ($inbox['unread'] > 0) open @endif>

        <summary>
            {{ $t('Notifications', '通知中心') }}

            @if ($inbox['unread'] > 0)
                <span class="pill pending">
                    {{ $inbox['unread'] }}
                    {{ $t('unread', '条未读') }}
                </span>
            @endif
        </summary>

        @forelse ($inbox['notifications'] as $notice)

            <div class="child">

                <div class="row">
                    <strong>
                        {{ $notice->title }}
                    </strong>

                    @if (! $notice->read_at)
                        <span class="pill pending">
                            {{ $t('New', '未读') }}
                        </span>
                    @endif
                </div>

                <p style="margin-top:7px">
                    {{ $notice->message }}
                </p>

                <p class="muted" style="margin-top:8px">
                    {{ \Carbon\CarbonImmutable::parse(
                        $notice->created_at,
                        config('app.timezone')
                    )->setTimezone(
                        $organization->timezone
                    )->format('d M Y, h:i A') }}
                </p>

                @if (! $notice->read_at)
                    <form method="POST"
                        action="{{ route(
                            'academy.grading.parent.notice.read',
                            $notice->id
                        ) }}">

                        @csrf

                        <input type="hidden"
                            name="organization_id"
                            value="{{ $organization->id }}">

                        <button type="submit">
                            {{ $t('Mark as read', '标记已读') }}
                        </button>
                    </form>
                @endif

            </div>

        @empty

            <p class="muted" style="margin-top:12px">
                {{ $t('No notifications yet.', '暂无通知。') }}
            </p>

        @endforelse

        @if ($inbox['notifications']->hasPages())
            <div class="pagination">

                @if ($inbox['notifications']->previousPageUrl())
                    <a href="{{ $inbox['notifications']->previousPageUrl() }}">
                        ← {{ $t('Previous', '上一页') }}
                    </a>
                @endif

                @if ($inbox['notifications']->nextPageUrl())
                    <a href="{{ $inbox['notifications']->nextPageUrl() }}">
                        {{ $t('Next', '下一页') }} →
                    </a>
                @endif

            </div>
        @endif

    </details>

</section>
