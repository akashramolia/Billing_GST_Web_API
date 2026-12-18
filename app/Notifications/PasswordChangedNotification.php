<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Your password was changed" email to the account owner (module 01, rule 21). */
final class PasswordChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly CarbonInterface $at) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $support = (string) config('billing.support_email');

        return (new MailMessage)
            ->subject('Your Aristo password was changed')
            ->greeting('Hello '.($notifiable->name ?? '').',')
            ->line('The password of your Aristo: Billing & GST account was changed on '.$this->at->copy()->timezone('Asia/Kolkata')->format('d M Y, h:i A').' (IST).')
            ->line('Other devices were signed out. Please log in again there with the new password.')
            ->line("If you did not do this, reset your password now and email {$support}.")
            ->action('Reset password', route('filament.app.auth.password-reset.request'));
    }
}
