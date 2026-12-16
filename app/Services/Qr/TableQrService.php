<?php

namespace App\Services\Qr;

use App\Models\DiningTable;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;

class TableQrService
{
    public function payload(DiningTable $table): string
    {
        $table->loadMissing('outlet');
        $baseUrl = rtrim((string) config('qr.base_url'), '/');
        $frontendOrigin = rtrim((string) config('app.url', 'http://localhost'), '/');

        // Ambil origin dari QR_BASE_URL (default sudah mengarah ke FRONTEND_URL/qr).
        $parsedBase = parse_url($baseUrl);
        if (is_array($parsedBase) && isset($parsedBase['scheme'], $parsedBase['host'])) {
            $port = isset($parsedBase['port']) ? ':'.$parsedBase['port'] : '';
            $frontendOrigin = $parsedBase['scheme'].'://'.$parsedBase['host'].$port;
        }

        $outlet = $table->outlet;
        $outletSlug = $outlet !== null ? $outlet->slug : 'outlet';
        $tableCode = rawurlencode($table->code);

        return sprintf(
            '%s/m/%s/%s?%s',
            $frontendOrigin,
            rawurlencode($outletSlug),
            $tableCode,
            http_build_query([
                'token' => $this->token($table),
            ], '', '&', PHP_QUERY_RFC3986),
        );
    }

    public function svg(DiningTable $table): string
    {
        $size = max(64, (int) config('qr.size', 300));
        $margin = max(0, (int) config('qr.margin', 4));

        $renderer = new ImageRenderer(
            new RendererStyle($size, $margin),
            new SvgImageBackEnd,
        );

        return (new Writer($renderer))->writeString(
            $this->payload($table),
            ecLevel: $this->errorCorrectionLevel((string) config('qr.error_correction_level', 'H')),
        );
    }

    public function fileName(DiningTable $table): string
    {
        return 'qr-meja-'.Str::slug($table->code).'.svg';
    }

    public function token(DiningTable $table): string
    {
        if (is_string($table->qr_token) && $table->qr_token !== '') {
            return $table->qr_token;
        }

        return $this->rotate($table);
    }

    public function rotate(DiningTable $table): string
    {
        $token = Str::lower(Str::random(12));
        $table->forceFill(['qr_token' => $token])->save();

        return $token;
    }

    private function errorCorrectionLevel(string $value): ErrorCorrectionLevel
    {
        return match (strtoupper($value)) {
            'L' => ErrorCorrectionLevel::L(),
            'M' => ErrorCorrectionLevel::M(),
            'Q' => ErrorCorrectionLevel::Q(),
            default => ErrorCorrectionLevel::H(),
        };
    }
}
