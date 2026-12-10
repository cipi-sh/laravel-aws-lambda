<?php

namespace App\Mail;

use App\Models\JobRun;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RuntimeReport extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public JobRun $run) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Cipi Serverless demo: job #'.$this->run->id.' delivered through Amazon SES',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.runtime-report',
            text: 'mail.runtime-report-text',
        );
    }
}
