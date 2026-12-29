<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Security notice after a password reset or change. Contains no link that grants access. */
class PasswordChanged extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your DevBoard password was changed')
            ->line('The password for your DevBoard account was just changed, and every signed-in session was signed out.')
            ->line('If you did this, no action is needed.')
            ->line('If you did not, reset your password now from the sign-in page ("Forgot password?") and check your two-factor settings.')
            ->action('Go to sign in', config('devboard.frontend_url').'/login');
    }
}
