<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Login of a person an owner added who had none yet (module 30). Encrypted in the queue, as it holds the password. */
final class LoginDetailsNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** @param list<string> $companies */
    public function __construct(
        public readonly string $business,
        public readonly array $companies,
        public readonly string $role,
        public readonly string $password,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your login for '.$this->business.' on Aristo')
            ->greeting('Hello '.($notifiable->name ?? '').',')
            ->line('**'.e($this->business).'** added you as a user of Aristo: Billing & GST. Log in on the web or in the app with:')
            ->line('**Login ID:** '.e($notifiable->email ?? ''))
            ->line('**Password:** '.$this->password)
            ->line('**Companies:** '.e(implode(', ', $this->companies) ?: 'none yet'))
            ->line('**Role:** '.e($this->role))
            ->action('Log in', url('app/login'))
            ->line('Please change the password after your first login: open your profile and choose Change password.');
    }
}
