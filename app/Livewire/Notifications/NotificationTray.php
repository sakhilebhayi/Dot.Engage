<?php

namespace App\Livewire\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class NotificationTray extends Component
{
    public function markRead(string $notificationId): void
    {
        /** @var User $user */
        $user = Auth::user();
        $user->notifications()->where('id', $notificationId)->update(['read_at' => now()]);
    }

    /** Opening a notice marks it read, then goes where it points, on this site only (EA-3, E-09). */
    public function open(string $notificationId): void
    {
        /** @var User $user */
        $user = Auth::user();
        $notification = $user->notifications()->where('id', $notificationId)->first();
        if (! $notification) {
            return;
        }
        $notification->markAsRead();

        $url = (string) ($notification->data['url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        if ($url !== '' && ($host === null ? str_starts_with($url, '/') && ! str_starts_with($url, '//') : $host === request()->getHost())) {
            $this->redirect($url);
        }
    }

    public function markAllRead(): void
    {
        /** @var User $user */
        $user = Auth::user();
        $user->unreadNotifications()->update(['read_at' => now()]);
    }

    public function render()
    {
        /** @var User $user */
        $user = Auth::user();
        $notifications = $user->notifications()->latest()->limit(15)->get();

        return view('livewire.notifications.notification-tray', compact('notifications'));
    }
}
