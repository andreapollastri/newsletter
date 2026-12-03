<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * A notice in the bell menu. Stored with the same `title` / `body` / `status` keys 2.x used, so
 * notifications written before the upgrade are shown by the same code.
 */
class SystemNotification extends Notification
{
    public function __construct(
        public string $title,
        public ?string $body = null,
        public string $status = 'info',
        public ?string $url = null,
    ) {}

    /**
     * Sends a notice to every user, each in their own language.
     *
     * @param  array<string, string|int>  $replace
     */
    public static function toEveryone(string $title, ?string $body = null, array $replace = [], string $status = 'info', ?string $url = null): void
    {
        User::query()->whereNull('suspended_at')->each(function (User $user) use ($title, $body, $replace, $status, $url): void {
            $locale = $user->preferredLocale();

            $user->notify(new self(
                __($title, $replace, $locale),
                $body === null ? null : __($body, $replace, $locale),
                $status,
                $url,
            ));
        });
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{title: string, body: ?string, status: string, url: ?string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'status' => $this->status,
            'url' => $this->url,
        ];
    }
}
