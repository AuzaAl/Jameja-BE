<?php

namespace App\Support;

use App\Enums\Station;

/**
 * Nama channel realtime yang menjadi kontrak FE-BE ([09.1]).
 *
 * Channel authorization tetap didefinisikan di routes/channels.php.
 */
final class RealtimeChannels
{
    public const ORDERS = 'outlet.{outletId}.orders';

    public const KDS_KITCHEN = 'outlet.{outletId}.kds.kitchen';

    public const KDS_BAR = 'outlet.{outletId}.kds.bar';

    public const TABLES = 'outlet.{outletId}.tables';

    public const CASHIER = 'outlet.{outletId}.cashier';

    public const WAITER = 'outlet.{outletId}.waiter';

    public static function orders(int $outletId): string
    {
        return 'outlet.'.$outletId.'.orders';
    }

    public static function stationPattern(Station $station): string
    {
        return match ($station) {
            Station::Kitchen => self::KDS_KITCHEN,
            Station::Bar => self::KDS_BAR,
        };
    }

    public static function station(int $outletId, Station $station): string
    {
        return 'outlet.'.$outletId.'.kds.'.$station->value;
    }

    public static function tables(int $outletId): string
    {
        return 'outlet.'.$outletId.'.tables';
    }

    public static function cashier(int $outletId): string
    {
        return 'outlet.'.$outletId.'.cashier';
    }

    public static function waiter(int $outletId): string
    {
        return 'outlet.'.$outletId.'.waiter';
    }

    public static function qrSession(string $qrSessionToken): string
    {
        return 'qr.session.'.$qrSessionToken;
    }

    public static function catalogMenu(): string
    {
        return 'catalog.menu';
    }
}
