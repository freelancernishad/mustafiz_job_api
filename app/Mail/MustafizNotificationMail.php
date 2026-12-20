<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MustafizNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $emailSubject;
    public string $heading;
    public string $preheader;
    public string $greetingName;
    public array $paragraphs;
    public array $details;
    public ?string $ctaText;
    public ?string $ctaUrl;

    public function __construct(
        string $subject,
        string $heading,
        array $paragraphs,
        string $greetingName = 'there',
        array $details = [],
        ?string $ctaText = null,
        ?string $ctaUrl = null,
        ?string $preheader = null
    ) {
        $this->emailSubject = $subject;
        $this->heading = $heading;
        $this->paragraphs = $paragraphs;
        $this->greetingName = $greetingName;
        $this->details = $details;
        $this->ctaText = $ctaText;
        $this->ctaUrl = $ctaUrl;
        $this->preheader = $preheader ?? ($paragraphs[0] ?? $subject);
    }

    public function build()
    {
        return $this->from(config('mail.from.address'), config('mail.from.name'))
            ->replyTo('info@mustafiz.org', 'Mustafiz Foundation')
            ->subject($this->emailSubject)
            ->view('emails.notification')
            ->text('emails.notification_text');
    }
}
