<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Nama bulan/hari berbahasa Indonesia (mis. "November 2026", "Des").
        Carbon::setLocale('id');

        // Email lupa password dalam Bahasa Indonesia.
        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $url = route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]);
            $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Atur Ulang Password SIMAKOS')
                ->greeting('Halo, '.$notifiable->name.'!')
                ->line('Kami menerima permintaan untuk mengatur ulang password akun SIMAKOS Anda.')
                ->action('Buat Password Baru', $url)
                ->line("Link ini berlaku selama {$minutes} menit.")
                ->line('Jika Anda tidak meminta reset password, abaikan email ini.')
                ->salutation('Salam, Pengelola SIMAKOS');
        });
    }
}
