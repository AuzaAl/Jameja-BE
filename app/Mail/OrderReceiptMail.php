<?php

namespace App\Mail;

use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function envelope(): Envelope
    {
        $outlet = $this->order->outlet;
        $outletName = $outlet !== null ? $outlet->name : 'JaMeja';

        return new Envelope(
            subject: sprintf('Struk Digital %s — %s', $this->order->code, $outletName),
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing(['outlet', 'diningTable', 'items', 'payments']);
        $setting = OperationalSetting::forOutlet((int) $this->order->outlet_id);
        $fmt = static fn (int $amount): string => 'Rp '.number_format($amount, 0, ',', '.');

        $itemsHtml = '';
        foreach ($this->order->items->whereNull('voided_at') as $item) {
            /** @var OrderItem $item */
            $itemsHtml .= sprintf(
                "<tr><td style='padding:5px 0;font-size:13px;color:#27272A;'>%dx %s</td><td style='padding:5px 0;text-align:right;font-size:13px;font-weight:600;'>%s</td></tr>",
                (int) $item->quantity,
                e($item->menu_name),
                $fmt((int) $item->line_total),
            );
        }

        $discountRow = (int) $this->order->discount_amount > 0
            ? sprintf(
                "<tr><td style='padding:4px 0;font-size:13px;color:#71717A;'>Diskon%s</td><td style='padding:4px 0;text-align:right;font-size:13px;color:#059669;'>-%s</td></tr>",
                $this->order->voucher_code ? ' ('.e($this->order->voucher_code).')' : '',
                $fmt((int) $this->order->discount_amount),
            )
            : '';

        $serviceRow = (int) $this->order->service_charge_amount > 0
            ? sprintf("<tr><td style='padding:4px 0;font-size:13px;color:#71717A;'>Service Charge (%s%%)</td><td style='padding:4px 0;text-align:right;font-size:13px;'>%s</td></tr>", e((string) (float) $this->order->service_charge_percent), $fmt((int) $this->order->service_charge_amount))
            : '';

        $taxRow = (int) $this->order->tax_amount > 0
            ? sprintf("<tr><td style='padding:4px 0;font-size:13px;color:#71717A;'>PB1 (%s%%)</td><td style='padding:4px 0;text-align:right;font-size:13px;'>%s</td></tr>", e((string) (float) $this->order->tax_percent), $fmt((int) $this->order->tax_amount))
            : '';

        $footerText = $setting->receipt_footer ?: 'Terima kasih atas kunjungan Anda.';
        $outlet = $this->order->outlet;
        $table = $this->order->diningTable;
        $outletName = $outlet !== null ? $outlet->name : 'JaMeja';
        $tableCode = $table !== null ? $table->code : 'Counter';

        $html = sprintf(
            "<div style='font-family:Inter,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#09090B;'>
                <h2 style='margin:0 0 4px;font-size:18px;font-weight:600;'>%s</h2>
                <p style='margin:0 0 14px;font-size:12px;color:#71717A;'>%s · Meja %s · %s</p>
                <table style='width:100%%;border-collapse:collapse;border-top:1px solid #E4E4E7;border-bottom:1px solid #E4E4E7;'>%s</table>
                <table style='width:100%%;border-collapse:collapse;margin-top:10px;'>
                    <tr><td style='padding:4px 0;font-size:13px;color:#71717A;'>Subtotal</td><td style='padding:4px 0;text-align:right;font-size:13px;'>%s</td></tr>
                    %s%s%s
                    <tr><td style='padding:8px 0 0;font-size:15px;font-weight:700;'>Total</td><td style='padding:8px 0 0;text-align:right;font-size:15px;font-weight:700;'>%s</td></tr>
                </table>
                <p style='margin:18px 0 0;font-size:12px;color:#71717A;'>%s</p>
            </div>",
            e($outletName),
            e($this->order->code),
            e($tableCode),
            e($this->order->created_at->format('d M Y H:i')),
            $itemsHtml,
            $fmt((int) $this->order->subtotal),
            $discountRow,
            $serviceRow,
            $taxRow,
            $fmt((int) $this->order->total_amount),
            e($footerText),
        );

        return new Content(htmlString: $html);
    }
}
