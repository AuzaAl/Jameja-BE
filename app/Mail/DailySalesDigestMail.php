<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DailySalesDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $topMenus
     */
    public function __construct(
        public string $outletName,
        public string $dateLabel,
        public array $summary,
        public array $topMenus = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('Ringkasan Penjualan Harian (%s) — %s', $this->dateLabel, $this->outletName),
        );
    }

    public function content(): Content
    {
        $fmt = static fn (int $amount): string => 'Rp '.number_format($amount, 0, ',', '.');
        $netSales = (int) ($this->summary['net_sales'] ?? 0);
        $totalOrders = (int) ($this->summary['total_orders'] ?? 0);
        $avgOrder = (int) ($this->summary['average_order_value'] ?? 0);

        $menuRows = '';
        foreach (array_slice($this->topMenus, 0, 5) as $menu) {
            $menuRows .= sprintf(
                "<tr><td style='padding:5px 0;font-size:13px;color:#27272A;'>%s (%dx)</td><td style='padding:5px 0;text-align:right;font-size:13px;font-weight:600;'>%s</td></tr>",
                e((string) ($menu['menu_name'] ?? 'Menu')),
                (int) ($menu['quantity_sold'] ?? 0),
                $fmt((int) ($menu['revenue'] ?? 0)),
            );
        }

        $html = sprintf(
            "<div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#09090B;'>
                <p style='margin:0 0 6px;font-size:12px;color:#71717A;text-transform:uppercase;'>%s · %s</p>
                <h2 style='margin:0 0 14px;font-size:18px;font-weight:600;'>Ringkasan Penjualan Harian</h2>
                <table style='width:100%%;border-collapse:collapse;border-top:1px solid #E4E4E7;border-bottom:1px solid #E4E4E7;'>
                    <tr><td style='padding:6px 0;color:#71717A;font-size:13px;'>Penjualan Neto</td><td style='padding:6px 0;text-align:right;font-weight:600;font-size:13px;'>%s</td></tr>
                    <tr><td style='padding:6px 0;color:#71717A;font-size:13px;'>Total Transaksi</td><td style='padding:6px 0;text-align:right;font-weight:600;font-size:13px;'>%d order</td></tr>
                    <tr><td style='padding:6px 0;color:#71717A;font-size:13px;'>Rata-rata Order</td><td style='padding:6px 0;text-align:right;font-weight:600;font-size:13px;'>%s</td></tr>
                </table>
                %s
                <p style='margin:18px 0 0;font-size:12px;color:#71717A;'>JaMeja POS · Laporan Harian Otomatis</p>
            </div>",
            e($this->outletName),
            e($this->dateLabel),
            $fmt($netSales),
            $totalOrders,
            $fmt($avgOrder),
            $menuRows !== '' ? "<h3 style='margin:16px 0 8px;font-size:14px;'>Menu Terlaris</h3><table style='width:100%;border-collapse:collapse;'>{$menuRows}</table>" : '',
        );

        return new Content(htmlString: $html);
    }
}
