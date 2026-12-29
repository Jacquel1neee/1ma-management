<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyNotificationInbox
{
    public function __construct(
        private AcademyCoachingAuthorization $authorization
    ) {}

    public function ready(): bool
    {
        return config('organization.authorization_enabled')
            && Schema::hasTable('academy_notifications');
    }

    private function scoped(Request $request): Builder
    {
        abort_unless(
            config('organization.authorization_enabled'),
            404
        );

        [$actor, $organizationId] = $this->authorization->context($request);

        abort_unless($this->ready(), 503);

        return DB::table('academy_notifications')
            ->where('organization_id', $organizationId)
            ->where('user_id', $actor->id);
    }

    public function overview(Request $request): array
    {
        $query = $this->scoped($request);

        $unread = (clone $query)
            ->whereNull('read_at')
            ->count();

        $filter = $request->query('filter') === 'unread'
            ? 'unread'
            : 'all';

        if ($filter === 'unread') {
            $query->whereNull('read_at');
        }

        return [
            'unread' => $unread,
            'filter' => $filter,
            'notifications' => $query
                ->select([
                    'id',
                    'module',
                    'event_type',
                    'title',
                    'message',
                    'read_at',
                    'created_at',
                ])
                ->orderByDesc('id')
                ->paginate(20)
                ->appends(['filter' => $filter]),
        ];
    }

    public function header(Request $request): ?array
    {
        if (! $this->ready() || ! $request->user()) {
            return null;
        }

        try {
            return [
                'unread' => $this->scoped($request)
                    ->whereNull('read_at')
                    ->count(),
            ];
        } catch (HttpExceptionInterface) {
            return null;
        }
    }

    public function markRead(Request $request, int $id): void
    {
        $query = $this->scoped($request)
            ->where('id', $id);

        abort_unless((clone $query)->exists(), 404);

        $query->whereNull('read_at')->update([
            'read_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function markAllRead(Request $request): int
    {
        return $this->scoped($request)
            ->whereNull('read_at')
            ->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
