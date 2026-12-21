<?php

namespace App\Support;

class TicketVista6Exclusions
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function assignments(array $tempData): array
    {
        $assignments = $tempData['vista6_excluded_assignments'] ?? [];

        return is_array($assignments) ? $assignments : [];
    }

    /**
     * @return array<int, string>
     */
    public static function equipmentUnitKeys(array $tempData): array
    {
        $unitKeys = [];
        foreach (self::assignments($tempData) as $assignment) {
            if (!is_array($assignment) || !is_array($assignment['unit_keys'] ?? null)) {
                continue;
            }

            foreach ($assignment['unit_keys'] as $unitKey) {
                if (is_scalar($unitKey) && trim((string) $unitKey) !== '') {
                    $unitKeys[] = (string) $unitKey;
                }
            }
        }

        return array_values(array_unique($unitKeys));
    }

    /**
     * @return array<string, true>
     */
    public static function plateLookup(array $tempData): array
    {
        $plates = [];
        foreach (self::assignments($tempData) as $key => $assignment) {
            if (is_array($assignment) && trim((string) ($assignment['plate'] ?? '')) !== '') {
                $plates[] = (string) $assignment['plate'];
            } elseif (is_scalar($key)) {
                $parts = explode('|', (string) $key, 2);
                $plates[] = count($parts) === 2 ? $parts[1] : $parts[0];
            }
        }

        foreach (self::equipmentUnitKeys($tempData) as $unitKey) {
            [$detailId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
            $plate = $tempData['placas'][$detailId][$unitIndex] ?? '';
            if (is_scalar($plate)) {
                $plates[] = (string) $plate;
            }
        }

        $lookup = [];
        foreach ($plates as $plate) {
            $normalized = mb_strtoupper(trim((string) $plate), 'UTF-8');
            if ($normalized !== '') {
                $lookup[$normalized] = true;
            }
        }

        return $lookup;
    }

    /**
     * @return array<string, true>
     */
    public static function componentKeyLookup(array $tempData): array
    {
        $lookup = [];
        foreach (self::equipmentUnitKeys($tempData) as $unitKey) {
            [$equipmentId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
            $assignments = $tempData['planes'][$equipmentId][$unitIndex] ?? [];
            foreach (is_array($assignments) ? $assignments : [$assignments] as $assignment) {
                if (!is_scalar($assignment)) {
                    continue;
                }

                [$detailId, $componentIndex] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                if ($detailId !== '' && ctype_digit($componentIndex)) {
                    $lookup[$detailId . ':' . (int) $componentIndex] = true;
                }
            }
        }

        return $lookup;
    }
}
