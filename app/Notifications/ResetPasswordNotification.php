<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

class ResetPasswordNotification extends ResetPassword
{
    /**
     * Build the reset URL for the Next.js frontend.
     */
    protected function resetUrl($notifiable): string
    {
        $baseUrl = rtrim((string) config('app.frontend_url'), '/');

        return $baseUrl.'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }

    /**
     * @param  string  $url
     */
    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset password JaMeja')
            ->greeting('Halo!')
            ->line('Kami menerima permintaan reset password untuk akun JaMeja Anda.')
            ->action('Reset Password', $url)
            ->line('Tautan ini berlaku selama '.config('auth.passwords.users.expire').' menit.')
            ->line('Jika Anda tidak meminta reset password, abaikan email ini.');
    }
}
