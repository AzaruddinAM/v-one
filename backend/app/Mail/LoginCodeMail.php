<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit sign-in code for "Sign in with email". */
class LoginCodeMail extends Mailable
{
    public function __construct(public string $code, public string $name, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->code.' is your '.config('app.name').' sign-in code');
    }

    public function content(): Content
    {
        $app = e(config('app.name'));
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#1f2937">'
            .'<p>Hi '.e($this->name).',</p>'
            .'<p>Your sign-in code for '.$app.' is:</p>'
            .'<p style="font-size:28px;font-weight:bold;letter-spacing:6px;margin:16px 0">'.e($this->code).'</p>'
            .'<p>It works once and expires in '.$this->minutes.' minutes.</p>'
            .'<p style="color:#6b7280">If you did not try to sign in, ignore this email. Nobody can sign in without the code.</p>'
            .'</div>';

        return new Content(htmlString: $html);
    }
}
