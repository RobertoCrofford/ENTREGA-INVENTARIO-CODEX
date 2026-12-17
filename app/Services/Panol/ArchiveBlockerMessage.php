<?php

namespace App\Services\Panol;

final class ArchiveBlockerMessage
{
    public static function forCounts(int $loans, int $incidents): string
    {
        $items = [];
        if ($loans > 0) {
            $items[] = $loans.($loans === 1 ? ' préstamo abierto' : ' préstamos abiertos');
        }
        if ($incidents > 0) {
            $items[] = $incidents === 1 ? 'una incidencia pendiente' : $incidents.' incidencias pendientes';
        }
        if ($items === []) {
            return '';
        }

        $instruction = match (true) {
            $loans === 1 && $incidents === 0 => 'Resuélvelo',
            $loans === 0 && $incidents === 1 => 'Resuélvela',
            $loans === 0 => 'Resuélvelas',
            default => 'Resuélvelos',
        };

        return 'Hay '.implode(' y ', $items).'. '.$instruction.' antes de archivar.';
    }
}
