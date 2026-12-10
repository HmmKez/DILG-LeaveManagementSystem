<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MonthlyLeaveCreditMissing extends Notification
{
    public function __construct(public readonly string $period)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('DILG LMS monthly leave credit missed for '.$this->period)
            ->line('The LMS has no completed monthly leave credit run for '.$this->period.' as of the second day of the Manila calendar month.')
            ->line('Review the scheduled job history and rerun php artisan leave:update-balance once the problem is resolved.');
    }
}
