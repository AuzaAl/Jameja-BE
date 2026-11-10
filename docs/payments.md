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
| POST | `/api/orders/{order}/payments/manual` | Bearer/session | `payments.process` | Catat pembayaran cash/card/transfer |
| POST | `/api/orders/{order}/payments/refund` | Bearer/session | `payments.refund` | Refund penuh pembayaran yang sudah lunas |
| GET | `/api/orders/{order}/bill-splits` | Bearer/session | `orders.view` | Daftar pembagian tagihan |
| POST | `/api/orders/{order}/bill-splits` | Bearer/session | `payments.process` | Bagi tagihan per item/per orang |
| DELETE | `/api/orders/{order}/bill-splits` | Bearer/session | `payments.process` | Hapus pembagian tagihan |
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

Setelah payment lunas, meja (dan semua meja dalam grup aktif) berubah menjadi
status `paid` tanpa menutup sesi ([11.19]). Kasir masih perlu memanggil endpoint
tutup meja agar status menjadi `available`. Refund penuh pada sesi aktif
mengembalikan meja dari `paid` ke `payment`; refund setelah sesi ditutup tidak
mengubah meja yang sudah `available`.

## Split bill ([11.6])

Tagihan dapat dibagi per item atau per orang sebelum ada pembayaran. Semua nominal
split dihitung di server dan dijamin berjumlah sama dengan `total_amount` order,
termasuk diskon, service charge, pajak, dan pembulatan.

Contoh split per item:

```json
{
  "type": "item",
  "splits": [
    {
      "label": "Budi",
      "items": [{ "order_item_id": 12, "quantity": 2 }]
    },
    {
      "label": "Sari",
      "items": [{ "order_item_id": 13, "quantity": 1 }]
    }
  ]
}
```

Contoh split per orang:

```json
{
  "type": "person",
  "person_count": 3,
  "labels": ["Ayu", "Bima", "Citra"]
}
```

Aturan:

- Split hanya dapat dibuat saat order aktif, belum lunas, belum menerima pembayaran,
  dan tidak memiliki QRIS pending.
- Split per item harus mengalokasikan seluruh kuantitas setiap item.
- Nominal split dialokasikan proporsional terhadap subtotal item; sisa pembulatan
  dibagi ke split dengan pecahan terbesar. Split per orang dibagi rata dengan sisa
  pembulatan maksimal satu rupiah per orang.
- Membuat split baru akan mengganti split lama, tetapi ditolak (`409`) jika sudah ada
  pembayaran pada order/split atau QRIS pending.
- Setelah split ada, pembayaran wajib menyertakan `bill_split_id`.
- `POST /payments/qris` dan `POST /payments/manual` menerima `bill_split_id` opsional
  dan hanya menagih sisa split tersebut.

## Pembayaran sebagian ([11.8])

Kasir dapat mencatat pembayaran manual yang lebih kecil dari sisa tagihan. Nominal
order yang sudah dibayar disimpan di `orders.paid_amount`, sedangkan sisa tagihan
dihitung sebagai `total_amount - paid_amount`.

```json
{
  "amount": 40000,
  "method": "cash",
  "bill_split_id": 5,
  "reference": "CASH-001",
  "notes": "DP tunai"
}
```

`method` yang diterima: `cash`, `card`, `transfer`, `ewallet`, atau `other`.
Pembayaran manual:

- ditolak (`422`) jika nominal lebih besar dari sisa order/split;
- ditolak (`409`) jika masih ada QRIS pending atau order sudah lunas;
- otomatis mengubah status order menjadi `partially_paid` atau `paid`;
- memperbarui `paid_amount` pada split terkait.

QRIS juga memakai sisa tagihan sebagai nominal. Untuk order dengan split, QRIS hanya
dibuat untuk sisa split yang dipilih. Settlement callback menambahkan nominal ke
`orders.paid_amount` dan `bill_splits.paid_amount`.

Setelah ada pembayaran sebagian, item tidak dapat ditambahkan dan order tidak dapat
dibatalkan sampai pembayaran/refund diselesaikan.

## Alur status

```text
UNPAID -> PENDING -> PAID
       -> PARTIALLY_PAID -> PENDING -> PAID
                         -> FAILED  -> PENDING
UNPAID -> PARTIALLY_PAID -> PAID        (pembayaran manual)
UNPAID -> PAID                          (pembayaran manual penuh)
PENDING -> FAILED -> PENDING (percobaan QRIS baru)
                 -> PARTIALLY_PAID (order sudah punya pembayaran)
PENDING -> PARTIALLY_PAID -> PAID
FAILED -> PAID (settlement terlambat)
PAID -> REFUNDED
```

- Status `PAID` hanya dihasilkan dari callback gateway yang signature-nya valid.
- Saat order menjadi `paid`, status meja berubah menjadi `paid` (bukan langsung
  `available`). Sesi tetap aktif sampai kasir menutup meja.
- Status `FAILED` tidak menutup sesi meja. Meja tetap aktif dan kasir dapat membuat
  percobaan QRIS baru atau menambah item.
- Pembatalan order menolak (`502`) bila QRIS pending tidak berhasil dibatalkan di
  gateway, dan menolak (`409`) bila rekonsiliasi menunjukkan QRIS sudah dibayar.
  Order tidak diubah sampai pembayaran lama benar-benar tidak bisa dibayar.
- Order yang sudah direfund penuh boleh dibatalkan untuk mengosongkan meja.
- `PAID` tidak pernah diturunkan menjadi `FAILED` oleh callback terlambat.
- Callback dengan nominal berbeda dari tagihan ditolak (`422`).
- Item tidak dapat ditambahkan selama pembayaran `PENDING`, setelah ada pembayaran
  sebagian, atau setelah pembayaran `PAID`/`REFUNDED`, agar nominal tagihan tidak
  berubah setelah transaksi dibuat.
- Pembatalan order ditolak (`409`) jika sudah ada pembayaran sebagian.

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

Refund otomatis saat ini hanya mendukung order dengan tepat satu pembayaran lunas
berprovider gateway. Order yang dibayar manual, sebagian, atau memakai beberapa
pembayaran harus direfund manual; endpoint membalas `409`.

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

- `orders.paid_amount`: akumulasi nominal yang sudah dibayar.
- `payments`: satu baris per percobaan pembayaran, menyimpan nominal snapshot,
  referensi provider, status, QR, waktu, respons mentah gateway, data refund
  (`refunded_at`, `refund_reason`, `provider_refund_id`, `refund_response`), serta
  `bill_split_id`, `recorded_by`, `reference`, dan `notes` untuk pembayaran manual.
- `bill_splits`: pembagian tagihan per item/per orang, menyimpan `amount` dan
  `paid_amount` per split.
- `bill_split_items`: item dan kuantitas yang dialokasikan ke split per item.
- `payment_webhook_events`: audit callback dan kunci idempotensi.
