<?php

namespace App\Services\Printing;

/**
 * Menghapus byte kontrol ASCII (C0/DEL, termasuk ESC/GS) dari teks cetak termal.
 */
final class PrintSanitizer
{
    public static function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = preg_replace('/[\r\n\t]+/', ' ', $value) ?? $value;
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $normalized) ?? $normalized;

        return trim($cleaned);
    }
}
