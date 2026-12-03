<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\Settings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class UserInvitation extends Notification
{
    public const int VALID_FOR_DAYS = 7;

    public function __construct(private readonly string $token) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $application = Settings::get('organisation.name') ?: config('app.name');
        $locale = $notifiable->preferredLocale();

        $url = URL::temporarySignedRoute(
            'invitations.show',
            now()->addDays(self::VALID_FOR_DAYS),
            ['user' => $notifiable->id, 'token' => $this->token],
        );

        return (new MailMessage)
            ->subject(__('You have been invited to :app', ['app' => $application], $locale))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name], $locale))
            ->line(__('An account was created for you on :app. Choose your password to get started.', ['app' => $application], $locale))
            ->action(__('Accept the invitation', [], $locale), $url)
            ->line(__('The link is valid for :days days.', ['days' => self::VALID_FOR_DAYS], $locale));
    }
}
