# Kontrak Realtime FE-BE

Dokumen ini adalah acuan tetap untuk channel dan event realtime ([09.1]). Semua
broadcast diproses lewat queue `realtime`, bukan langsung dari request API ([09.2]).

## Dasar

- Transport: Laravel Reverb (WebSocket).
- Nama channel di aplikasi Laravel tidak memakai prefix; frontend berlangganan
  dengan prefix `private-`.
- Autentikasi channel: `POST /api/broadcasting/auth` dengan bearer token Sanctum
  atau cookie SPA + CSRF.
- Semua channel di bawah memeriksa role **dan** akses outlet user.
- Queue broadcast: `REALTIME_QUEUE` (default `realtime`).
- Horizon memiliki supervisor khusus `realtime`, terpisah dari `printing` dan
  `default`, sehingga cetak lambat tidak menahan pengiriman event.
- Horizon wajib berjalan dan mendengarkan queue `realtime`; tanpa worker, API tetap
  sukses tetapi event tidak akan sampai ke frontend.

## Channel

| Channel (frontend) | Channel (Laravel) | Role | Event |
|---|---|---|---|
| `private-outlet.{outletId}.orders` | `outlet.{outletId}.orders` | admin, kasir, waiter | `order.submitted`, `order.status.changed`, `payment.status.changed` |
| `private-outlet.{outletId}.kds.kitchen` | `outlet.{outletId}.kds.kitchen` | admin, kitchen | `order.ticket.created`, `order.status.changed` |
| `private-outlet.{outletId}.kds.bar` | `outlet.{outletId}.kds.bar` | admin, bar | `order.ticket.created`, `order.status.changed` |
| `private-outlet.{outletId}.tables` | `outlet.{outletId}.tables` | admin, kasir, waiter | `table.status.changed`, `payment.status.changed`, `service.requested`, `service.request.updated` |
| `private-outlet.{outletId}.cashier` | `outlet.{outletId}.cashier` | admin, kasir | `cashier.payment.received`, `service.requested`, `service.request.updated` |
| `private-outlet.{outletId}.waiter` | `outlet.{outletId}.waiter` | admin, waiter | `waiter.order.ready`, `service.requested`, `service.request.updated` |

Catatan meja: perubahan satu meja disiarkan ke channel tabel outlet
(`outlet.{outletId}.tables`). Frontend memakai `table.id` di payload untuk
memperbarui meja yang tepat; tidak ada channel privat per meja.

## Event

Nama event yang diterima frontend adalah nilai `broadcastAs()`, tanpa namespace
PHP. Contoh Laravel Echo:

```js
Echo.private(`outlet.${outletId}.orders`)
  .listen('.order.submitted', (payload) => {})
  .listen('.order.status.changed', (payload) => {});
```

### `order.submitted`

Dikirim saat order baru dibuat atau item baru ditambahkan ke bill yang sama.

Channel: `outlet.{outletId}.orders`

```json
{
  "order": {
    "id": 42,
    "outlet_id": 1,
    "dining_table_id": 7,
    "code": "ORD-20261104-0001",
    "status": "new",
    "status_label": "Pesanan Baru",
    "payment_status": "unpaid",
    "payment_status_label": "Belum Dibayar",
    "subtotal": 85000,
    "discount_amount": 0,
    "total_amount": 85000,
    "notes": null,
    "items": [],
    "opened_via": "staff",
    "opened_by": { "id": 3, "name": "Kasir" },
    "closed_by": null,
    "closed_at": null,
    "created_at": "2026-11-04T10:00:00+07:00",
    "updated_at": "2026-11-04T10:00:00+07:00"
  },
  "new_item_ids": [101, 102]
}
```

### `order.ticket.created`

Dikirim per station untuk tiket KDS. Hanya item station tersebut yang dikirim.

Channel:

- `outlet.{outletId}.kds.kitchen`
- `outlet.{outletId}.kds.bar`

```json
{
  "order": {
    "id": 42,
    "code": "ORD-20261104-0001",
    "dining_table_id": 7,
    "dining_table_code": "T007",
    "status": "new",
    "status_label": "Pesanan Baru",
    "notes": null,
    "created_at": "2026-11-04T10:00:00+07:00"
  },
  "station": "kitchen",
  "station_label": "Dapur",
  "items": [
    {
      "id": 101,
      "menu_id": 12,
      "menu_name": "Nasi Goreng",
      "unit_price": 35000,
      "quantity": 2,
      "line_total": 70000,
      "station": "kitchen",
      "station_label": "Dapur",
      "notes": "Pedas sedang",
      "created_at": "2026-11-04T10:00:00+07:00",
      "updated_at": "2026-11-04T10:00:00+07:00"
    }
  ]
}
```

### `order.status.changed`

Dikirim ke POS dan seluruh station KDS yang memiliki item pada order tersebut.

Channel:

- `outlet.{outletId}.orders`
- `outlet.{outletId}.kds.kitchen` dan/atau `outlet.{outletId}.kds.bar`

```json
{
  "order": {
    "id": 42,
    "outlet_id": 1,
    "dining_table_id": 7,
    "code": "ORD-20261104-0001",
    "status": "preparing",
    "status_label": "Sedang Disiapkan",
    "payment_status": "unpaid",
    "payment_status_label": "Belum Dibayar",
    "subtotal": 85000,
    "discount_amount": 0,
    "total_amount": 85000,
    "notes": null,
    "items": [],
    "opened_via": "staff",
    "opened_by": { "id": 3, "name": "Kasir" },
    "closed_by": null,
    "closed_at": null,
    "created_at": "2026-11-04T10:00:00+07:00",
    "updated_at": "2026-11-04T10:02:00+07:00"
  },
  "previous_status": "new",
  "previous_status_label": "Pesanan Baru"
}
```

### `payment.status.changed`

Dikirim saat status pembayaran order berubah, termasuk hasil callback gateway,
pembuatan QRIS baru, kegagalan, dan rekonsiliasi QR kedaluwarsa.

Channel:

- `outlet.{outletId}.orders`
- `outlet.{outletId}.tables`

```json
{
  "order": {
    "id": 42,
    "code": "ORD-20261104-0001",
    "payment_status": "paid",
    "payment_status_label": "Lunas",
    "total_amount": 85000
  },
  "payment": {
    "id": 9,
    "order_id": 42,
    "provider": "midtrans",
    "method": "qris",
    "status": "paid",
    "status_label": "Lunas",
    "amount": 85000,
    "currency": "IDR",
    "paid_at": "2026-11-04T10:01:00+07:00"
  },
  "previous_status": "pending",
  "previous_status_label": "Menunggu Konfirmasi",
  "status": "paid",
  "status_label": "Lunas"
}
```

### `cashier.payment.received`

Dikirim saat pelanggan menyelesaikan pembayaran QRIS dan status order berubah
menjadi `paid` ([10.14]). Event ini khusus channel kasir, terpisah dari
`payment.status.changed`, agar POS dapat menampilkan notifikasi meja yang sudah
lunas. Callback duplikat dan rekonsiliasi yang tidak mengubah status tidak
mengirim notifikasi ulang.

Channel: `outlet.{outletId}.cashier`

```json
{
  "order": {
    "id": 42,
    "code": "ORD-20261104-0001",
    "payment_status": "paid",
    "payment_status_label": "Lunas",
    "total_amount": 85000
  },
  "payment": {
    "id": 9,
    "order_id": 42,
    "method": "qris",
    "status": "paid",
    "status_label": "Lunas",
    "amount": 85000,
    "paid_at": "2026-11-04T10:01:00+07:00"
  },
  "table": {
    "id": 7,
    "code": "T007",
    "name": "Meja 7"
  },
  "message": "Pembayaran QRIS untuk Meja 7 sudah lunas.",
  "occurred_at": "2026-11-04T10:01:00+07:00"
}
```

### `waiter.order.ready`

Dikirim saat status pesanan benar-benar berubah menjadi `ready`, agar waiter tahu
pesanan siap diantar ([11.4]). Event tidak dikirim saat status tetap `ready` atau
saat pesanan berubah ke status lain.

Channel: `outlet.{outletId}.waiter`

```json
{
  "order": {
    "id": 42,
    "code": "ORD-20261104-0001",
    "dining_table_id": 7,
    "status": "ready",
    "status_label": "Siap Disajikan",
    "items": []
  },
  "table": {
    "id": 7,
    "code": "T007",
    "name": "Meja 7"
  },
  "message": "Pesanan ORD-20261104-0001 untuk Meja 7 siap diantar.",
  "ready_at": "2026-11-04T10:03:00+07:00"
}
```

### `service.requested`

Dikirim saat request layanan meja baru dibuat dari QR ([11.15], [11.16]).

Channel:

- `outlet.{outletId}.tables`
- `outlet.{outletId}.waiter` untuk `call_waiter`
- `outlet.{outletId}.cashier` untuk `request_bill`

```json
{
  "request": {
    "id": 12,
    "outlet_id": 1,
    "type": "call_waiter",
    "type_label": "Panggil Pelayan",
    "status": "pending",
    "status_label": "Menunggu",
    "notes": "Minta air putih",
    "request_count": 1,
    "table": { "id": 7, "code": "T007", "name": "Meja 7", "status": "occupied", "status_label": "Terisi" },
    "session": null,
    "handled_by": null,
    "handled_at": null,
    "resolution_notes": null,
    "requested_at": "2026-11-09T10:00:00+07:00"
  },
  "table": { "id": 7, "code": "T007", "name": "Meja 7" },
  "session_id": null,
  "message": "Meja Meja 7 memanggil pelayan.",
  "occurred_at": "2026-11-09T10:00:00+07:00"
}
```

Request duplikat yang masih `pending` hanya menaikkan `request_count` dan tidak
mengirim event baru.

### `service.request.updated`

Dikirim saat request ditandai `completed` atau `cancelled` oleh staff.

Channel: channel tabel ditambah channel waiter/cashier sesuai `type`.

```json
{
  "request": {
    "id": 12,
    "outlet_id": 1,
    "type": "call_waiter",
    "type_label": "Panggil Pelayan",
    "status": "completed",
    "status_label": "Selesai",
    "request_count": 1,
    "handled_by": { "id": 3, "name": "Kasir" },
    "handled_at": "2026-11-09T10:02:00+07:00",
    "resolution_notes": "Pelanggan sudah dilayani"
  },
  "previous_status": "pending",
  "previous_status_label": "Menunggu",
  "occurred_at": "2026-11-09T10:02:00+07:00"
}
```

### `table.status.changed`

Dikirim saat status meja berubah karena sesi, order, pembayaran (termasuk `paid`),
atau pembatalan.

Channel: `outlet.{outletId}.tables`

```json
{
  "table": {
    "id": 7,
    "code": "T007",
    "name": "Meja 7",
    "status": "ordering",
    "status_label": "Memesan"
  },
  "outlet_id": 1,
  "previous_status": "occupied",
  "session_id": 42,
  "occurred_at": "2026-11-04T10:00:00+07:00"
}
```

`session_id` adalah ID order/bill aktif pada meja, atau `null` jika tidak ada sesi.

## Urutan status

- Order: `new -> preparing -> ready -> served -> paid`, dengan `cancelled` sebagai
  status terminal alternatif.
- Meja mengikuti status operasional order dan dapat kembali ke `available` saat
  sesi ditutup atau order dibatalkan.
- Meja menjadi `paid` setelah pembayaran lunas dan tetap `paid` sampai sesi ditutup
  atau ditutup paksa. Refund pada sesi aktif mengembalikan meja ke `payment`.
- Event status hanya dikirim saat status benar-benar berubah.
