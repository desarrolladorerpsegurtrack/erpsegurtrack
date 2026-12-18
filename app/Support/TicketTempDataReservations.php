<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TicketTempDataReservations
{
    /**
     * @return array<string, true>
     */
    public static function reservedPlates(?int $exceptTicketId = null): array
    {
        if (!Schema::hasTable('ticket') || !Schema::hasColumn('ticket', 'temp_data')) {
            return [];
        }

        $query = DB::table('ticket')->whereNotNull('temp_data');
        if (Schema::hasColumn('ticket', 'estado')) {
            $query->whereNotIn(
                DB::raw("LOWER(COALESCE(estado, ''))"),
                ['resuelto', 'cancelado', 'anulado']
            );
        }
        if ($exceptTicketId !== null && Schema::hasColumn('ticket', 'idticket')) {
            $query->where('idticket', '<>', $exceptTicketId);
        }

        return self::reservedPlatesFromTempData($query->get(['temp_data']));
    }

    /**
     * @param iterable<object> $ticketRows
     * @return array<string, true>
     */
    public static function reservedPlatesFromTempData(iterable $ticketRows): array
    {
        $reserved = [];
        foreach ($ticketRows as $ticket) {
            $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            if (!is_array($tempData)) {
                continue;
            }

            $plates = is_array($tempData['placas'] ?? null)
                ? collect($tempData['placas'])->flatten()
                : collect();
            foreach ($plates as $plate) {
                self::reservePlate($reserved, $plate);
            }

            foreach (is_array($tempData['vehiculos'] ?? null) ? $tempData['vehiculos'] : [] as $vehicle) {
                if (is_array($vehicle)) {
                    self::reservePlate($reserved, $vehicle['placa'] ?? '');
                }
            }
        }

        return $reserved;
    }

    private static function reservePlate(array &$reserved, mixed $plate): void
    {
        if (!is_scalar($plate)) {
            return;
        }

        $normalized = mb_strtoupper(trim((string) $plate), 'UTF-8');
        if ($normalized !== '') {
            $reserved[$normalized] = true;
        }
    }
}
