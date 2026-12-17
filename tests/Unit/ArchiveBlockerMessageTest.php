<?php

namespace Tests\Unit;

use App\Services\Panol\ArchiveBlockerMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArchiveBlockerMessageTest extends TestCase
{
    #[DataProvider('counts')]
    public function test_message_describes_actual_blockers(int $loans, int $incidents, string $expected): void
    {
        self::assertSame($expected, ArchiveBlockerMessage::forCounts($loans, $incidents));
    }

    public static function counts(): array
    {
        return [
            [0, 0, ''],
            [1, 0, 'Hay 1 préstamo abierto. Resuélvelo antes de archivar.'],
            [0, 1, 'Hay una incidencia pendiente. Resuélvela antes de archivar.'],
            [1, 1, 'Hay 1 préstamo abierto y una incidencia pendiente. Resuélvelos antes de archivar.'],
            [2, 0, 'Hay 2 préstamos abiertos. Resuélvelos antes de archivar.'],
            [0, 3, 'Hay 3 incidencias pendientes. Resuélvelas antes de archivar.'],
            [2, 3, 'Hay 2 préstamos abiertos y 3 incidencias pendientes. Resuélvelos antes de archivar.'],
        ];
    }
}
