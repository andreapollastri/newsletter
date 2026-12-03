<?php

namespace App\Mail;

use App\Support\Organisation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(public array $report, public string $pdf) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __(':organisation: newsletter report, last :days days', ['organisation' => Organisation::name(), 'days' => $this->report['period']['days']]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.report', with: ['kpis' => $this->report['kpis'], 'days' => $this->report['period']['days'], 'url' => route('reports.index', ['days' => $this->report['period']['days']])]);
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [Attachment::fromData(fn (): string => $this->pdf, 'report-'.now()->format('Ymd').'.pdf')->withMime('application/pdf')];
    }
}
