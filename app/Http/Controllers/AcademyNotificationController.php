<?php

namespace App\Http\Controllers;

use App\Services\AcademyNotificationInbox;
use Illuminate\Http\Request;

class AcademyNotificationController extends Controller
{
    public function index(
        Request $request,
        AcademyNotificationInbox $inbox
    ) {
        return response()
            ->view(
                'academy.notifications.index',
                $inbox->overview($request)
            )
            ->header('Cache-Control', 'no-store, private');
    }

    public function read(
        Request $request,
        int $notification,
        AcademyNotificationInbox $inbox
    ) {
        $inbox->markRead($request, $notification);

        return redirect()
            ->route('academy.notifications.index')
            ->with('status', 'Notification marked as read.');
    }

    public function readAll(
        Request $request,
        AcademyNotificationInbox $inbox
    ) {
        $inbox->markAllRead($request);

        return redirect()
            ->route('academy.notifications.index')
            ->with('status', 'All notifications marked as read.');
    }
}
