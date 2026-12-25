<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a person who already has a login that an owner gave them access to companies (module 30). */
final class AddedToBusinessNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<string> $companies */
    public function __construct(public readonly string $business, public readonly array $companies, public readonly string $role) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You were added to '.$this->business.' on Aristo')
            ->greeting('Hello '.($notifiable->name ?? '').',')
            ->line('**'.e($this->business).'** gave you access on Aristo: Billing & GST.')
            ->line('**Companies:** '.e(implode(', ', $this->companies) ?: 'none yet'))
            ->line('**Role:** '.e($this->role))
            ->action('Log in', url('app/login'))
            ->line('Log in with your usual email ('.e($notifiable->email ?? '').') and password, then choose the company.');
    }
}
