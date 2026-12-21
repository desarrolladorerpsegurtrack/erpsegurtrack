<?php

namespace App\Support;

use Illuminate\Support\Collection;

final class TicketFlowProgress
{
    private const SEQUENTIAL_VISTA_IDS = [3, 6, 7];

    public static function isComplete(object $rule, array $progress): bool
    {
        return \in_array(
            $progress[(int) $rule->idflujoregla] ?? null,
            ['completado', 'finalizado'],
            true
        );
    }

    public static function hasCompletedRows(array $snapshot): bool
    {
        return (int) ($snapshot['completed'] ?? 0) > 0
            || (int) ($snapshot['persistedCompleted'] ?? 0) > 0;
    }

    public static function canEditCompletedRule(object $rule, Collection $rules, array $progress): bool
    {
        return self::isComplete($rule, $progress)
            && self::isWithinEditWindow($rule, $rules, $progress);
    }

    public static function isWithinEditWindow(object $rule, Collection $rules, array $progress): bool
    {
        $index = $rules->search(
            fn ($candidate) => (int) $candidate->idflujoregla === (int) $rule->idflujoregla
        );
        if ($index === false) {
            return false;
        }

        foreach ($rules->slice($index + 2) as $laterRule) {
            if (self::isComplete($laterRule, $progress)) {
                return false;
            }
        }

        return true;
    }

    public static function isEligible(object $rule, Collection $rules, array $progress): bool
    {
        if (!\in_array((int) $rule->vista_idvista, self::SEQUENTIAL_VISTA_IDS, true)) {
            return true;
        }

        return self::arePreviousRulesComplete($rule, $rules, $progress);
    }

    public static function isAccessoryInstallationEligible(
        object $rule,
        Collection $rules,
        array $progress,
        bool $hasReadyBatch
    ): bool {
        $index = $rules->search(
            fn ($candidate) => (int) $candidate->idflujoregla === (int) $rule->idflujoregla
        );
        if ($index === false) {
            return false;
        }

        if (in_array((int) $rule->vista_idvista, [9, 11], true)) {
            return true;
        }

        foreach ($rules->take($index) as $previousRule) {
            $previousVistaId = (int) $previousRule->vista_idvista;
            $previousProgress = $progress[(int) $previousRule->idflujoregla] ?? null;
            if (self::isComplete($previousRule, $progress)) {
                continue;
            }

            if ($previousVistaId === 8 && $hasReadyBatch) {
                continue;
            }
            if (in_array($previousVistaId, [9, 10, 11], true)
                && $previousProgress === 'parcial') {
                continue;
            }

            return false;
        }

        return true;
    }

    public static function arePreviousRulesComplete(object $rule, Collection $rules, array $progress): bool
    {
        $index = $rules->search(
            fn ($candidate) => (int) $candidate->idflujoregla === (int) $rule->idflujoregla
        );
        if ($index === false) {
            return false;
        }

        foreach ($rules->take($index) as $previousRule) {
            $previousProgress = $progress[(int) $previousRule->idflujoregla] ?? null;
            if (!self::isComplete($previousRule, $progress) && $previousProgress !== 'parcial') {
                return false;
            }
        }

        return true;
    }
}
