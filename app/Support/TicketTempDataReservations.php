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

            $excludedUnitLookup = array_fill_keys(
                TicketVista6Exclusions::equipmentUnitKeys($tempData),
                true
            );
            $excludedPlateLookup = TicketVista6Exclusions::plateLookup($tempData);
            foreach (is_array($tempData['placas'] ?? null) ? $tempData['placas'] : [] as $detailId => $units) {
                if (!is_array($units)) {
                    continue;
                }
                foreach ($units as $unitIndex => $plate) {
                    if (isset($excludedUnitLookup[(string) $detailId . ':' . (string) $unitIndex])) {
                        continue;
                    }
                    self::reservePlate($reserved, $plate);
                }
            }

            foreach (is_array($tempData['vehiculos'] ?? null) ? $tempData['vehiculos'] : [] as $vehicle) {
                if (is_array($vehicle)) {
                    $plate = mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8');
                    if ($plate !== '' && !isset($excludedPlateLookup[$plate])) {
                        self::reservePlate($reserved, $plate);
                    }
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
