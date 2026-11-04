# Antrian Cetak

Printing tidak boleh ditunggu oleh request API ([09.2]). Order dan tambah item hanya
menulis database lalu memasukkan job ke queue; print agent dipanggil oleh worker.

## Alur

1. Order baru atau item tambahan dibuat dalam transaksi database.
2. Setelah transaksi selesai, event realtime dimasukkan ke queue `realtime`.
3. Jika printing aktif, satu `PrintStationTicket` dimasukkan ke queue `printing`
   untuk setiap station yang mendapat item baru.
4. Worker Horizon mengambil job, menyusun payload tiket, lalu mengirim HTTP POST ke
   print agent.
5. API tetap merespons tanpa menunggu printer/agent.

Jika `PRINT_AGENT_ENABLED=false`, job print tidak di-dispatch.

## Konfigurasi

```env
PRINT_AGENT_ENABLED=true
# Docker: agent di host. Native: http://localhost:8080.
PRINT_AGENT_URL=http://host.docker.internal:8080
PRINT_AGENT_TOKEN=ganti-dengan-token-agent
PRINT_AGENT_TIMEOUT=10
PRINT_QUEUE=printing
PRINT_RECEIPT_ENABLED=false
PRINT_RECEIPT_TEMPLATE=default_receipt.blade.php
PRINT_KITCHEN_TICKET_TEMPLATE=default_kitchen_ticket.blade.php
# PRINT_STATION_TICKET_TEMPLATE=default_kitchen_ticket.blade.php
PRINTER_TYPE=ESC_POS
PRINTER_WIDTH=58mm
PRINTER_FONT_A=DEFAULT
```

Queue `printing` memiliki supervisor Horizon sendiri (`config/horizon.php`), jadi
tidak berebut worker dengan event realtime. `PRINT_AGENT_TOKEN` bersifat opsional;
jika diisi, header `Authorization: Bearer <token>` ikut dikirim dan agent harus
memverifikasinya.

Docker Compose menambahkan `host.docker.internal:host-gateway`, sehingga agent yang
berjalan di mesin host dapat dijangkau dari container. Jika agent berjalan sebagai
container lain, gunakan nama service/URL jaringan container tersebut.

## Kontrak Print Agent

Aplikasi mengirim `POST {PRINT_AGENT_URL}` dengan JSON dan header:

```http
Content-Type: application/json
Idempotency-Key: <sha256(order_id|station|item_ids)>
Authorization: Bearer <PRINT_AGENT_TOKEN>  # hanya jika token dikonfigurasi
```

Agent harus mengembalikan HTTP 2xx jika tiket diterima printer. Respons non-2xx
dianggap gagal dan job dicoba ulang maksimal 3 kali dengan backoff 10, 30, dan 60
detik. Agent dapat memakai `ticket_id`/`Idempotency-Key` untuk mencegah cetak ganda.

Setiap tiket yang berhasil dikirim dicatat di log (`Print station ticket sent to
agent.`). Job yang gagal permanen dicatat sebagai error (`Print station ticket
failed.`) dan tetap terlihat di dashboard Horizon untuk retry manual.

Contoh payload:

```json
{
  "ticket_id": "6f4a9f2d8b4b9a4e3b7c2e1d0a9f8c7b6e5d4c3b2a1908172635445566778899",
  "type": "station_ticket",
  "template": "default_kitchen_ticket.blade.php",
  "printer": {
    "type": "ESC_POS",
    "width": "58mm",
    "font_a": "DEFAULT"
  },
  "station": {
    "value": "kitchen",
    "label": "Dapur"
  },
  "order": {
    "id": 42,
    "code": "ORD-20261104-0001",
    "notes": null,
    "created_at": "2026-11-04T10:00:00+07:00",
    "table": {
      "id": 7,
      "code": "T007",
      "name": "Meja 7"
    }
  },
  "items": [
    {
      "id": 101,
      "menu_name": "Nasi Goreng",
      "quantity": 2,
      "notes": "Pedas sedang"
    }
  ],
  "generated_at": "2026-11-04T10:00:01+07:00"
}
```

## Struk pembayaran

Kerangka struk pembayaran sudah disiapkan ([10.13]):

- `App\Jobs\PrintReceipt` — job queue `printing`, retry/backoff sama seperti tiket station.
- `App\Services\Printing\ReceiptPrinter` — menyusun payload `type: receipt` dan mengirim
  ke print agent dengan `Idempotency-Key` per order/payment.
- `PRINT_RECEIPT_TEMPLATE` — nama template yang dikirim ke agent.
- `PRINT_RECEIPT_ENABLED` — default `false`; harus tetap mati sampai integrasi cetak
  otomatis diaktifkan.

Job struk **belum di-dispatch** oleh alur pembayaran mana pun. Saat implementasi
cetak otomatis dilakukan, dispatch job setelah pembayaran tervalidasi menjadi `paid`
dan gunakan queue `printing` yang sama. Payload memuat rincian order, item, service
charge, pajak, pembulatan, dan data pembayaran.
