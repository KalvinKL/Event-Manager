<x-mail::message>
# Registration confirmed

Hello **{{ $userName }}**,

You have successfully registered for **{{ $event->title }}**.

**Event details**

Date: {{ $event->start_date->format('l, F d, Y') }} at {{ $event->start_date->format('g:i A') }}  
Location: {{ $event->location ?? 'TBA' }}

<p style="text-align: center;">
    <img src="{{ $message->embedData($qrCodePng, 'ticket-'.$registration->barcode.'.png', 'image/png') }}"
         alt="QR ticket for {{ $event->title }}"
         width="280"
         height="280"
         style="display: block; max-width: 100%; height: auto; margin: 0 auto;">
</p>

<p style="text-align: center;">
    <strong>Ticket code</strong><br>
    <code>{{ $registration->barcode }}</code>
</p>

Present this QR code at the event for check-in. The image is also attached so you can save it.

Regards,<br>
**{{ $appName }}**
</x-mail::message>
