<?php

namespace App\Support\Documentation;

use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Generator\Types\StringType;

final class SwaggerDocumentTransformer implements DocumentTransformer
{
    /**
     * @var array<string, string>
     */
    private const TAGS = [
        'Autentikasi & Sesi' => 'Login bearer/cookie, pemilihan outlet, unlock sesi, dan perubahan password.',
        'Outlet' => 'Daftar dan pemilihan outlet aktif.',
        'Sistem' => 'Health check dan identitas user.',
        'Menu & Station' => 'Katalog menu, kategori, foto, dan routing station.',
        'Meja & Area' => 'Area, meja, QR meja, sesi meja, dan grup meja.',
        'Pesanan' => 'Pembuatan, pembacaan, perubahan status, split bill, void, dan diskon.',
        'Pembayaran' => 'QRIS, pembayaran manual, refund, dan webhook gateway.',
        'Shift' => 'Buka/tutup shift dan rekonsiliasi kas.',
        'Laporan' => 'Laporan penjualan, menu, kategori, dan metode pembayaran.',
        'Pengguna' => 'Manajemen akun staff dan role.',
        'Layanan Meja' => 'Panggilan pelayan, permintaan bill, dan inbox kasir.',
        'QR Publik' => 'Endpoint publik dari halaman pelanggan setelah scan QR.',
    ];

    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const OPERATIONS = [
        'GET /health' => ['Sistem', 'Health check'],
        'GET /user' => ['Sistem', 'User saat ini'],
        'auth.login' => ['Autentikasi & Sesi', 'Login email dan password'],
        'auth.pinLogin' => ['Autentikasi & Sesi', 'Login email dan PIN'],
        'auth.logout' => ['Autentikasi & Sesi', 'Logout dan revoke token'],
        'auth.me' => ['Autentikasi & Sesi', 'Profil user saat ini'],
        'auth.unlock' => ['Autentikasi & Sesi', 'Buka sesi yang terkunci'],
        'auth.changePassword' => ['Autentikasi & Sesi', 'Ubah password'],
        'auth.forgotPassword' => ['Autentikasi & Sesi', 'Kirim link reset password'],
        'auth.resetPassword' => ['Autentikasi & Sesi', 'Reset password dengan token'],
        'outlet.index' => ['Outlet', 'Daftar outlet yang dapat diakses'],
        'outlet.select' => ['Outlet', 'Pilih outlet aktif'],

        'menuCategory.index' => ['Menu & Station', 'Daftar kategori menu'],
        'menuCategory.store' => ['Menu & Station', 'Buat kategori menu'],
        'menuCategory.show' => ['Menu & Station', 'Detail kategori menu'],
        'menuCategory.update' => ['Menu & Station', 'Perbarui kategori menu'],
        'menuCategory.destroy' => ['Menu & Station', 'Hapus kategori menu'],
        'menu.index' => ['Menu & Station', 'Daftar menu'],
        'menu.store' => ['Menu & Station', 'Buat menu'],
        'menu.show' => ['Menu & Station', 'Detail menu'],
        'menu.update' => ['Menu & Station', 'Perbarui menu'],
        'menu.destroy' => ['Menu & Station', 'Hapus menu'],
        'menu.storePhoto' => ['Menu & Station', 'Upload foto menu'],
        'menu.destroyPhoto' => ['Menu & Station', 'Hapus foto menu'],
        'station.index' => ['Menu & Station', 'Daftar station'],
        'station.show' => ['Menu & Station', 'Detail station'],
        'station.update' => ['Menu & Station', 'Perbarui station'],

        'area.index' => ['Meja & Area', 'Daftar area'],
        'area.store' => ['Meja & Area', 'Buat area'],
        'area.show' => ['Meja & Area', 'Detail area'],
        'area.update' => ['Meja & Area', 'Perbarui area'],
        'area.destroy' => ['Meja & Area', 'Hapus area'],
        'diningTable.index' => ['Meja & Area', 'Daftar meja'],
        'diningTable.store' => ['Meja & Area', 'Buat meja'],
        'diningTable.show' => ['Meja & Area', 'Detail meja'],
        'diningTable.update' => ['Meja & Area', 'Perbarui meja'],
        'diningTable.destroy' => ['Meja & Area', 'Hapus meja'],
        'diningTableQr.show' => ['Meja & Area', 'Metadata QR meja'],
        'tables.qr.download' => ['Meja & Area', 'Unduh QR meja (SVG)'],
        'tableSession.summary' => ['Meja & Area', 'Ringkasan sesi meja'],
        'tableSession.open' => ['Meja & Area', 'Buka sesi meja'],
        'tableSession.move' => ['Meja & Area', 'Pindahkan sesi meja'],
        'tableSession.updateStatus' => ['Meja & Area', 'Ubah status meja'],
        'tableSession.close' => ['Meja & Area', 'Tutup sesi meja'],
        'tableSession.forceClose' => ['Meja & Area', 'Tutup paksa sesi meja'],
        'tableGroup.index' => ['Meja & Area', 'Daftar grup meja'],
        'tableGroup.store' => ['Meja & Area', 'Buat grup meja'],
        'tableGroup.show' => ['Meja & Area', 'Detail grup meja'],
        'tableGroup.addTable' => ['Meja & Area', 'Tambahkan meja ke grup'],
        'tableGroup.removeTable' => ['Meja & Area', 'Keluarkan meja dari grup'],
        'tableGroup.dissolve' => ['Meja & Area', 'Bubarkan grup meja'],

        'order.index' => ['Pesanan', 'Daftar pesanan / snapshot POS-KDS'],
        'order.store' => ['Pesanan', 'Buat pesanan'],
        'order.show' => ['Pesanan', 'Detail pesanan'],
        'order.addItems' => ['Pesanan', 'Tambah item ke pesanan'],
        'order.updateStatus' => ['Pesanan', 'Ubah status pesanan'],
        'order.cancel' => ['Pesanan', 'Batalkan pesanan'],
        'billSplit.index' => ['Pesanan', 'Detail split bill'],
        'billSplit.store' => ['Pesanan', 'Buat split bill'],
        'billSplit.destroy' => ['Pesanan', 'Hapus split bill'],
        'sensitiveAction.void' => ['Pesanan', 'Void item pesanan'],
        'sensitiveAction.discount' => ['Pesanan', 'Terapkan diskon pesanan'],
        'sensitiveAction.auditLog' => ['Pesanan', 'Riwayat aksi sensitif per outlet'],

        'payment.index' => ['Pembayaran', 'Daftar pembayaran pesanan'],
        'payment.createQris' => ['Pembayaran', 'Buat QRIS dinamis'],
        'payment.recordManual' => ['Pembayaran', 'Catat pembayaran manual'],
        'payment.refund' => ['Pembayaran', 'Refund pembayaran'],
        'paymentWebhook' => ['Pembayaran', 'Webhook pembayaran gateway'],

        'shift.open' => ['Shift', 'Buka shift'],
        'shift.close' => ['Shift', 'Tutup shift dan rekonsiliasi kas'],
        'shift.active' => ['Shift', 'Shift aktif'],
        'shift.index' => ['Shift', 'Daftar shift'],
        'shift.show' => ['Shift', 'Detail shift'],
        'shift.report_62' => ['Shift', 'Laporan shift'],
        'shift.report_63' => ['Shift', 'Laporan shift (alias)'],

        'report.sales' => ['Laporan', 'Laporan penjualan'],
        'report.menus' => ['Laporan', 'Laporan menu terlaris'],
        'report.categories' => ['Laporan', 'Laporan kategori terlaris'],
        'report.paymentMethods' => ['Laporan', 'Laporan metode pembayaran'],

        'staffUser.roles' => ['Pengguna', 'Daftar role yang dapat ditugaskan'],
        'staffUser.index' => ['Pengguna', 'Daftar akun staff'],
        'staffUser.store' => ['Pengguna', 'Buat akun staff'],
        'staffUser.show' => ['Pengguna', 'Detail akun staff'],
        'staffUser.update' => ['Pengguna', 'Perbarui akun staff'],
        'staffUser.updateRole' => ['Pengguna', 'Ubah role staff'],
        'staffUser.destroy' => ['Pengguna', 'Nonaktifkan akun staff'],

        'serviceRequest.index' => ['Layanan Meja', 'Daftar permintaan layanan'],
        'serviceRequest.update' => ['Layanan Meja', 'Perbarui permintaan layanan'],
        'serviceRequest.cashierInbox' => ['Layanan Meja', 'Inbox kasir'],

        'qrSession.store' => ['QR Publik', 'Buka sesi meja dari QR'],
        'qrOrder.store' => ['QR Publik', 'Buat pesanan dari QR'],
        'qrOrder.addItems' => ['QR Publik', 'Tambah item dari QR'],
        'qrServiceRequest.callWaiter' => ['QR Publik', 'Panggil pelayan dari QR'],
        'qrServiceRequest.requestBill' => ['QR Publik', 'Minta bill dari QR'],
    ];

    /**
     * @var array<int, string>
     */
    private const IDEMPOTENT_OPERATIONS = [
        'order.store',
        'order.addItems',
        'qrOrder.store',
        'qrOrder.addItems',
        'payment.createQris',
        'payment.recordManual',
        'payment.refund',
        'billSplit.store',
        'billSplit.destroy',
    ];

    /**
     * @var array<string, string>
     */
    private const COMPONENT_RESPONSES = [
        'ValidationException' => 'Validasi gagal.',
        'AuthenticationException' => 'Tidak terautentikasi.',
        'AuthorizationException' => 'Tidak memiliki hak akses.',
        'ModelNotFoundException' => 'Data tidak ditemukan pada outlet aktif.',
    ];

    /**
     * @var array<int, string>
     */
    private const RESPONSE_DESCRIPTIONS = [
        '200' => 'Berhasil.',
        '201' => 'Data berhasil dibuat.',
        '204' => 'Tidak ada konten.',
        '400' => 'Permintaan tidak valid.',
        '401' => 'Tidak terautentikasi.',
        '403' => 'Tidak memiliki hak akses.',
        '404' => 'Data tidak ditemukan pada outlet aktif.',
        '409' => 'Konflik status atau sesi.',
        '422' => 'Validasi gagal.',
        '423' => 'Sesi terkunci. Kirim password/PIN untuk unlock.',
        '429' => 'Rate limit terlampaui. Hormati header Retry-After.',
        '500' => 'Kesalahan server.',
        '502' => 'Gateway pembayaran gagal.',
    ];

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        foreach (self::TAGS as $name => $description) {
            $document->tags[] = new Tag($name, $description);
        }

        foreach ($document->components->responses as $name => $response) {
            $description = self::COMPONENT_RESPONSES[class_basename($name)] ?? null;

            if ($description !== null) {
                $response->setDescription($description);
            }
        }

        foreach ($document->paths as $path) {
            foreach ($path->operations as $method => $operation) {
                $key = $this->operationKey($method, $path->path, $operation->operationId);
                [$tag, $summary] = self::OPERATIONS[$key] ?? $this->fallbackMeta($method, $path->path);

                $operation->setTags([$tag]);

                if ($operation->summary === '') {
                    $operation->summary($summary);
                }

                if (in_array($key, self::IDEMPOTENT_OPERATIONS, true)) {
                    $this->addIdempotencyHeader($operation);
                }

                $this->addRateLimitResponse($operation);

                if ($this->isSessionLockProtected($key, $path->path)) {
                    $this->addLockedResponse($operation);
                }

                $this->describeResponses($operation);

                if ($key === 'auth.pinLogin') {
                    $this->describePinLock($operation);
                }
            }
        }
    }

    private function operationKey(string $method, string $path, ?string $operationId): string
    {
        if ($operationId !== null && $operationId !== '') {
            return $operationId;
        }

        return strtoupper($method).' /'.ltrim($path, '/');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function fallbackMeta(string $method, string $path): array
    {
        $segments = explode('/', trim($path, '/'));
        $resource = $segments[0];
        $tag = match ($resource) {
            'auth' => 'Autentikasi & Sesi',
            'qr' => 'QR Publik',
            default => 'Sistem',
        };

        return [$tag, strtoupper($method).' '.$path];
    }

    private function addIdempotencyHeader(Operation $operation): void
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->name === 'Idempotency-Key') {
                return;
            }
        }

        $operation->addParameters([
            Parameter::make('Idempotency-Key', 'header')
                ->required(true)
                ->description('UUID unik per operasi. Request dengan key sama akan memutar ulang respons tanpa membuat data ganda.')
                ->example('550e8400-e29b-41d4-a716-446655440000')
                ->setSchema(Schema::fromType(new StringType)),
        ]);
    }

    private function addRateLimitResponse(Operation $operation): void
    {
        if ($this->hasResponse($operation, 429)) {
            return;
        }

        $operation->addResponse(
            Response::make(429)
                ->setDescription(self::RESPONSE_DESCRIPTIONS['429'])
                ->addHeader('Retry-After', new Header(
                    description: 'Detik sampai request berikutnya boleh dicoba.',
                    schema: Schema::fromType(new StringType),
                )),
        );
    }

    private function addLockedResponse(Operation $operation): void
    {
        if ($this->hasResponse($operation, 423)) {
            return;
        }

        $operation->addResponse(
            Response::make(423)->setDescription(self::RESPONSE_DESCRIPTIONS['423']),
        );
    }

    private function hasResponse(Operation $operation, int $code): bool
    {
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && (int) $response->code === $code) {
                return true;
            }
        }

        return false;
    }

    private function describePinLock(Operation $operation): void
    {
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && (int) $response->code === 423) {
                $response->setDescription('PIN terkunci sementara karena percobaan gagal. Coba lagi setelah locked_until.');
            }
        }
    }

    private function describeResponses(Operation $operation): void
    {
        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response) {
                continue;
            }

            if (trim($response->description) !== '') {
                continue;
            }

            $response->setDescription(
                self::RESPONSE_DESCRIPTIONS[(int) $response->code] ?? 'Response.',
            );
        }
    }

    private function isSessionLockProtected(string $key, string $path): bool
    {
        if (str_starts_with('/'.ltrim($path, '/'), '/qr/')) {
            return false;
        }

        return ! in_array($key, [
            'GET /health',
            'GET /user',
            'auth.login',
            'auth.pinLogin',
            'auth.logout',
            'auth.me',
            'auth.unlock',
            'auth.forgotPassword',
            'auth.resetPassword',
            'paymentWebhook',
        ], true);
    }
}
