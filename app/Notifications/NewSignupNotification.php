<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email to the platform (super) admins when someone signs up (module 02). */
final class NewSignupNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param array<string, string> $details label => value, in display order */
    public function __construct(
        public readonly string $businessName,
        public readonly array $details,
        public readonly ?string $adminUrl,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('New sign-up: '.$this->businessName)
            ->greeting('New user registered')
            ->line('A new subscriber signed up for Aristo: Billing & GST.');
        foreach ($this->details as $label => $value) {
            $mail->line("**{$label}:** ".e($value));
        }
        if ($this->adminUrl !== null) {
            $mail->action('Open in admin panel', $this->adminUrl);
        }

        return $mail;
    }
}
