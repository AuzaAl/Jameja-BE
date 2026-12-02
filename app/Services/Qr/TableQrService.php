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
        $baseUrl = rtrim((string) config('qr.base_url'), '/');
        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl.$separator.http_build_query([
            'table' => $table->code,
            'token' => $this->token($table),
        ], '', '&', PHP_QUERY_RFC3986);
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
        $token = Str::uuid()->toString();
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
