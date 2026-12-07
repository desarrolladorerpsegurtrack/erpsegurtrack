<?php

namespace App\Support;

class TicketAssignmentCategory
{
    public static function forService(?string $type, mixed $usesMobileNetwork): string
    {
        $normalizedType = mb_strtolower(trim((string) $type), 'UTF-8');
        if (str_contains($normalizedType, 'plan')) {
            return 'plan';
        }
        if (str_contains($normalizedType, 'servicio')) {
            return 'servicio';
        }

        $network = mb_strtolower(trim((string) $usesMobileNetwork), 'UTF-8');

        if (\in_array($network, ['s', 'si', 'sí', '1', 'y', 'yes'], true)) {
            return 'producto';
        }

        if (\in_array($network, ['n', 'no', '0'], true) && str_contains($normalizedType, 'sensor')) {
            return 'sensor';
        }

        return 'accesorio';
    }
}
