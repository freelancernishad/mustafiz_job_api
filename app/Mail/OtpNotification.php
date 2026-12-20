<?php
namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Mail\Mailable;

class OtpNotification  extends Mailable
{
    use Queueable, SerializesModels;

    protected $otp;

    public function __construct($otp)
    {
        $this->otp = $otp;
    }




    public function build()
    {
        return $this->from(config('mail.from.address'), config('mail.from.name'))
                    ->replyTo('info@mustafiz.org', 'Mustafiz Foundation')
                    ->subject('Your Mustafiz Foundation verification code')
                    ->view('emails.otp')
                    ->text('emails.otp_text')
                    ->with([
                        'otp' => $this->otp,
                    ]);
    }

}
