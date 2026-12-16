<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SensitiveActionAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $details
     */
    public function __construct(
        public string $outletName,
        public string $alertTitle,
        public string $summary,
        public array $details = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('[JaMeja Alert] %s — %s', $this->alertTitle, $this->outletName),
        );
    }

    public function content(): Content
    {
        $rowsHtml = '';
        foreach ($this->details as $label => $value) {
            $safeLabel = e($label);
            $safeValue = e($value);
            $rowsHtml .= "<tr><td style='padding:6px 0;color:#71717A;font-size:13px;'>{$safeLabel}</td><td style='padding:6px 0;text-align:right;font-weight:600;color:#09090B;font-size:13px;'>{$safeValue}</td></tr>";
        }

        $html = sprintf(
            "<div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#09090B;'>
                <p style='margin:0 0 6px;font-size:12px;color:#71717A;text-transform:uppercase;letter-spacing:0.06em;'>%s</p>
                <h2 style='margin:0 0 12px;font-size:18px;font-weight:600;'>%s</h2>
                <p style='margin:0 0 18px;font-size:14px;line-height:1.5;color:#27272A;'>%s</p>
                <table style='width:100%%;border-collapse:collapse;border-top:1px solid #E4E4E7;border-bottom:1px solid #E4E4E7;'>%s</table>
                <p style='margin:18px 0 0;font-size:12px;color:#71717A;'>Dikirim otomatis oleh sistem audit JaMeja POS.</p>
            </div>",
            e($this->outletName),
            e($this->alertTitle),
            e($this->summary),
            $rowsHtml,
        );

        return new Content(htmlString: $html);
    }
}
