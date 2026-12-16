<?php

namespace App\Mail;

use App\Models\Shift;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShiftClosedSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Shift $shift,
        public string $outletName,
        public bool $exceedsTolerance = false,
    ) {}

    public function envelope(): Envelope
    {
        $prefix = $this->exceedsTolerance ? '[Selisih Kas] ' : '';

        return new Envelope(
            subject: sprintf('%sRingkasan Tutup Shift — %s', $prefix, $this->outletName),
        );
    }

    public function content(): Content
    {
        $fmt = static fn (int $amount): string => 'Rp '.number_format($amount, 0, ',', '.');
        $diff = (int) ($this->shift->cash_difference ?? 0);
        $diffPrefix = $diff > 0 ? '+' : ($diff < 0 ? '-' : '');
        $diffText = $diffPrefix.$fmt(abs($diff));

        $closedBy = $this->shift->closedBy;

        $rows = [
            'Kasir Penutup' => $closedBy !== null ? $closedBy->name : 'Kasir',
            'Waktu Tutup' => $this->shift->closed_at?->format('d M Y H:i') ?? now()->format('d M Y H:i'),
            'Total Transaksi' => sprintf('%d order', (int) $this->shift->total_orders),
            'Modal Awal' => $fmt((int) $this->shift->opening_cash),
            'Penjualan Tunai' => $fmt((int) $this->shift->cash_sales),
            'Penjualan Non-Tunai' => $fmt((int) $this->shift->non_cash_sales),
            'Total Penjualan' => $fmt((int) $this->shift->total_sales),
            'Kas Diharapkan' => $fmt((int) $this->shift->expected_cash),
            'Kas Fisik Dihitung' => $fmt((int) $this->shift->counted_cash),
            'Selisih Kas' => $diffText,
        ];

        $rowsHtml = '';
        foreach ($rows as $label => $value) {
            $rowsHtml .= sprintf(
                "<tr><td style='padding:6px 0;color:#71717A;font-size:13px;'>%s</td><td style='padding:6px 0;text-align:right;font-weight:600;color:#09090B;font-size:13px;'>%s</td></tr>",
                e($label),
                e($value),
            );
        }

        $notice = $this->exceedsTolerance
            ? "<p style='margin:14px 0 0;padding:10px 12px;border:1px solid #E11D48;border-radius:8px;color:#9F1239;font-size:13px;'>Perhatian: Selisih kas melebihi batas toleransi outlet.</p>"
            : '';

        $html = sprintf(
            "<div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#09090B;'>
                <p style='margin:0 0 6px;font-size:12px;color:#71717A;text-transform:uppercase;'>%s</p>
                <h2 style='margin:0 0 14px;font-size:18px;font-weight:600;'>Laporan Tutup Shift Kasir</h2>
                <table style='width:100%%;border-collapse:collapse;border-top:1px solid #E4E4E7;border-bottom:1px solid #E4E4E7;'>%s</table>
                %s
                <p style='margin:18px 0 0;font-size:12px;color:#71717A;'>JaMeja POS · Rekonsiliasi Shift Otomatis</p>
            </div>",
            e($this->outletName),
            $rowsHtml,
            $notice,
        );

        return new Content(htmlString: $html);
    }
}
