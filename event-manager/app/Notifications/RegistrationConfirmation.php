<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Services\RegistrationQrCodeGenerator;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RegistrationConfirmation extends Notification
{
    public function __construct(
        public Registration $registration
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $event = $this->registration->event;
        $qrCodePng = app(RegistrationQrCodeGenerator::class)->png($this->registration->barcode);

        return (new MailMessage)
            ->subject("Registration Confirmed: {$event->title}")
            ->markdown('emails.registration-confirmation', [
                'userName' => $notifiable->name,
                'appName' => config('app.name'),
                'event' => $event,
                'registration' => $this->registration,
                'qrCodePng' => $qrCodePng,
            ])
            ->attachData(
                $qrCodePng,
                "ticket-{$this->registration->barcode}.png",
                ['mime' => 'image/png']
            );
    }

    public function toArray(object $notifiable): array
    {
        return [
            'registration_id' => $this->registration->id,
            'event_id' => $this->registration->event_id,
            'barcode' => $this->registration->barcode,
        ];
    }
}
