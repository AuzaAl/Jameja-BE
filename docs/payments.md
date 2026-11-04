# Pembayaran QRIS Midtrans

Dokumen ini menjelaskan alur pembayaran QRIS dinamis untuk JaMeja BE
(`[10.1]`-`[10.5]`).

## Konfigurasi

```env
PAYMENT_GATEWAY=MIDTRANS
MIDTRANS_CLIENT_KEY=...
MIDTRANS_SERVER_KEY=...
MIDTRANS_IS_PRODUCTION=false
# MIDTRANS_BASE_URL=https://api.sandbox.midtrans.com
MIDTRANS_QRIS_EXPIRY_MINUTES=15
MIDTRANS_TIMEOUT=15

PAYMENT_WEBHOOK_URL=${APP_URL}/api/webhooks/payment
PAYMENT_IDEMPOTENCY_ENABLED=true
```

`PAYMENT_GATEWAY` dipetakan ke driver di `AppServiceProvider`. Domain hanya bergantung
pada `App\Contracts\Payments\PaymentGateway`, sehingga penambahan provider baru tidak
mengubah `PaymentService` atau controller.

Di dashboard Midtrans, isi Payment Notification URL dengan:

```text
https://domain-anda/api/webhooks/payment
```

Gunakan server key sandbox untuk development dan server key production untuk produksi.
Jangan pernah mengirim server key ke frontend.

## Endpoint

| Method | Endpoint | Auth | Permission | Keterangan |
|---|---|---|---|---|
| GET | `/api/orders/{order}/payments` | Bearer/session | `orders.view` | Riwayat dan status pembayaran terbaru |
| POST | `/api/orders/{order}/payments/qris` | Bearer/session | `payments.process` | Buat atau pakai ulang QRIS dinamis |
| POST | `/api/orders/{order}/payments/refund` | Bearer/session | `payments.refund` | Refund penuh pembayaran yang sudah lunas |
| POST | `/api/webhooks/payment` | publik + signature | - | Callback Midtrans |

Contoh respons pembuatan QRIS:

```json
{
  "success": true,
  "message": "Pembayaran QRIS untuk pesanan ORD-20261104-ABC123 berhasil dibuat.",
  "data": {
    "payment": {
      "id": 1,
      "order_id": 10,
      "provider": "midtrans",
      "method": "qris",
      "status": "pending",
      "amount": 75000,
      "currency": "IDR",
      "qr_string": null,
      "qr_url": "https://api.sandbox.midtrans.com/v2/qris/.../qr-code",
      "expires_at": "2026-11-04T10:15:00+07:00"
    }
  }
}
```

Frontend menampilkan QR dari `qr_url` (atau merender `qr_string` bila tersedia).
Memanggil endpoint yang sama saat masih ada QR aktif akan mengembalikan payment yang
sama, bukan membuat transaksi baru.

Saat QR lama sudah kedaluwarsa, backend tidak langsung membuat QR baru. Backend
memeriksa status terbaru ke Midtrans terlebih dahulu:

1. Jika ternyata sudah `paid`, tidak ada QR baru dan endpoint mengembalikan `409`.
2. Jika gagal/expired, QR baru dibuat.
3. Jika masih `pending`, transaksi lama dibatalkan di gateway lebih dulu. Bila
   pembatalan tidak dapat dipastikan, endpoint gagal dengan `502` dan tidak membuat
   QR baru, sehingga tidak ada dua QR aktif yang bisa dibayar.

Status lokal dapat dibaca lewat `GET /api/orders/{order}/payments`.
Perubahan status pembayaran juga dikirim realtime sebagai `payment.status.changed`
ke channel `outlet.{id}.orders` dan `outlet.{id}.tables`.

Saat QRIS berubah menjadi `paid`, kasir menerima event tambahan
`cashier.payment.received` di channel `outlet.{id}.cashier` ([10.14]). Event hanya
dikirim sekali untuk transisi nyata ke `paid`; callback duplikat tidak mengirim
notifikasi ulang.

## Alur status

```text
UNPAID -> PENDING -> PAID
                  -> FAILED -> PENDING (percobaan QRIS baru)
                            -> PAID    (settlement terlambat)
PAID -> REFUNDED
```

- Status `PAID` hanya dihasilkan dari callback gateway yang signature-nya valid.
- Status `FAILED` tidak menutup sesi meja. Meja tetap aktif dan kasir dapat membuat
  percobaan QRIS baru atau menambah item.
- Pembatalan order menolak (`502`) bila QRIS pending tidak berhasil dibatalkan di
  gateway, dan menolak (`409`) bila rekonsiliasi menunjukkan QRIS sudah dibayar.
  Order tidak diubah sampai pembayaran lama benar-benar tidak bisa dibayar.
- Order yang sudah direfund penuh boleh dibatalkan untuk mengosongkan meja.
- `PAID` tidak pernah diturunkan menjadi `FAILED` oleh callback terlambat.
- Callback dengan nominal berbeda dari tagihan ditolak (`422`).
- Item tidak dapat ditambahkan selama pembayaran `PENDING` atau setelah pembayaran
  `PAID`/`REFUNDED`, agar nominal QR tidak berubah setelah transaksi dibuat.

## Refund penuh

Hanya pengguna dengan permission `payments.refund` (admin) yang dapat melakukan
refund. Request wajib menyertakan `reason`:

```json
{
  "reason": "Pelanggan membatalkan setelah pembayaran"
}
```

Backend memanggil endpoint refund Midtrans dengan nominal penuh dan `refund_key`
deterministik (`RF-{payment_id}`), sehingga retry untuk payment yang sama tidak
membuat refund ganda. Status lokal baru berubah menjadi `REFUNDED` setelah Midtrans
mengonfirmasi refund. Jika gateway gagal atau belum mengonfirmasi, endpoint membalas
`502`, payment tetap `PAID`, dan tidak ada data refund yang dicatat. Refund kedua
untuk order yang sama dibalas `409`.

Refund penuh mencatat `refunded_at`, `refund_reason`, `provider_refund_id`, dan
`refund_response`, serta menulis Activitylog `sensitive_action` dengan
`action_type=refund`.

## Verifikasi callback

Midtrans mengirim `signature_key` dengan rumus:

```text
SHA512(order_id + status_code + gross_amount + server_key)
```

Signature dibandingkan memakai `hash_equals`. Payload tanpa signature valid ditolak
`401`. Status Midtrans dipetakan sebagai berikut:

| Midtrans `transaction_status` | Status lokal |
|---|---|
| `settlement` | `paid` |
| `capture` + `fraud_status=accept` | `paid` |
| `pending`, `authorize` | `pending` |
| `deny`, `cancel`, `expire`, `failure` | `failed` |
| `refund`, `partial_refund` | `refunded` |

## Idempotensi dan duplikasi

Callback yang sama dapat dikirim berkali-kali oleh gateway. Perlindungan berlapis:

1. `payments.provider_order_id` unik per provider.
2. `payment_webhook_events.event_key` unik per provider; callback duplikat
   mengembalikan `200` dengan `data.duplicate=true`.
3. Order dan payment dikunci dengan `SELECT ... FOR UPDATE` di dalam transaksi DB.
4. Perpindahan status divalidasi; callback `FAILED` setelah `PAID` diabaikan.
5. Pembuatan QRIS mengunci order dan memakai ulang payment `PENDING` yang masih aktif.

Callback untuk `order_id` yang tidak dikenal tetap dibalas `200` agar gateway tidak
retry tanpa akhir, tetapi tidak membuat data apa pun dan dicatat sebagai warning.

## Tabel

- `payments`: satu baris per percobaan pembayaran, menyimpan nominal snapshot,
  referensi provider, status, QR, waktu, respons mentah gateway, serta data refund
  (`refunded_at`, `refund_reason`, `provider_refund_id`, `refund_response`).
- `payment_webhook_events`: audit callback dan kunci idempotensi.
