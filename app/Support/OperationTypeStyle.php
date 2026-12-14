<?php

namespace App\Support;

final class OperationTypeStyle
{
    public static function inlineStyles(?string $code): string
    {
        $code = mb_strtoupper(trim((string) $code));
        if ($code === '') {
            return '';
        }

        $colors = [
            'NI' => ['#ede9fe', '#6d28d9'],
            'CT' => ['#dbeafe', '#1d4ed8'],
        ];
        [$background, $foreground] = $colors[$code] ?? self::generatedColors($code);

        return "background-color: {$background} !important; color: {$foreground};";
    }

    /**
     * @return array{string, string}
     */
    private static function generatedColors(string $code): array
    {
        $hue = crc32($code) % 360;
        if ($hue < 0) {
            $hue += 360;
        }

        return ["hsl({$hue}, 85%, 90%)", "hsl({$hue}, 70%, 30%)"];
    }
}
