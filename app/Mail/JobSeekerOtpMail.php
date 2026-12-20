<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class JobSeekerOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public $otp;

    public function __construct($otp)
    {
        $this->otp = $otp;
    }

    public function build()
    {
        return $this->replyTo('info@mustafiz.org', 'Mustafiz Foundation')
                    ->subject('Your Mustafiz Foundation profile verification code')
                    ->view('emails.job_seeker_otp')
                    ->with(['otp' => $this->otp]);
    }
}
