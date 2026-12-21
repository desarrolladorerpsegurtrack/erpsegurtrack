<?php

namespace App\Services;

use App\Support\ServicePeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CxcService
{
    private const BANK_INFORMATION_MAX_LENGTH = 250;
    private const CXC_DESCRIPTION_MAX_LENGTH = 280;
    public const DEACTIVATION_DESCRIPTION_MARKER = 'CAMBIO DE NUMERO(DADO DE BAJA)';

    private const SCHEDULED_DEACTIVATION_REASON = 'Baja prog';
    public const SCHEDULED_DEACTIVATION_MOTIVES = [
        self::SCHEDULED_DEACTIVATION_REASON,
        'Baja fin mes',
        'Baja programada al cierre del mes',
        'Baja programada al finalizar periodo',
    ];
    private const CXC_SERVICE_LINK_TABLE = 'cuentasporcobrar_serviciocliente';
    public const MONTHLY_PRORATION_PRICE_MARKER = 'PRORRATEO MENSUAL';

    public static function formatDeactivationDescription(string $comment, ?string $keepSim = null): string
    {
        $description = trim($comment) !== '' ? trim($comment) : 'Servicio dado de baja';

        if ($keepSim !== null) {
            $description .= ' (Mantener SIM/Número: ' . ($keepSim === 'si' ? 'Sí' : 'No') . ')';
        }

        return $description . ' ' . self::DEACTIVATION_DESCRIPTION_MARKER;
    }

    public static function convertPaymentAmountToDebtCurrency(
        float $paymentAmount,
        float $exchangeRate,
        int $debtCurrencyId,
        int $paymentCurrencyId
    ): float {
        if ($debtCurrencyId <= 0 || $paymentCurrencyId <= 0 || $debtCurrencyId === $paymentCurrencyId) {
            throw new \RuntimeException('La moneda de pago debe ser distinta a la moneda de la deuda.');
        }
        if ($exchangeRate <= 0) {
            throw new \RuntimeException('Debe indicar un tipo de cambio válido.');
        }

        $currencies = DB::table('moneda')
            ->whereIn('idmoneda', [$debtCurrencyId, $paymentCurrencyId])
            ->get(['idmoneda', 'detalle', 'simbolo'])
            ->keyBy('idmoneda');
        $debtCurrency = $currencies->get($debtCurrencyId);
        $paymentCurrency = $currencies->get($paymentCurrencyId);
        if (!$debtCurrency || !$paymentCurrency) {
            throw new \RuntimeException('No se encontraron las monedas seleccionadas.');
        }

        $isSol = static function (object $currency): bool {
            $description = Str::ascii(mb_strtolower((string) ($currency->detalle ?? ''), 'UTF-8'));
            $symbol = Str::ascii(mb_strtolower(trim((string) ($currency->simbolo ?? '')), 'UTF-8'));

            return in_array($symbol, ['s/', 's/.', 's'], true)
                || preg_match('/\bsol(es)?\b|\bpen\b/i', $description) === 1;
        };

        $convertedAmount = $isSol($paymentCurrency)
            ? $paymentAmount / $exchangeRate
            : $paymentAmount * $exchangeRate;

        return round($convertedAmount, 2);
    }

    public function darDeBajaServicios(
        array $serviceIds,
        string $mode,
        string $comment,
        string $keepSim,
        string $user,
        ?Carbon $today = null
    ): int {
        $today ??= Carbon::today();
        $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));

        return DB::transaction(function () use ($serviceIds, $mode, $comment, $keepSim, $user, $today): int {
            $processed = 0;
            foreach (DB::table('serviciocliente')->whereIn('idservicioCliente', $serviceIds)->lockForUpdate()->get() as $service) {
                if (strtolower((string) $service->estado) !== 'activo') {
                    continue;
                }
                $serviceEnd = $mode === 'periodo'
                    ? $today->copy()->endOfMonth()->startOfDay()
                    : $today->copy()->startOfDay();
                $deactivationEnd = $today->toDateString();
                if ($mode === 'ahora') {
                    $lastChargedPeriodEnd = $this->adjustChargesForImmediateDeactivation($service, $today);
                        $deactivationEnd = $this->immediateServiceEndDate($today, $lastChargedPeriodEnd);
                } else {
                    $this->assertServiceCanBeDeactivated($service, $serviceEnd, false, $today);
                    $this->adjustOpenChargesForServiceDeactivation(
                        $service,
                        $serviceEnd,
                        false,
                        false,
                        $serviceEnd,
                        $today
                    );
                    $lastChargedPeriodEnd = null;
                }

                if ($mode === 'periodo') {
                    $this->scheduleServiceDeactivation($service, $serviceEnd, $today, $comment, $keepSim, $user);
                } else {
                    $this->deactivateService(
                        $service,
                        $comment,
                        $keepSim,
                        $user,
                        $deactivationEnd
                    );
                }

                $processed++;
            }

            return $processed;
        });
    }

    public function adjustOpenChargesForImmediateServiceDeactivation(
        object $service,
        ?Carbon $today = null
    ): string {
        $today ??= Carbon::today();
        $lastChargedPeriodEnd = $this->adjustChargesForImmediateDeactivation($service, $today);
        return $this->immediateServiceEndDate($today, $lastChargedPeriodEnd);
    }

    private function immediateServiceEndDate(
        Carbon $today,
        ?Carbon $lastChargedPeriodEnd
    ): string {
        return ($lastChargedPeriodEnd ?? $today->copy()->startOfDay())->toDateString();
    }

    private function adjustChargesForImmediateDeactivation(object $service, Carbon $today): ?Carbon
    {
        $serviceEnd = $today->copy()->startOfDay();
        $lastChargedPeriodEnd = $this->latestChargedServicePeriodEnd($service, $today);
        $this->assertServiceCanBeDeactivated(
            $service,
            $lastChargedPeriodEnd ?? $serviceEnd,
            $lastChargedPeriodEnd === null
        );
        $chargeBoundary = $lastChargedPeriodEnd ?? Carbon::create(1900, 1, 1);
        $this->adjustOpenChargesForServiceDeactivation(
            $service,
            $serviceEnd,
            true,
            false,
            $chargeBoundary
        );

        return $lastChargedPeriodEnd;
    }

    private function latestChargedServicePeriodEnd(object $service, Carbon $asOf): ?Carbon
    {
        $columns = [
            'idcuentasPorCobrar',
            'descripcion',
            'fechaCancelacion',
            'estado',
            'docReferencia',
            'montoOriginal',
            'montoActual',
        ];
        $hasInvoiceFile = Schema::hasColumn('cuentasporcobrar', 'docFactura');
        if ($hasInvoiceFile) {
            $columns[] = 'docFactura';
        }

        $serviceId = (int) $service->idservicioCliente;
        $linkedChargeIds = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            ? DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('servicioCliente_idservicioCliente', $serviceId)
                ->pluck('cuentasPorCobrar_idcuentasPorCobrar')
                ->map(fn($id): int => (int) $id)
                ->all()
            : [];
        $charges = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->where(function ($query) use ($linkedChargeIds, $serviceId): void {
                if ($linkedChargeIds !== []) {
                    $query->whereIn('idcuentasPorCobrar', $linkedChargeIds)
                        ->orWhere('descripcion', 'like', '%SC-' . $serviceId . '%');
                } else {
                    $query->where('descripcion', 'like', '%SC-' . $serviceId . '%');
                }
            })
            ->get($columns);
        $linkedChargeLookup = array_fill_keys($linkedChargeIds, true);
        $latestEnd = null;

        foreach ($charges as $charge) {
            $isLinked = isset($linkedChargeLookup[(int) $charge->idcuentasPorCobrar]);
            $hasServiceMarker = preg_match('/SC-([0-9,]+)/', (string) $charge->descripcion, $matches) === 1
                && in_array($serviceId, array_map('intval', explode(',', $matches[1])), true);
            if (!$isLinked && !$hasServiceMarker) {
                continue;
            }

            $period = $this->periodFromDescription((string) $charge->descripcion);
            $periodEnd = $charge->fechaCancelacion ?? ($period[1] ?? null);
            if (!$periodEnd) {
                continue;
            }
            $periodEnd = Carbon::parse($periodEnd)->startOfDay();
            $periodStart = isset($period[0]) ? Carbon::parse($period[0])->startOfDay() : null;
            $asOfDate = $asOf->copy()->startOfDay();
            $isCurrentCycle = $periodStart !== null
                && $periodStart->lte($asOfDate)
                && $periodEnd->gte($asOfDate);
            if ($periodEnd->gt($asOfDate) && !$isCurrentCycle) {
                continue;
            }

            if ($this->isUnmanagedPendingCharge($charge, $hasInvoiceFile)) {
                continue;
            }

            if ($latestEnd === null || $periodEnd->gt($latestEnd)) {
                $latestEnd = $periodEnd;
            }
        }

        return $latestEnd;
    }

    private function scheduledDeactivationHistories(): Collection
    {
        if (!Schema::hasTable('historial_servicio')) {
            return collect();
        }

        $latestHistoryIds = DB::table('historial_servicio')
            ->whereIn('motivo', self::SCHEDULED_DEACTIVATION_MOTIVES)
            ->selectRaw('MAX(idhistorial_servicio)')
            ->groupBy('servicioCliente_idservicioCliente');

        return DB::table('historial_servicio')
            ->whereIn('idhistorial_servicio', $latestHistoryIds)
            ->orderBy('idhistorial_servicio')
            ->get([
                'idhistorial_servicio',
                'servicioCliente_idservicioCliente',
                'usuario_usuario',
                'descripcion',
                'fecha_accion',
                'motivo',
            ]);
    }

    private function isLatestScheduledDeactivation(int $serviceId, int $historyId): bool
    {
        if (!Schema::hasTable('historial_servicio')) {
            return false;
        }

        $latestHistory = DB::table('historial_servicio')
            ->where('servicioCliente_idservicioCliente', $serviceId)
            ->whereIn('motivo', self::SCHEDULED_DEACTIVATION_MOTIVES)
            ->orderByDesc('idhistorial_servicio')
            ->value('idhistorial_servicio');

        return $latestHistory !== null && (int) $latestHistory === $historyId;
    }

    private function scheduledDeactivationEndDates(array $serviceIds): array
    {
        if ($serviceIds === [] || !Schema::hasTable('historial_servicio')) {
            return [];
        }

        $histories = $this->scheduledDeactivationHistories();
        if ($histories->isEmpty()) {
            return [];
        }

        $services = DB::table('serviciocliente')
            ->whereIn('idservicioCliente', array_intersect(
                $serviceIds,
                $histories->pluck('servicioCliente_idservicioCliente')->map(fn($id): int => (int) $id)->all()
            ))
            ->whereRaw('LOWER(COALESCE(estado, "")) = ?', ['activo'])
            ->get(['idservicioCliente'])
            ->keyBy('idservicioCliente');

        return $histories
            ->filter(fn(object $history): bool => $services->has((int) $history->servicioCliente_idservicioCliente))
            ->mapWithKeys(function (object $history): array {
                $serviceId = (int) $history->servicioCliente_idservicioCliente;
                $scheduledEnd = Carbon::parse($history->fecha_accion)->endOfMonth();

                return [$serviceId => $scheduledEnd->toDateString()];
            })
            ->all();
    }

    private function assertServiceCanBeDeactivated(
        object $service,
        ?Carbon $chargeBoundary = null,
        bool $includeBoundary = true,
        ?Carbon $preserveCycleAt = null
    ): void
    {
        $serviceEnd = !empty($service->fecheVencimiento)
            ? Carbon::parse($service->fecheVencimiento)->toDateString()
            : null;
        $chargeBoundary = $chargeBoundary?->toDateString() ?? $serviceEnd;
        if (!$chargeBoundary) {
            return;
        }

        $columns = [
            'idcuentasPorCobrar',
            'descripcion',
            'fechaCancelacion',
            'estado',
            'docReferencia',
            'montoOriginal',
            'montoActual',
        ];
        $hasInvoiceFile = Schema::hasColumn('cuentasporcobrar', 'docFactura');
        if ($hasInvoiceFile) {
            $columns[] = 'docFactura';
        }
        $charges = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->get($columns);

        foreach ($charges as $charge) {
            $serviceIds = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
                ? DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->pluck('servicioCliente_idservicioCliente')
                    ->map(fn($id): int => (int) $id)
                    ->all()
                : [];
            if ($serviceIds === [] && preg_match('/SC-([0-9,]+)/', (string) $charge->descripcion, $matches) === 1) {
                $serviceIds = array_values(array_unique(array_map('intval', explode(',', $matches[1]))));
            }
            if (!in_array((int) $service->idservicioCliente, $serviceIds, true)) {
                continue;
            }

            $period = $this->periodFromDescription((string) $charge->descripcion);
            $chargeEnd = $charge->fechaCancelacion ?? ($period[1] ?? null);
            $chargeEndDate = $chargeEnd ? Carbon::parse($chargeEnd)->toDateString() : null;
            $chargeStartDate = $period[0] ?? null;
            if (
                $preserveCycleAt !== null
                && $chargeStartDate !== null
                && $chargeStartDate <= $preserveCycleAt->toDateString()
                && $chargeEndDate !== null
                && $chargeEndDate >= $preserveCycleAt->toDateString()
            ) {
                continue;
            }
            if (
                !$chargeEndDate
                || ($includeBoundary ? $chargeEndDate < $chargeBoundary : $chargeEndDate <= $chargeBoundary)
            ) {
                continue;
            }

            $state = Str::upper(Str::ascii(trim((string) $charge->estado)));
            if (in_array($state, ['3', 'CANCELADO'], true) && (float) $charge->montoActual <= 0.005) {
                continue;
            }

            if (!$this->isUnmanagedPendingCharge($charge, $hasInvoiceFile)) {
                throw new \RuntimeException(
                    'No se puede dar de baja el servicio porque tiene una CXC facturada o con pagos/gestiones registradas.'
                );
            }
        }
    }

    private function isUnmanagedPendingCharge(object $charge, bool $hasInvoiceFile): bool
    {
        $state = Str::upper(Str::ascii(trim((string) $charge->estado)));
        $hasPaymentDateColumn = Schema::hasTable('detallecxc')
            && Schema::hasColumn('detallecxc', 'fechaPago');
        $hasBankIdColumn = Schema::hasTable('detallecxc')
            && Schema::hasColumn('detallecxc', 'bancos_idbancos');
        $hasPaymentActivity = Schema::hasTable('detallecxc')
            && ($hasPaymentDateColumn || $hasBankIdColumn)
            && DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->where(function ($query) use ($hasPaymentDateColumn, $hasBankIdColumn): void {
                    if ($hasPaymentDateColumn) {
                        $query->whereNotNull('fechaPago');
                    }
                    if ($hasBankIdColumn) {
                        $method = $hasPaymentDateColumn ? 'orWhereNotNull' : 'whereNotNull';
                        $query->{$method}('bancos_idbancos');
                    }
                })
                ->exists();
        $hasCreditNoteApplication = Schema::hasTable('nota_credito_aplicacion')
            && DB::table('nota_credito_aplicacion')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->where('estado', '1')
                ->exists();
        $hasInvoiceReference = trim((string) ($charge->docReferencia ?? '')) !== ''
            || ($hasInvoiceFile && trim((string) ($charge->docFactura ?? '')) !== '');

        return in_array($state, ['1', '4', 'PENDIENTE', 'VENCIDO'], true)
            && !$hasInvoiceReference
            && abs((float) $charge->montoOriginal - (float) $charge->montoActual) <= 0.005
            && !$hasPaymentActivity
            && !$hasCreditNoteApplication;
    }

    public function procesarBajasProgramadas(?Carbon $today = null): int
    {
        $today ??= Carbon::today();
        $processed = 0;
        foreach ($this->scheduledDeactivationHistories() as $history) {
            $service = DB::table('serviciocliente')
                ->where('idservicioCliente', $history->servicioCliente_idservicioCliente)
                ->whereRaw('LOWER(COALESCE(estado, "")) = ?', ['activo'])
                ->first();
            if (!$service) {
                continue;
            }
            $scheduledEnd = Carbon::parse($history->fecha_accion)->endOfMonth()->startOfDay();
            $cutoffNotReached = $scheduledEnd->gte($today->copy()->startOfDay());

            $deactivated = DB::transaction(function () use (
                $service,
                $history,
                $scheduledEnd,
                $cutoffNotReached
            ): bool {
                $lockedService = DB::table('serviciocliente')
                    ->where('idservicioCliente', $service->idservicioCliente)
                    ->lockForUpdate()
                    ->first();
                if (!$lockedService || strtolower((string) $lockedService->estado) !== 'activo') {
                    return false;
                }
                if (!$this->isLatestScheduledDeactivation((int) $lockedService->idservicioCliente, (int) $history->idhistorial_servicio)) {
                    return false;
                }

                $requestedAt = Carbon::parse($history->fecha_accion);
                DB::table('serviciocliente')
                    ->where('idservicioCliente', $lockedService->idservicioCliente)
                    ->update(['fecheVencimiento' => $scheduledEnd->toDateString()]);
                $lockedService->fecheVencimiento = $scheduledEnd->toDateString();
                $this->adjustOpenChargesForServiceDeactivation(
                    $lockedService,
                    $scheduledEnd,
                    !$cutoffNotReached,
                    false,
                    $scheduledEnd,
                    $cutoffNotReached ? $requestedAt : null
                );
                if ($cutoffNotReached) {
                    return false;
                }

                $description = (string) ($history->descripcion ?? '');
                $description = preg_replace(
                    '/\s+' . preg_quote(self::DEACTIVATION_DESCRIPTION_MARKER, '/') . '$/u',
                    '',
                    trim($description)
                ) ?? trim($description);
                $comment = preg_replace('/\s+\(Mantener SIM\/Número: (Sí|No)\)$/u', '', $description) ?? $description;
                preg_match('/\(Mantener SIM\/Número: (Sí|No)\)$/u', $description, $keepSimMatch);
                $this->deactivateService(
                    $lockedService,
                    $comment,
                    isset($keepSimMatch[1]) && $keepSimMatch[1] === 'No' ? 'no' : 'si',
                    (string) ($history->usuario_usuario ?? 'anonimo')
                );

                return true;
            });
            if ($deactivated) {
                $processed++;
            }
        }

        return $processed;
    }

    private function scheduleServiceDeactivation(
        object $service,
        Carbon $serviceEnd,
        Carbon $requestedAt,
        string $comment,
        string $keepSim,
        string $user
    ): void
    {
        if ($serviceEnd->toDateString() !== $requestedAt->copy()->endOfMonth()->toDateString()) {
            throw new \RuntimeException('La fecha de baja programada debe coincidir con el fin del mes solicitado.');
        }

        $hardwareInfo = $this->serviceDeviceInfo((int) $service->idservicioCliente);
        DB::table('historial_servicio')->insert([
            'usuario_usuario' => $user,
            'serv_usuario' => $user,
            'servicioCliente_idservicioCliente' => $service->idservicioCliente,
            'fecha_accion' => Carbon::now()
                ->setDate($requestedAt->year, $requestedAt->month, $requestedAt->day)
                ->format('Y-m-d H:i:s'),
            'motivo' => self::SCHEDULED_DEACTIVATION_REASON,
            'descripcion' => self::formatDeactivationDescription($comment, $keepSim),
            'doc_referencia' => $service->docReferencia ?? null,
            'dispositivo' => $hardwareInfo['device_id'],
            'numerotelefono' => $hardwareInfo['phone_number'],
        ]);
        DB::table('serviciocliente')
            ->where('idservicioCliente', $service->idservicioCliente)
            ->update(['fecheVencimiento' => $serviceEnd->toDateString()]);
    }

    private function serviceDeviceInfo(int $serviceId): array
    {
        $deviceInfo = Schema::hasTable('detalle_serviciodispositivo')
            ? DB::table('detalle_serviciodispositivo')
                ->where('servicioCliente_idservicioCliente', $serviceId)
                ->orderByDesc('iddetalle_serviciodispositivo')
                ->first()
            : null;
        $deviceId = $deviceInfo->dispositivoCliente_iddispositivoCliente ?? null;
        $phoneNumber = $deviceId && Schema::hasTable('detnumerosdispositivo')
            ? DB::table('detnumerosdispositivo')
                ->where('dispositivoCliente_iddispositivoCliente', $deviceId)
                ->orderByDesc('fechaAsignacion')
                ->value('numeroTelefonico_numeroTelefonico')
            : null;

        return [
            'device_id' => $deviceId,
            'phone_number' => $phoneNumber,
        ];
    }

    private function deactivateService(
        object $service,
        string $comment,
        string $keepSim,
        string $user,
        ?string $serviceEndDate = null
    ): void
    {
        $serviceId = (int) $service->idservicioCliente;
        $serviceUpdates = ['estado' => 'inactivo'];
        if ($serviceEndDate !== null) {
            $serviceUpdates['fecheVencimiento'] = $serviceEndDate;
        }
        DB::table('serviciocliente')->where('idservicioCliente', $serviceId)->update($serviceUpdates);

        $hardwareInfo = $this->serviceDeviceInfo($serviceId);
        $deviceId = $hardwareInfo['device_id'];
        $phoneNumber = $hardwareInfo['phone_number'];

        if ($deviceId) {
            DB::table('dispositivocliente')
                ->where('iddispositivoCliente', $deviceId)
                ->update(['estado' => '0', 'fechaBaja' => Carbon::now()->format('Y-m-d H:i:s')]);

            $stockDevice = DB::table('elementoalmacen')->where('imei', $deviceId)->first();
            if ($stockDevice) {
                DB::table('elementoalmacen')
                    ->where('imei', $deviceId)
                    ->update(['estado' => $this->stateAfterServiceDeactivation((int) $stockDevice->estado)]);
            }
        }

        if ($phoneNumber) {
            $activeSimPair = DB::table('detallesimcard')
                ->where('numeroTelefonico_numeroTelefonico', $phoneNumber)
                ->where('estado', '0')
                ->first();
            if ($keepSim === 'no') {
                if ($activeSimPair) {
                    DB::table('detallesimcard')
                        ->where('iddetalleSimCard', $activeSimPair->iddetalleSimCard)
                        ->update(['estado' => '1']);
                    DB::table('simcard')
                        ->where('idsimCard', $activeSimPair->simCard_idsimCard)
                        ->where('estado', '!=', '0')
                        ->update(['estado' => '1']);
                }
                DB::table('numerotelefonico')
                    ->where('numeroTelefonico', $phoneNumber)
                    ->where('estado', '!=', '0')
                    ->update(['estado' => '1']);
            } else {
                DB::table('numerotelefonico')
                    ->where('numeroTelefonico', $phoneNumber)
                    ->where('estado', '!=', '0')
                    ->update(['estado' => '2']);
                if ($activeSimPair) {
                    DB::table('simcard')
                        ->where('idsimCard', $activeSimPair->simCard_idsimCard)
                        ->where('estado', '!=', '0')
                        ->update(['estado' => '2']);
                }
            }

            if ($deviceId) {
                DB::table('detnumerosdispositivo')
                    ->where('dispositivoCliente_iddispositivoCliente', $deviceId)
                    ->where('numeroTelefonico_numeroTelefonico', $phoneNumber)
                    ->delete();
            }
        }

        DB::table('historial_servicio')->insert([
            'usuario_usuario' => $user,
            'serv_usuario' => $user,
            'servicioCliente_idservicioCliente' => $serviceId,
            'fecha_accion' => Carbon::now()->format('Y-m-d H:i:s'),
            'motivo' => 'Dado de baja',
            'descripcion' => self::formatDeactivationDescription($comment, $keepSim),
            'doc_referencia' => $service->docReferencia ?? null,
            'dispositivo' => $deviceId,
            'numerotelefono' => $phoneNumber,
        ]);
    }

    public function adjustOpenChargesForServiceDeactivation(
        object $service,
        Carbon $serviceEnd,
        bool $includeServiceEnd,
        bool $includePastCharges = false,
        ?Carbon $chargeBoundary = null,
        ?Carbon $preserveCycleAt = null
    ): void
    {
        $openStates = ['1', '2', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito'];
        $servicePeriodEnd = !empty($service->fecheVencimiento)
            ? Carbon::parse($service->fecheVencimiento)->toDateString()
            : null;
        $chargeBoundary = $chargeBoundary?->toDateString()
            ?? $servicePeriodEnd
            ?? $serviceEnd->toDateString();
        $charges = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->whereIn('estado', $openStates)
            ->whereRaw('montoActual = montoOriginal')
            ->whereNull('docReferencia')
            ->when($chargeBoundary !== null, function ($query) use ($chargeBoundary, $includePastCharges, $includeServiceEnd): void {
                $query->where(function ($periodQuery) use ($chargeBoundary, $includePastCharges, $includeServiceEnd): void {
                    $operator = $includePastCharges || $includeServiceEnd ? '>=' : '>';
                    $periodQuery->whereDate('fechaCancelacion', $operator, $chargeBoundary)
                        ->orWhereNull('fechaCancelacion');
                });
            })
            ->lockForUpdate()
            ->get();
        $hasInvoiceFile = Schema::hasColumn('cuentasporcobrar', 'docFactura');

        foreach ($charges as $charge) {
            if ($hasInvoiceFile && trim((string) ($charge->docFactura ?? '')) !== '') {
                continue;
            }
            $serviceIds = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
                ? DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->pluck('servicioCliente_idservicioCliente')
                    ->map(fn($id): int => (int) $id)
                    ->all()
                : [];
            if ($serviceIds === []) {
                if (preg_match('/SC-([0-9,]+)/', (string) $charge->descripcion, $matches) !== 1) {
                    continue;
                }
                $serviceIds = array_values(array_unique(array_map('intval', explode(',', $matches[1]))));
            }
            if (!in_array((int) $service->idservicioCliente, $serviceIds, true)) {
                continue;
            }
            $period = $this->periodFromDescription((string) $charge->descripcion);
            $chargePeriodEnd = $charge->fechaCancelacion
                ? Carbon::parse($charge->fechaCancelacion)->toDateString()
                : ($period[1] ?? null);
            if (!$chargeBoundary || !$chargePeriodEnd) {
                continue;
            }
            if (
                $preserveCycleAt !== null
                && isset($period[0])
                && $period[0] <= $preserveCycleAt->toDateString()
                && isset($period[1])
                && $period[1] >= $preserveCycleAt->toDateString()
            ) {
                continue;
            }
            if ($includePastCharges) {
                if ($chargePeriodEnd < $chargeBoundary) {
                    continue;
                }
            } elseif ($includeServiceEnd ? $chargePeriodEnd < $chargeBoundary : $chargePeriodEnd <= $chargeBoundary) {
                continue;
            }

            $hasPaymentDateColumn = Schema::hasTable('detallecxc')
                && Schema::hasColumn('detallecxc', 'fechaPago');
            $hasBankIdColumn = Schema::hasTable('detallecxc')
                && Schema::hasColumn('detallecxc', 'bancos_idbancos');
            $hasPaymentOrMovement = Schema::hasTable('detallecxc')
                && ($hasPaymentDateColumn || $hasBankIdColumn)
                && DB::table('detallecxc')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->where(function ($query) use ($hasPaymentDateColumn, $hasBankIdColumn): void {
                        if ($hasPaymentDateColumn) {
                            $query->whereNotNull('fechaPago');
                        }
                        if ($hasBankIdColumn) {
                            $method = $hasPaymentDateColumn ? 'orWhereNotNull' : 'whereNotNull';
                            $query->{$method}('bancos_idbancos');
                        }
                    })
                    ->exists();
            $hasCreditNoteApplication = Schema::hasTable('nota_credito_aplicacion')
                && DB::table('nota_credito_aplicacion')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->where('estado', '1')
                    ->exists();
            if ($hasPaymentOrMovement || $hasCreditNoteApplication) {
                continue;
            }

            $remainingIds = array_values(array_filter($serviceIds, fn(int $id): bool => $id !== (int) $service->idservicioCliente));
            $remainingServices = $remainingIds === []
                ? collect()
                : DB::table('serviciocliente')
                    ->whereIn('idservicioCliente', $remainingIds)
                    ->whereRaw('LOWER(COALESCE(estado, "")) = ?', ['activo'])
                    ->where('moneda_idmoneda', $service->moneda_idmoneda)
                    ->get(['idservicioCliente', 'monto']);
            $period = $this->periodFromDescription((string) $charge->descripcion);
            $chargeEnd = $charge->fechaCancelacion
                ? Carbon::parse($charge->fechaCancelacion)->startOfDay()
                : (isset($period[1]) ? Carbon::parse($period[1])->startOfDay() : null);
            $scheduledEnds = $this->scheduledDeactivationEndDates(
                $remainingServices->pluck('idservicioCliente')->map(fn($id): int => (int) $id)->all()
            );
            $remainingServices = $remainingServices->filter(function (object $remaining) use ($chargeEnd, $scheduledEnds): bool {
                $scheduledEnd = $scheduledEnds[(int) $remaining->idservicioCliente] ?? null;
                if (!$chargeEnd || !$scheduledEnd) {
                    return true;
                }

                return Carbon::parse($scheduledEnd)->startOfDay()->gte($chargeEnd);
            });
            $remainingIds = $remainingServices->pluck('idservicioCliente')->map(fn($id): int => (int) $id)->all();
            $remainingAmount = round((float) $remainingServices->sum('monto'), 2);
            if ($remainingIds === []) {
                if (Schema::hasTable('detallecxc')) {
                    DB::table('detallecxc')
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                        ->delete();
                }
                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                        ->delete();
                }
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->delete();
                continue;
            }

            if ($remainingAmount <= 0) {
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->update(['estado' => 'CANCELADO', 'montoActual' => 0]);
                continue;
            }

            if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                    ->where('servicioCliente_idservicioCliente', $service->idservicioCliente)
                    ->delete();
            }

            $description = (string) $charge->descripcion;
            $range = preg_match('/\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4}/', $description, $rangeMatch)
                ? $rangeMatch[0]
                : '';
            $prefix = $range !== '' ? mb_substr($description, 0, mb_strpos($description, $range, 0, 'UTF-8'), 'UTF-8') : '';
            $newDescription = mb_substr(
                $prefix . $range . ' SC-' . implode(',', $remainingIds),
                0,
                50
            );
            $newBalance = max(0, round((float) $charge->montoActual - (float) $service->monto, 2));
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->update([
                    'descripcion' => $newDescription,
                    'montoOriginal' => $remainingAmount,
                    'montoActual' => min($newBalance, $remainingAmount),
                ]);
        }
    }

    public function limpiarCxcsServiciosInactivos(bool $execute = false): array
    {
        $openStates = [
            '1',
            '2',
            '4',
            'NUEVO',
            'PagoCredito',
            'Pendiente cuota crédito',
            'PENDIENTE',
            'VENCIDO',
            'Pendiente Pago parcial',
            'Pendiente a credito',
        ];

        return DB::transaction(function () use ($execute, $openStates): array {
            $inactiveServices = DB::table('serviciocliente')
                ->whereRaw('LOWER(COALESCE(estado, "")) = ?', ['inactivo'])
                ->lockForUpdate()
                ->get(['idservicioCliente']);
            $inactiveIds = $inactiveServices->pluck('idservicioCliente')
                ->map(fn($id): int => (int) $id)
                ->all();
            $summary = [
                'inactive_services' => \count($inactiveIds),
                'reviewed' => 0,
                'protected' => 0,
                'ambiguous' => 0,
                'ambiguous_ids' => [],
                'would_delete' => 0,
                'would_update' => 0,
                'deleted' => 0,
                'updated' => 0,
            ];
            if ($inactiveIds === []) {
                return $summary;
            }

            $candidateIds = [];
            if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                foreach (array_chunk($inactiveIds, 100) as $serviceIdChunk) {
                    $candidateIds = array_merge(
                        $candidateIds,
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->whereIn('servicioCliente_idservicioCliente', $serviceIdChunk)
                            ->pluck('cuentasPorCobrar_idcuentasPorCobrar')
                            ->map(fn($id): int => (int) $id)
                            ->all()
                    );
                }
            }
            foreach (array_chunk($inactiveIds, 100) as $serviceIdChunk) {
                $descriptionCandidates = DB::table('cuentasporcobrar')
                    ->where(function ($query) use ($serviceIdChunk): void {
                        foreach ($serviceIdChunk as $serviceId) {
                            $query->orWhere('descripcion', 'like', '%SC-' . $serviceId . '%');
                        }
                    })
                    ->pluck('idcuentasPorCobrar')
                    ->map(fn($id): int => (int) $id)
                    ->all();
                $candidateIds = array_merge($candidateIds, $descriptionCandidates);
            }
            $candidateIds = array_values(array_unique($candidateIds));
            if ($candidateIds === []) {
                return $summary;
            }

            $chargeColumns = [
                'idcuentasPorCobrar',
                'descripcion',
                'fechaCancelacion',
                'estado',
                'docReferencia',
                'montoOriginal',
                'montoActual',
                'cliente_idcliente',
                'moneda_idmoneda',
            ];
            $hasInvoiceFile = Schema::hasColumn('cuentasporcobrar', 'docFactura');
            if ($hasInvoiceFile) {
                $chargeColumns[] = 'docFactura';
            }
            $charges = collect();
            foreach (array_chunk($candidateIds, 500) as $candidateIdChunk) {
                $charges = $charges->concat(
                    DB::table('cuentasporcobrar')
                        ->whereIn('idcuentasPorCobrar', $candidateIdChunk)
                        ->whereIn('estado', $openStates)
                        ->lockForUpdate()
                        ->get($chargeColumns)
                );
            }
            if ($charges->isEmpty()) {
                return $summary;
            }

            $linksByCharge = [];
            $linkAmountsByCharge = [];
            if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                $linkColumns = [
                    'cuentasPorCobrar_idcuentasPorCobrar',
                    'servicioCliente_idservicioCliente',
                ];
                $hasLinkedServiceAmount = Schema::hasColumn(self::CXC_SERVICE_LINK_TABLE, 'montoServicio');
                if ($hasLinkedServiceAmount) {
                    $linkColumns[] = 'montoServicio';
                }
                foreach (array_chunk($charges->pluck('idcuentasPorCobrar')->all(), 500) as $chargeIdChunk) {
                    foreach (DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->whereIn('cuentasPorCobrar_idcuentasPorCobrar', $chargeIdChunk)
                        ->get($linkColumns) as $link) {
                        $chargeId = (int) $link->cuentasPorCobrar_idcuentasPorCobrar;
                        $serviceId = (int) $link->servicioCliente_idservicioCliente;
                        $linksByCharge[$chargeId][] = $serviceId;
                        if ($hasLinkedServiceAmount && $link->montoServicio !== null) {
                            $linkAmountsByCharge[$chargeId][$serviceId] = (float) $link->montoServicio;
                        }
                    }
                }
            }

            $serviceIdsByCharge = [];
            $allServiceIds = [];
            foreach ($charges as $charge) {
                $chargeId = (int) $charge->idcuentasPorCobrar;
                $serviceIds = $linksByCharge[$chargeId] ?? [];
                if ($serviceIds === []) {
                    preg_match('/SC-([0-9,]+)/', (string) $charge->descripcion, $matches);
                    $serviceIds = isset($matches[1])
                        ? array_values(array_unique(array_filter(array_map('intval', explode(',', $matches[1])))))
                        : [];
                }
                $serviceIdsByCharge[$chargeId] = $serviceIds;
                $allServiceIds = array_merge($allServiceIds, $serviceIds);
            }
            $allServiceIds = array_values(array_unique($allServiceIds));
            $servicesById = collect();
            foreach (array_chunk($allServiceIds, 500) as $serviceIdChunk) {
                foreach (DB::table('serviciocliente')
                    ->whereIn('idservicioCliente', $serviceIdChunk)
                    ->lockForUpdate()
                    ->get(['idservicioCliente', 'estado', 'moneda_idmoneda', 'monto']) as $relatedService) {
                    $servicesById->put((int) $relatedService->idservicioCliente, $relatedService);
                }
            }
            $inactiveLookup = array_fill_keys($inactiveIds, true);

            foreach ($charges as $charge) {
                $chargeId = (int) $charge->idcuentasPorCobrar;
                $serviceIds = $serviceIdsByCharge[$chargeId] ?? [];
                $inactiveChargeServiceIds = array_values(array_filter(
                    $serviceIds,
                    fn(int $serviceId): bool => isset($inactiveLookup[$serviceId])
                ));
                if ($inactiveChargeServiceIds === []) {
                    continue;
                }
                $summary['reviewed']++;

                if (
                    trim((string) $charge->docReferencia) !== ''
                    || $hasInvoiceFile && trim((string) $charge->docFactura) !== ''
                    || abs((float) $charge->montoOriginal - (float) $charge->montoActual) > 0.005
                    || $this->cxcHasPaymentOrCreditNoteActivity($chargeId)
                ) {
                    $summary['protected']++;
                    continue;
                }

                $period = $this->periodFromDescription((string) $charge->descripcion);
                $chargeEnd = $charge->fechaCancelacion ?? ($period[1] ?? null);
                if (!$chargeEnd) {
                    $summary['ambiguous']++;
                    $summary['ambiguous_ids'][] = $chargeId;
                    continue;
                }

                $remainingIds = [];
                $remainingAmount = 0.0;
                $removedAmount = 0.0;
                $hasUnknownService = false;
                foreach ($serviceIds as $serviceId) {
                    $relatedService = $servicesById->get($serviceId);
                    if (!$relatedService || (int) $relatedService->moneda_idmoneda !== (int) $charge->moneda_idmoneda) {
                        $hasUnknownService = true;
                        break;
                    }
                    if (isset($inactiveLookup[$serviceId])) {
                        $removedAmount += $linkAmountsByCharge[$chargeId][$serviceId]
                            ?? (float) $relatedService->monto;
                        continue;
                    }
                    if (strtolower(trim((string) $relatedService->estado)) !== 'activo') {
                        $hasUnknownService = true;
                        break;
                    }
                    $remainingIds[] = $serviceId;
                    $remainingAmount += $linkAmountsByCharge[$chargeId][$serviceId]
                        ?? (float) $relatedService->monto;
                }
                if ($hasUnknownService) {
                    $summary['ambiguous']++;
                    $summary['ambiguous_ids'][] = $chargeId;
                    continue;
                }

                if ($remainingIds !== [] && $remainingAmount <= 0) {
                    $summary['ambiguous']++;
                    $summary['ambiguous_ids'][] = $chargeId;
                    continue;
                }
                if (abs(
                    (float) $charge->montoOriginal
                    - $remainingAmount
                    - $removedAmount
                ) > 0.005) {
                    $summary['ambiguous']++;
                    $summary['ambiguous_ids'][] = $chargeId;
                    continue;
                }

                if ($remainingIds === []) {
                    $summary['would_delete']++;
                    if (!$execute) {
                        continue;
                    }
                    if (Schema::hasTable('detallecxc')) {
                        DB::table('detallecxc')
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $chargeId)
                            ->delete();
                    }
                    if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $chargeId)
                            ->delete();
                    }
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $chargeId)
                        ->delete();
                    $summary['deleted']++;
                    continue;
                }

                $summary['would_update']++;
                if (!$execute) {
                    continue;
                }
                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $chargeId)
                        ->whereIn('servicioCliente_idservicioCliente', $inactiveChargeServiceIds)
                        ->delete();
                }
                $newDescription = $this->descriptionWithServiceIds(
                    (string) $charge->descripcion,
                    $remainingIds
                );
                $newBalance = max(0, round((float) $charge->montoActual - $removedAmount, 2));
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $chargeId)
                    ->update([
                        'descripcion' => $newDescription,
                        'montoOriginal' => round($remainingAmount, 2),
                        'montoActual' => min($newBalance, round($remainingAmount, 2)),
                    ]);
                $summary['updated']++;
            }

            sort($summary['ambiguous_ids'], SORT_NUMERIC);

            return $summary;
        });
    }

    private function cxcHasPaymentOrCreditNoteActivity(int $chargeId): bool
    {
        $hasPaymentDateColumn = Schema::hasTable('detallecxc')
            && Schema::hasColumn('detallecxc', 'fechaPago');
        $hasBankIdColumn = Schema::hasTable('detallecxc')
            && Schema::hasColumn('detallecxc', 'bancos_idbancos');
        $hasPaymentActivity = Schema::hasTable('detallecxc')
            && ($hasPaymentDateColumn || $hasBankIdColumn)
            && DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $chargeId)
                ->where(function ($query) use ($hasPaymentDateColumn, $hasBankIdColumn): void {
                    if ($hasPaymentDateColumn) {
                        $query->whereNotNull('fechaPago');
                    }
                    if ($hasBankIdColumn) {
                        $method = $hasPaymentDateColumn ? 'orWhereNotNull' : 'whereNotNull';
                        $query->{$method}('bancos_idbancos');
                    }
                })
                ->exists();
        $hasCreditNoteApplication = Schema::hasTable('nota_credito_aplicacion')
            && DB::table('nota_credito_aplicacion')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $chargeId)
                ->exists();

        return $hasPaymentActivity || $hasCreditNoteApplication;
    }

    private function stateAfterServiceDeactivation(int $state): int
    {
        return match ($state) {
            3 => 2,
            5 => 4,
            2, 4 => $state,
            default => 0,
        };
    }

    public function ensureQuotationReceivable(string $quoteId): int
    {
        return DB::transaction(function () use ($quoteId): int {
            $quote = DB::table('cotizacion')
                ->where('nroCotizacion', $quoteId)
                ->lockForUpdate()
                ->first(['nroCotizacion', 'estado', 'cliente_idcliente', 'moneda_idmoneda', 'total', 'fechaHoraEmision']);

            if (!$quote || (string) $quote->estado !== '1') {
                return 0;
            }

            $marker = 'COTIZACION:' . $quoteId;
            $cxc = DB::table('cuentasporcobrar')
                ->where('descripcion', $marker)
                ->lockForUpdate()
                ->first(['idcuentasPorCobrar']);

            if (!$cxc) {
                $cxc = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $quote->cliente_idcliente)
                    ->where('moneda_idmoneda', $quote->moneda_idmoneda)
                    ->where(function ($query) use ($quoteId): void {
                        $query->where('descripcion', $quoteId)
                            ->orWhere('descripcion', 'like', '% ' . $quoteId);
                    })
                    ->orderByDesc('idcuentasPorCobrar')
                    ->lockForUpdate()
                    ->first(['idcuentasPorCobrar']);
            }

            if ($cxc) {
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                    ->update(['descripcion' => $marker]);

                return (int) $cxc->idcuentasPorCobrar;
            }

            $data = [
                'cliente_idcliente' => $quote->cliente_idcliente,
                'tipoCobro_idtipoCobros' => 1,
                'moneda_idmoneda' => $quote->moneda_idmoneda,
                'docReferencia' => null,
                'descripcion' => $marker,
                'montoOriginal' => (float) ($quote->total ?? 0),
                'montoActual' => (float) ($quote->total ?? 0),
                'canCuotas' => null,
                'fechaRegistro' => $quote->fechaHoraEmision ?? now()->format('Y-m-d H:i:s'),
                'fechaCancelacion' => null,
                'estado' => 'NUEVO',
            ];

            if (DB::getSchemaBuilder()->hasColumn('cuentasporcobrar', 'docFactura')) {
                $data['docFactura'] = null;
            }

            return (int) DB::table('cuentasporcobrar')->insertGetId($data);
        });
    }

    public function ensureQuotationReceivables(array $quoteIds): void
    {
        $quoteIds = array_values(array_unique(array_filter(array_map(
            static fn($quoteId): string => trim((string) $quoteId),
            $quoteIds
        ))));
        if ($quoteIds === []) {
            return;
        }

        DB::transaction(function () use ($quoteIds): void {
            $quotes = DB::table('cotizacion')
                ->whereIn('nroCotizacion', $quoteIds)
                ->where('estado', '1')
                ->lockForUpdate()
                ->get([
                    'nroCotizacion',
                    'cliente_idcliente',
                    'moneda_idmoneda',
                    'total',
                    'fechaHoraEmision',
                ]);
            if ($quotes->isEmpty()) {
                return;
            }

            $markers = $quotes->mapWithKeys(static fn($quote): array => [
                (string) $quote->nroCotizacion => 'COTIZACION:' . $quote->nroCotizacion,
            ]);
            $existingMarkers = array_fill_keys(
                DB::table('cuentasporcobrar')
                    ->whereIn('descripcion', $markers->values())
                    ->lockForUpdate()
                    ->pluck('descripcion')
                    ->all(),
                true
            );
            $pendingQuotes = $quotes->reject(
                static fn($quote): bool => isset($existingMarkers[$markers[(string) $quote->nroCotizacion]])
            )->values();
            if ($pendingQuotes->isEmpty()) {
                return;
            }

            $pendingIds = $pendingQuotes->pluck('nroCotizacion')->map(static fn($id): string => (string) $id);
            $legacyReceivables = DB::table('cuentasporcobrar')
                ->whereIn('cliente_idcliente', $pendingQuotes->pluck('cliente_idcliente')->unique())
                ->whereIn('moneda_idmoneda', $pendingQuotes->pluck('moneda_idmoneda')->unique())
                ->where(function ($query) use ($pendingIds): void {
                    $query->whereIn('descripcion', $pendingIds);
                    foreach ($pendingIds as $quoteId) {
                        $query->orWhere('descripcion', 'like', '% ' . $quoteId);
                    }
                })
                ->orderByDesc('idcuentasPorCobrar')
                ->lockForUpdate()
                ->get([
                    'idcuentasPorCobrar',
                    'cliente_idcliente',
                    'moneda_idmoneda',
                    'descripcion',
                ]);

            $legacyByQuote = [];
            foreach ($legacyReceivables as $receivable) {
                foreach ($pendingQuotes as $quote) {
                    $quoteId = (string) $quote->nroCotizacion;
                    if (
                        !isset($legacyByQuote[$quoteId])
                        && (string) $receivable->cliente_idcliente === (string) $quote->cliente_idcliente
                        && (string) $receivable->moneda_idmoneda === (string) $quote->moneda_idmoneda
                        && (
                            (string) $receivable->descripcion === $quoteId
                            || str_ends_with((string) $receivable->descripcion, ' ' . $quoteId)
                        )
                    ) {
                        $legacyByQuote[$quoteId] = (int) $receivable->idcuentasPorCobrar;
                    }
                }
            }

            $legacyUpdates = [];
            $newReceivables = [];
            $hasDocFacturaColumn = Schema::hasColumn('cuentasporcobrar', 'docFactura');
            foreach ($pendingQuotes as $quote) {
                $quoteId = (string) $quote->nroCotizacion;
                $marker = $markers[$quoteId];
                if (isset($legacyByQuote[$quoteId])) {
                    $legacyUpdates[] = [
                        'idcuentasPorCobrar' => $legacyByQuote[$quoteId],
                        'descripcion' => $marker,
                    ];
                    continue;
                }

                $data = [
                    'cliente_idcliente' => $quote->cliente_idcliente,
                    'tipoCobro_idtipoCobros' => 1,
                    'moneda_idmoneda' => $quote->moneda_idmoneda,
                    'docReferencia' => null,
                    'descripcion' => $marker,
                    'montoOriginal' => (float) ($quote->total ?? 0),
                    'montoActual' => (float) ($quote->total ?? 0),
                    'canCuotas' => null,
                    'fechaRegistro' => $quote->fechaHoraEmision ?? now()->format('Y-m-d H:i:s'),
                    'fechaCancelacion' => null,
                    'estado' => 'NUEVO',
                ];
                if ($hasDocFacturaColumn) {
                    $data['docFactura'] = null;
                }
                $newReceivables[] = $data;
            }

            if ($legacyUpdates !== []) {
                DB::table('cuentasporcobrar')->upsert(
                    $legacyUpdates,
                    ['idcuentasPorCobrar'],
                    ['descripcion']
                );
            }
            if ($newReceivables !== []) {
                DB::table('cuentasporcobrar')->insert($newReceivables);
            }
        });
    }

    /**
     * FASE 1: PENDIENTE (Creación Automática)
     * Inserta automáticamente un registro en cuentasPorCobrar al crear/activar un servicio.
     */
    public function crearCobroDesdeServicio(array $dataServicio): int
    {
        $clienteId = (string) ($dataServicio['cliente_idcliente'] ?? '');
        $montoServicio = round((float) ($dataServicio['montoServicioBase'] ?? $dataServicio['monto'] ?? 0), 2);
        // Cada cuenta representa un periodo independiente. La deuda anterior no se suma al nuevo periodo.
        $montoActual = $montoServicio;
        $monedaId = isset($dataServicio['moneda_idmoneda']) && $dataServicio['moneda_idmoneda'] !== ''
            ? (int) $dataServicio['moneda_idmoneda']
            : null;
        $tipoCobroId = $this->tipoCobroIdDesdeServicio($dataServicio)
            ?: (int) ($dataServicio['tipoCobro_idtipoCobros'] ?? 0);

        if ($tipoCobroId <= 0) {
            $tipoCobroId = (int) DB::table('tipocobro')->orderBy('idtipoCobros')->value('idtipoCobros') ?: 1;
        }

        $periodo = '';
        if (!empty($dataServicio['fechaInicio']) && !empty($dataServicio['fecheVencimiento'])) {
            $periodo = ' ' . Carbon::parse($dataServicio['fechaInicio'])->format('d/m/Y')
                . ' a ' . Carbon::parse($dataServicio['fecheVencimiento'])->format('d/m/Y');
        }
        $descripcion = trim((string) ($dataServicio['descripcion'] ?? ($periodo !== ''
            ? 'CXC' . $periodo
            : 'Cobro por servicio ' . ($dataServicio['vehiculo_placa'] ?? ''))));
        $serviceId = (int) ($dataServicio['idservicioCliente'] ?? 0);
        $hasPriorServiceReceivables = null;
        $serviceMarkerPattern = '/(^|[^A-Za-z0-9])SC-' . $serviceId . '([^0-9]|$)/';
        if ($serviceId > 0 && $periodo !== '' && !str_contains($descripcion, 'REN-CXC-')) {
            $periodRange = trim($periodo);
            $comment = preg_replace(
                ['/^\s*CXC\s*/iu', '/' . preg_quote($periodRange, '/') . '/iu', '/\s*SC-[0-9,]+/iu'],
                '',
                $descripcion
            );
            $comment = trim((string) preg_replace('/^[\s\-–—:]+|[\s\-–—:]+$/u', '', (string) $comment));
            $identifier = 'CXC ' . $periodRange . ' SC-' . $serviceId;
            $descripcion = self::appendServiceDescriptionComment($identifier, $comment);
        } elseif ($serviceId > 0 && preg_match($serviceMarkerPattern, $descripcion) !== 1) {
            $serviceMarker = ' SC-' . $serviceId;
            $descripcion = rtrim(mb_substr(
                $descripcion,
                0,
                self::CXC_DESCRIPTION_MAX_LENGTH - mb_strlen($serviceMarker, 'UTF-8'),
                'UTF-8'
            )) . $serviceMarker;
        }
        if (mb_strlen($descripcion, 'UTF-8') > self::CXC_DESCRIPTION_MAX_LENGTH) {
            $descripcion = mb_substr($descripcion, 0, self::CXC_DESCRIPTION_MAX_LENGTH, 'UTF-8');
        }

        $docRef = trim((string) ($dataServicio['docReferencia'] ?? ''));
        if (mb_strlen($docRef) > 15) {
            $docRef = mb_substr($docRef, 0, 15);
        }

        if ($clienteId !== '') {
            if ($serviceId > 0 && $periodo !== '') {
                $period = $this->periodFromDescription($descripcion);
                $serviceCharges = $this->serviceReceivables($clienteId, $serviceId);
                $hasPriorServiceReceivables = $serviceCharges->isNotEmpty();
                $periodCharges = $serviceCharges
                    ->filter(fn(object $charge): bool =>
                        $this->periodFromDescription((string) ($charge->descripcion ?? '')) === $period
                    )
                    ->values();

                if ($periodCharges->isNotEmpty()) {
                    $periodCharges = $this->removeSafeDuplicateServiceReceivables($periodCharges, $serviceId);
                    $canonical = $this->preferredServiceReceivable($periodCharges, $descripcion, $serviceId);
                    if ($canonical && $this->isEditableUninvoicedServiceReceivable($canonical)) {
                        DB::table('cuentasporcobrar')
                            ->where('idcuentasPorCobrar', $canonical->idcuentasPorCobrar)
                            ->update([
                                'tipoCobro_idtipoCobros' => $tipoCobroId,
                                'descripcion' => $descripcion,
                                'montoOriginal' => $montoServicio,
                                'montoActual' => $montoServicio,
                                'fechaCancelacion' => $dataServicio['fecheVencimiento'] ?? null,
                            ]);
                    }

                    if ($canonical) {
                        return (int) $canonical->idcuentasPorCobrar;
                    }
                }
            }

            if (str_contains($descripcion, 'REN-CXC-')) {
                $existingId = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $clienteId)
                    ->where('descripcion', $descripcion)
                    ->whereIn('estado', ['1', '2', '3', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'FACTURADO', 'CANCELADO', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito', 'Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención'])
                    ->value('idcuentasPorCobrar');
                if ($existingId) {
                    if ($tipoCobroId > 0) {
                        DB::table('cuentasporcobrar')
                            ->where('idcuentasPorCobrar', $existingId)
                            ->update(['tipoCobro_idtipoCobros' => $tipoCobroId]);
                    }
                    return (int) $existingId;
                }
            } elseif ($serviceId > 0) {
                $existingQuery = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $clienteId)
                    ->where('montoOriginal', $montoServicio)
                    ->whereIn('estado', ['1', '2', '3', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'FACTURADO', 'CANCELADO', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito', 'Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención']);
                if ($docRef !== '') {
                    $existingQuery->where('docReferencia', $docRef);
                } else {
                    $existingQuery->whereNull('docReferencia');
                }
                $existing = $existingQuery->orderByDesc('idcuentasPorCobrar')
                    ->get(['idcuentasPorCobrar', 'descripcion'])
                    ->first(static fn(object $charge): bool =>
                        preg_match($serviceMarkerPattern, (string) $charge->descripcion) === 1
                        && ($periodo === '' || str_contains((string) $charge->descripcion, trim($periodo)))
                    );
                if ($existing) {
                    if ($tipoCobroId > 0) {
                        DB::table('cuentasporcobrar')
                            ->where('idcuentasPorCobrar', $existing->idcuentasPorCobrar)
                            ->update(['tipoCobro_idtipoCobros' => $tipoCobroId]);
                    }
                    return (int) $existing->idcuentasPorCobrar;
                }
            } else {
                $existingQuery = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $clienteId)
                    ->where('montoOriginal', $montoServicio)
                    ->whereIn('estado', ['1', '2', '3', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'FACTURADO', 'CANCELADO', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito', 'Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención']);

                if ($docRef !== '') {
                    $existingQuery->where('docReferencia', $docRef);
                } else {
                    $existingQuery->whereNull('docReferencia');
                    if ($periodo !== '') {
                        $existingQuery->where('descripcion', 'like', '%' . trim($periodo) . '%');
                    }
                }

                $existingId = $existingQuery->value('idcuentasPorCobrar');
                if ($existingId) {
                    return (int) $existingId;
                }
            }
        }

        $chargeData = [
            'cliente_idcliente' => $clienteId,
            'tipoCobro_idtipoCobros' => $tipoCobroId,
            'moneda_idmoneda' => $monedaId,
            'docReferencia' => $docRef !== '' ? $docRef : null,
            'descripcion' => $descripcion,
            'montoOriginal' => $montoServicio,
            'montoActual' => $montoActual,
            'canCuotas' => null,
            'fechaRegistro' => null,
            'fechaCancelacion' => $dataServicio['fecheVencimiento'] ?? null,
            'estado' => '1',
        ];
        if (Schema::hasColumn('cuentasporcobrar', 'fecha_limita')) {
            $dueLimit = $dataServicio['fecha_limita'] ?? null;
            if (
                empty($dueLimit)
                && $hasPriorServiceReceivables === false
                && $serviceId > 0
                && !empty($dataServicio['fechaInicio'])
            ) {
                $dueLimit = Carbon::parse($dataServicio['fechaInicio'])->endOfMonth()->toDateString();
            }
            if (!empty($dueLimit)) {
                $chargeData['fecha_limita'] = Carbon::parse($dueLimit)->toDateString();
            }
        }

        return DB::table('cuentasporcobrar')->insertGetId($chargeData);
    }

    public function aplicarPagoCotizacionAlServicio(
        int $cxcServicioId,
        int $servicioId,
        string $cotizacionId,
        string $usuarioVista6
    ): bool
    {
        return DB::transaction(function () use ($cxcServicioId, $servicioId, $cotizacionId, $usuarioVista6): bool {
            $quotationColumns = [
                'idcuentasPorCobrar',
                'fechaCancelacion',
                'docReferencia',
            ];

            $quotationCxc = DB::table('cuentasporcobrar')
                ->where('descripcion', 'COTIZACION:' . $cotizacionId)
                ->whereIn('estado', ['3', 'CANCELADO'])
                ->orderByDesc('idcuentasPorCobrar')
                ->lockForUpdate()
                ->first($quotationColumns);
            if (!$quotationCxc) {
                return false;
            }

            $serviceCxc = DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $cxcServicioId)
                ->lockForUpdate()
                ->first();
            $service = DB::table('serviciocliente')
                ->where('idservicioCliente', $servicioId)
                ->lockForUpdate()
                ->first(['docReferencia']);
            if (!$serviceCxc || !$service) {
                throw new \RuntimeException('No se encontró la cuenta por cobrar o el servicio asociado.');
            }

            $invoiceReference = trim((string) ($quotationCxc->docReferencia ?? ''));
            $invoiceReference = $invoiceReference !== '' ? mb_substr($invoiceReference, 0, 15) : null;
            $serviceCxcState = mb_strtoupper(trim((string) ($serviceCxc->estado ?? '')), 'UTF-8');
            $existingServiceReference = trim((string) ($service->docReferencia ?? ''));
            if (
                in_array($serviceCxcState, ['3', 'CANCELADO'], true)
                && $existingServiceReference === (string) ($invoiceReference ?? '')
                && trim((string) ($serviceCxc->docReferencia ?? '')) === (string) ($invoiceReference ?? '')
            ) {
                return true;
            }
            if (!in_array($serviceCxcState, ['1', 'NUEVO', 'PENDIENTE'], true)) {
                return false;
            }

            $paymentDate = !empty($quotationCxc->fechaCancelacion)
                ? Carbon::parse($quotationCxc->fechaCancelacion)
                : Carbon::now();

            $this->renovarServicioVinculado(
                $serviceCxc,
                0,
                $paymentDate,
                [$servicioId],
                isset($serviceCxc->tipoCobro_idtipoCobros) ? (int) $serviceCxc->tipoCobro_idtipoCobros : null,
                null,
                false,
                null,
                $paymentDate->format('Y-m-d H:i:s')
            );

            $serviceCxcUpdate = [
                'montoActual' => 0,
                'docReferencia' => $invoiceReference,
                'estado' => 'CANCELADO',
            ];
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $cxcServicioId)
                ->update($serviceCxcUpdate);

            DB::table('serviciocliente')
                ->where('idservicioCliente', $servicioId)
                ->update(['docReferencia' => $invoiceReference]);

            $hardwareInfo = $this->serviceDeviceInfo($servicioId);
            DB::table('historial_servicio')->insert([
                'usuario_usuario' => $usuarioVista6,
                'serv_usuario' => 'Sistema',
                'servicioCliente_idservicioCliente' => $servicioId,
                'fecha_accion' => now()->format('Y-m-d H:i:s'),
                'motivo' => 'Pago de cotización',
                'descripcion' => 'Periodo inicial cubierto por la cotización ' . $cotizacionId
                    . ' (pago registrado el ' . $paymentDate->format('d/m/Y') . ').',
                'doc_referencia' => $invoiceReference,
                'dispositivo' => $hardwareInfo['device_id'],
                'numerotelefono' => $hardwareInfo['phone_number'],
            ]);

            return true;
        });
    }

    public function crearCobroPorReactivacionDesdeServicio(array $dataServicio): int
    {
        return DB::transaction(function () use ($dataServicio): int {
            $dataServicio['docReferencia'] = null;
            $serviceId = (int) ($dataServicio['idservicioCliente'] ?? 0);
            $clientId = (string) ($dataServicio['cliente_idcliente'] ?? '');
            if ($serviceId <= 0 || $clientId === '') {
                return $this->crearCobroDesdeServicio($dataServicio);
            }

            $history = $this->serviceReceivables($clientId, $serviceId);
            if ($history->isEmpty()) {
                return $this->crearCobroDesdeServicio($dataServicio);
            }

            $end = !empty($dataServicio['fecheVencimiento'])
                ? Carbon::parse($dataServicio['fecheVencimiento'])->toDateString()
                : null;
            if ($end === null) {
                return $this->crearCobroDesdeServicio($dataServicio);
            }

            $historyWithEnd = $history->map(function (object $charge): object {
                $period = $this->periodFromDescription((string) ($charge->descripcion ?? ''));
                $charge->service_period_start = $period[0] ?? null;
                $charge->service_period_end = $period[1]
                    ?? (!empty($charge->fechaCancelacion)
                        ? Carbon::parse($charge->fechaCancelacion)->toDateString()
                        : null);
                return $charge;
            });
            $sameEndCharges = $historyWithEnd
                ->filter(fn(object $charge): bool => $charge->service_period_end === $end)
                ->values();
            $coveringCharges = $historyWithEnd
                ->filter(fn(object $charge): bool =>
                    $charge->service_period_start !== null
                    && $charge->service_period_start <= $end
                    && $charge->service_period_end !== null
                    && $charge->service_period_end > $end
                )
                ->sortByDesc('idcuentasPorCobrar')
                ->values();
            if ($coveringCharges->isNotEmpty()) {
                return (int) $coveringCharges->first()->idcuentasPorCobrar;
            }
            $previousCharges = $historyWithEnd
                ->filter(fn(object $charge): bool =>
                    $charge->service_period_end !== null && $charge->service_period_end < $end
                )
                ->sort(function (object $left, object $right): int {
                    return [$right->service_period_end, (int) $right->idcuentasPorCobrar]
                        <=> [$left->service_period_end, (int) $left->idcuentasPorCobrar];
                })
                ->values();

            if ($previousCharges->isEmpty()) {
                if ($sameEndCharges->isNotEmpty()) {
                    $sameEndCharges = $this->removeSafeDuplicateServiceReceivables($sameEndCharges, $serviceId, true);
                    $existing = $this->preferredServiceReceivable(
                        $sameEndCharges,
                        (string) ($dataServicio['descripcion'] ?? ''),
                        $serviceId
                    );
                    if ($existing) {
                        return (int) $existing->idcuentasPorCobrar;
                    }
                }
            }

            $requestedStart = !empty($dataServicio['fechaInicio'])
                ? Carbon::parse($dataServicio['fechaInicio'])->toDateString()
                : $end;
            $previousCharge = $previousCharges->first()
                ?? $historyWithEnd->sortByDesc('idcuentasPorCobrar')->first();
            $previousEnd = (string) ($previousCharge->service_period_end ?? $requestedStart);
            if ($previousCharge->service_period_end !== null && $previousEnd > $end) {
                return (int) $previousCharge->idcuentasPorCobrar;
            }
            $start = max($previousEnd, $requestedStart);
            if ($start >= $end) {
                return (int) $previousCharge->idcuentasPorCobrar;
            }

            $startLabel = Carbon::parse($start)->format('d/m/Y');
            $endLabel = Carbon::parse($end)->format('d/m/Y');
            $description = mb_substr(
                'REN-CXC-' . $previousCharge->idcuentasPorCobrar . ' P '
                    . $startLabel . ' a ' . $endLabel . ' SC-' . $serviceId,
                0,
                self::CXC_DESCRIPTION_MAX_LENGTH,
                'UTF-8'
            );

            $sameEndCharges = $this->removeSafeDuplicateServiceReceivables($sameEndCharges, $serviceId, true);
            $existing = $this->preferredServiceReceivable($sameEndCharges, $description, $serviceId);
            if ($existing) {
                if ($this->isEditableUninvoicedServiceReceivable($existing)
                    && $this->isSingleServiceReceivable($existing, $serviceId)) {
                    $amount = round((float) ($dataServicio['montoServicioBase'] ?? $dataServicio['monto'] ?? 0), 2);
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $existing->idcuentasPorCobrar)
                        ->update([
                            'descripcion' => $description,
                            'fechaCancelacion' => $end,
                            'montoOriginal' => $amount,
                            'montoActual' => $amount,
                            'tipoCobro_idtipoCobros' => $dataServicio['tipoCobro_idtipoCobros']
                                ?? $existing->tipoCobro_idtipoCobros,
                        ]);
                }

                return (int) $existing->idcuentasPorCobrar;
            }

            return $this->crearCobroDesdeServicio(array_merge($dataServicio, [
                'descripcion' => $description,
                'fechaInicio' => $start,
                'fecheVencimiento' => $end,
            ]));
        });
    }

    private function serviceReceivables(string $clientId, int $serviceId): Collection
    {
        $linkedIds = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            ? DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('servicioCliente_idservicioCliente', $serviceId)
                ->pluck('cuentasPorCobrar_idcuentasPorCobrar')
                ->map(fn($id): int => (int) $id)
                ->all()
            : [];
        $markerPattern = '/(^|[^A-Za-z0-9])SC-' . $serviceId . '(?:,|[^0-9]|$)/';

        return DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $clientId)
            ->where(function ($query) use ($linkedIds, $serviceId): void {
                $query->where('descripcion', 'like', '%SC-' . $serviceId . '%');
                if ($linkedIds !== []) {
                    $query->orWhereIn('idcuentasPorCobrar', $linkedIds);
                }
            })
            ->orderBy('idcuentasPorCobrar')
            ->get()
            ->filter(fn(object $charge): bool =>
                in_array((int) $charge->idcuentasPorCobrar, $linkedIds, true)
                || preg_match($markerPattern, (string) ($charge->descripcion ?? '')) === 1
            )
            ->values();
    }

    private function removeSafeDuplicateServiceReceivables(
        Collection $charges,
        int $serviceId,
        bool $samePeriodEndOnly = false
    ): Collection
    {
        if ($charges->count() < 2) {
            return $charges;
        }

        $groups = $charges->groupBy(function (object $charge) use ($samePeriodEndOnly): string {
            $period = $this->periodFromDescription((string) ($charge->descripcion ?? ''));
            if ($period !== []) {
                return $samePeriodEndOnly ? $period[1] : implode('|', $period);
            }

            return !empty($charge->fechaCancelacion)
                ? Carbon::parse($charge->fechaCancelacion)->toDateString()
                : 'cxc-' . $charge->idcuentasPorCobrar;
        });

        foreach ($groups as $group) {
            if ($group->count() < 2) {
                continue;
            }
            $canonical = $this->preferredServiceReceivable($group, null, $serviceId);
            if (!$canonical) {
                continue;
            }

            foreach ($group as $charge) {
                if (
                    (int) $charge->idcuentasPorCobrar !== (int) $canonical->idcuentasPorCobrar
                    && $this->isSafeToDeleteDuplicateServiceReceivable($charge, $serviceId)
                ) {
                    if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                            ->delete();
                    }
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                        ->delete();
                }
            }
        }

        return $charges->filter(fn(object $charge): bool =>
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->exists()
        )->values();
    }

    private function preferredServiceReceivable(
        Collection $charges,
        ?string $preferredDescription,
        int $serviceId
    ): ?object {
        return $charges->sort(function (object $left, object $right) use ($preferredDescription, $serviceId): int {
            $score = function (object $charge) use ($preferredDescription, $serviceId): array {
                $hasPaymentDetail = Schema::hasTable('detallecxc')
                    && DB::table('detallecxc')
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                        ->exists();
                $hasInvoice = trim((string) ($charge->docReferencia ?? '')) !== ''
                    || (Schema::hasColumn('cuentasporcobrar', 'docFactura')
                        && trim((string) ($charge->docFactura ?? '')) !== '');
                $preferred = $preferredDescription !== null
                    && (string) ($charge->descripcion ?? '') === $preferredDescription;

                return [
                    $hasPaymentDetail ? 1 : 0,
                    $hasInvoice ? 1 : 0,
                    $this->isSingleServiceReceivable($charge, $serviceId) ? 1 : 0,
                    $preferred ? 1 : 0,
                    (int) $charge->idcuentasPorCobrar,
                ];
            };

            return $score($right) <=> $score($left);
        })->first();
    }

    private function isSingleServiceReceivable(object $charge, int $serviceId): bool
    {
        if (preg_match('/(?:^|[^A-Za-z0-9])SC-([0-9,]+)(?:$|[^0-9])/', (string) ($charge->descripcion ?? ''), $matches) !== 1) {
            return false;
        }

        return array_map('intval', explode(',', $matches[1])) === [$serviceId];
    }

    private function isEditableUninvoicedServiceReceivable(object $charge): bool
    {
        $openStates = ['1', '4', 'PENDIENTE', 'VENCIDO'];
        if (
            !in_array((string) ($charge->estado ?? ''), $openStates, true)
            || abs((float) ($charge->montoActual ?? 0) - (float) ($charge->montoOriginal ?? 0)) >= 0.005
            || trim((string) ($charge->docReferencia ?? '')) !== ''
            || (Schema::hasColumn('cuentasporcobrar', 'docFactura')
                && trim((string) ($charge->docFactura ?? '')) !== '')
        ) {
            return false;
        }

        return !Schema::hasTable('detallecxc')
            || !DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->exists();
    }

    private function isSafeToDeleteDuplicateServiceReceivable(object $charge, int $serviceId): bool
    {
        if (
            !$this->isSingleServiceReceivable($charge, $serviceId)
            || !$this->isEditableUninvoicedServiceReceivable($charge)
        ) {
            return false;
        }
        if (
            Schema::hasTable('nota_credito_aplicacion')
            && DB::table('nota_credito_aplicacion')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->exists()
        ) {
            return false;
        }

        if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            $linkedServices = DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->pluck('servicioCliente_idservicioCliente')
                ->map(fn($id): int => (int) $id)
                ->unique()
                ->values();
            if ($linkedServices->contains(fn(int $id): bool => $id !== $serviceId)) {
                return false;
            }
        }

        return true;
    }

    public function registrarCxcsFaltantesServicios(
        ?int $serviceId = null,
        bool $execute = false,
        ?int $clienteId = null
    ): array
    {
        $query = DB::table('serviciocliente')
            ->whereRaw('LOWER(TRIM(COALESCE(estado, ""))) = ?', ['activo'])
            ->whereNotNull('fechaInicio')
            ->whereNotNull('fecheVencimiento')
            ->orderBy('idservicioCliente');

        if ($clienteId !== null) {
            $query->where('cliente_idcliente', $clienteId);
        }

        if ($serviceId !== null) {
            $query->where('idservicioCliente', $serviceId);
        }

        $summary = [
            'eligible' => 0,
            'created' => 0,
            'updated' => 0,
            'existing' => 0,
            'ambiguous' => 0,
            'to_create' => 0,
            'to_update' => 0,
            'service_ids' => [],
            'ambiguous_service_ids' => [],
            'skipped_reason' => null,
        ];

        $query->chunkById(200, function ($services) use (&$summary, $execute): void {
            foreach ($services as $service) {
                $summary['eligible']++;
                $match = $this->findInitialServiceCharge($service);

                if ($match['status'] === 'existing') {
                    if ($execute && $match['charge_id'] !== null) {
                        $tipoCobroId = $this->tipoCobroIdDesdeServicio([
                            'almacen_idalmacen' => $service->almacen_idalmacen,
                        ]);
                        if ($tipoCobroId > 0) {
                            DB::table('cuentasporcobrar')
                                ->where('idcuentasPorCobrar', $match['charge_id'])
                                ->update(['tipoCobro_idtipoCobros' => $tipoCobroId]);
                        }
                    }
                    $summary['existing']++;
                    continue;
                }
                if ($match['status'] === 'ambiguous') {
                    $summary['ambiguous']++;
                    $summary['ambiguous_service_ids'][] = (int) $service->idservicioCliente;
                    continue;
                }

                $summary['service_ids'][] = (int) $service->idservicioCliente;
                if (!$execute) {
                    $summary[$match['status'] === 'undated' ? 'to_update' : 'to_create']++;
                    continue;
                }

                $created = DB::transaction(function () use ($service): string {
                    $lockedService = DB::table('serviciocliente')
                        ->where('idservicioCliente', $service->idservicioCliente)
                        ->lockForUpdate()
                        ->first();
                    if (
                        !$lockedService
                        || strtolower(trim((string) $lockedService->estado)) !== 'activo'
                        || empty($lockedService->fechaInicio)
                        || empty($lockedService->fecheVencimiento)
                    ) {
                        return 'existing';
                    }

                    $currentMatch = $this->findInitialServiceCharge($lockedService);
                    if ($currentMatch['status'] === 'existing' || $currentMatch['status'] === 'ambiguous') {
                        return $currentMatch['status'];
                    }
                    if ($currentMatch['status'] === 'undated') {
                        $period = Carbon::parse($lockedService->fechaInicio)->format('d/m/Y')
                            . ' a ' . Carbon::parse($lockedService->fecheVencimiento)->format('d/m/Y');
                        $tipoCobroId = $this->tipoCobroIdDesdeServicio([
                            'almacen_idalmacen' => $lockedService->almacen_idalmacen,
                        ]);
                        if ($tipoCobroId <= 0) {
                            $tipoCobroId = (int) ($lockedService->tipoCobro_idtipoCobros ?? 0);
                        }
                        if ($tipoCobroId <= 0) {
                            $tipoCobroId = (int) DB::table('tipocobro')->orderBy('idtipoCobros')->value('idtipoCobros') ?: 1;
                        }
                        DB::table('cuentasporcobrar')
                            ->where('idcuentasPorCobrar', $currentMatch['charge_id'])
                            ->update([
                                'fechaCancelacion' => Carbon::parse($lockedService->fecheVencimiento)->toDateString(),
                                'descripcion' => 'CXC ' . $period . ' SC-' . $lockedService->idservicioCliente,
                                'tipoCobro_idtipoCobros' => $tipoCobroId,
                            ]);

                        return 'updated';
                    }

                    $this->crearCobroDesdeServicio([
                        'cliente_idcliente' => $lockedService->cliente_idcliente,
                        'monto' => $lockedService->monto,
                        'moneda_idmoneda' => $lockedService->moneda_idmoneda,
                        'tipoCobro_idtipoCobros' => $lockedService->tipoCobro_idtipoCobros ?? null,
                        'almacen_idalmacen' => $lockedService->almacen_idalmacen,
                        'fechaInicio' => $lockedService->fechaInicio,
                        'fecheVencimiento' => $lockedService->fecheVencimiento,
                        'idservicioCliente' => $lockedService->idservicioCliente,
                        'vehiculo_placa' => $lockedService->vehiculo_placa ?? '',
                        'docReferencia' => $lockedService->docReferencia ?? null,
                    ]);

                    return 'created';
                });

                if ($created === 'created') {
                    $summary['created']++;
                } elseif ($created === 'updated') {
                    $summary['updated']++;
                } elseif ($created === 'ambiguous') {
                    $summary['ambiguous']++;
                    $summary['ambiguous_service_ids'][] = (int) $service->idservicioCliente;
                } else {
                    $summary['existing']++;
                }
            }
        }, 'idservicioCliente');

        if ($serviceId !== null && $summary['eligible'] === 0) {
            $service = DB::table('serviciocliente')
                ->where('idservicioCliente', $serviceId)
                ->first(['estado', 'fechaInicio', 'fecheVencimiento']);

            $summary['skipped_reason'] = match (true) {
                !$service => 'No existe un servicio con ese ID en esta base de datos.',
                strtolower(trim((string) $service->estado)) !== 'activo' => 'El servicio no está activo.',
                empty($service->fechaInicio) => 'El servicio no tiene fecha de inicio.',
                empty($service->fecheVencimiento) => 'El servicio todavía no tiene fecha fin.',
                default => 'El servicio no cumple los criterios de selección.',
            };
        } elseif ($clienteId !== null && $summary['eligible'] === 0) {
            $summary['skipped_reason'] = 'No se encontraron servicios activos con fechas para el cliente indicado.';
        }

        return $summary;
    }

    private function findInitialServiceCharge(object $service): array
    {
        $serviceId = (int) $service->idservicioCliente;
        $period = Carbon::parse($service->fechaInicio)->format('d/m/Y')
            . ' a ' . Carbon::parse($service->fecheVencimiento)->format('d/m/Y');
        $endDate = Carbon::parse($service->fecheVencimiento)->toDateString();
        $markerPattern = '/(^|[^A-Za-z0-9])SC-' . $serviceId . '([^0-9]|$)/';

        $charges = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->where(function ($query) use ($endDate, $period): void {
                $query->whereDate('fechaCancelacion', $endDate)
                    ->orWhere('descripcion', 'like', '%' . $period . '%')
                    ->orWhereNull('fechaCancelacion');
            })
            ->get(['idcuentasPorCobrar', 'descripcion', 'fechaCancelacion', 'montoOriginal', 'montoActual', 'estado', 'docReferencia']);

        $marked = $charges->filter(static fn(object $charge): bool =>
            preg_match($markerPattern, (string) $charge->descripcion) === 1
        );
        $currentMarkedCharge = $marked->first(static fn(object $charge): bool =>
            $charge->fechaCancelacion === $endDate
            || str_contains((string) $charge->descripcion, $period)
        );
        if ($currentMarkedCharge) {
            return [
                'status' => 'existing',
                'charge_id' => (int) $currentMarkedCharge->idcuentasPorCobrar,
            ];
        }

        $undatedMarked = $marked->filter(static fn(object $charge): bool =>
            $charge->fechaCancelacion === null
            && preg_match('/\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4}/', (string) $charge->descripcion) !== 1
        );
        $editableUndatedMarked = $undatedMarked->filter(static fn(object $charge): bool =>
            in_array((string) $charge->estado, ['1', '4', 'NUEVO', 'PENDIENTE', 'VENCIDO'], true)
            && (float) $charge->montoActual > 0
            && abs((float) $charge->montoActual - (float) $charge->montoOriginal) < 0.005
        );
        if ($editableUndatedMarked->count() === 1 && $undatedMarked->count() === 1) {
            return [
                'status' => 'undated',
                'charge_id' => (int) $editableUndatedMarked->first()->idcuentasPorCobrar,
            ];
        }
        if ($undatedMarked->isNotEmpty()) {
            return ['status' => 'ambiguous'];
        }

        $legacyMatches = $charges->filter(static fn(object $charge): bool =>
            preg_match('/SC-[0-9]+/', (string) $charge->descripcion) !== 1
            && str_contains((string) $charge->descripcion, $period)
            && abs((float) $charge->montoOriginal - (float) $service->monto) < 0.005
            && (string) ($charge->docReferencia ?? '') === (string) ($service->docReferencia ?? '')
        );

        return match ($legacyMatches->count()) {
            0 => ['status' => 'missing'],
            1 => [
                'status' => 'existing',
                'charge_id' => (int) $legacyMatches->first()->idcuentasPorCobrar,
            ],
            default => ['status' => 'ambiguous'],
        };
    }

    public function synchronizeCurrentServiceChargeAmount(
        int $serviceId,
        object $oldService,
        array $updatedService,
        bool $currentPeriodOnly = false
    ): bool
    {
        if (!array_key_exists('monto', $updatedService)) {
            return false;
        }

        $currentPeriodEnd = !empty($oldService->fecheVencimiento)
            ? Carbon::parse($oldService->fecheVencimiento)->toDateString()
            : null;
        if ($currentPeriodOnly && $currentPeriodEnd === null) {
            return false;
        }

        $newAmount = is_numeric($updatedService['monto']) ? round((float) $updatedService['monto'], 2) : 0.0;
        $oldAmount = is_numeric($oldService->monto ?? null) ? round((float) $oldService->monto, 2) : 0.0;
        if (abs($oldAmount - $newAmount) < 0.005) {
            return false;
        }

        $service = DB::table('serviciocliente')->where('idservicioCliente', $serviceId)->lockForUpdate()->first();
        if (!$service || strtolower(trim((string) $service->estado)) !== 'activo') {
            return false;
        }

        $linkExists = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE);
        $linkedCxcIds = $linkExists
            ? DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('servicioCliente_idservicioCliente', $serviceId)
                ->pluck('cuentasPorCobrar_idcuentasPorCobrar')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all()
            : [];

        $marker = 'SC-' . $serviceId;
        $markerPattern = '/(^|[^A-Za-z0-9])SC-' . $serviceId . '(?:,|[^0-9]|$)/';
        $markedCxcIds = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->where('descripcion', 'like', '%' . $marker . '%')
            ->get(['idcuentasPorCobrar', 'descripcion'])
            ->filter(fn(object $cxc): bool => preg_match($markerPattern, (string) $cxc->descripcion) === 1)
            ->pluck('idcuentasPorCobrar')
            ->map(fn($id): int => (int) $id)
            ->all();
        $linkedCxcIds = array_values(array_unique(array_merge($linkedCxcIds, $markedCxcIds)));

        if ($linkedCxcIds === []) {
            $linkedCxcIds = DB::table('cuentasporcobrar')
                ->where('cliente_idcliente', $service->cliente_idcliente)
                ->where('moneda_idmoneda', $service->moneda_idmoneda)
                ->where('descripcion', 'like', '%' . trim((string) $service->vehiculo_placa) . '%')
                ->pluck('idcuentasPorCobrar')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        if ($linkedCxcIds === []) {
            return false;
        }

        $openStates = ['1', '4', 'PENDIENTE', 'VENCIDO'];
        $changed = false;
        foreach ($linkedCxcIds as $cxcId) {
            $cxc = DB::table('cuentasporcobrar')->where('idcuentasPorCobrar', $cxcId)->lockForUpdate()->first();
            if (!$cxc || !in_array((string) $cxc->estado, $openStates, true)) {
                continue;
            }
            $descriptionPeriod = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
            $chargePeriodEnd = $descriptionPeriod[1]
                ?? (!empty($cxc->fechaCancelacion)
                    ? Carbon::parse($cxc->fechaCancelacion)->toDateString()
                    : null);
            if ($currentPeriodOnly) {
                if ($chargePeriodEnd !== $currentPeriodEnd) {
                    continue;
                }
            }

            $hasInvoice = trim((string) ($cxc->docReferencia ?? '')) !== ''
                || (Schema::hasColumn('cuentasporcobrar', 'docFactura')
                    && trim((string) ($cxc->docFactura ?? '')) !== '');
            if (
                $hasInvoice
                || abs((float) $cxc->montoActual - (float) $cxc->montoOriginal) >= 0.005
            ) {
                continue;
            }

            $hasPaymentDetail = Schema::hasTable('detallecxc')
                && DB::table('detallecxc')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                    ->where('estado', '1')
                    ->exists();
            if ($hasPaymentDetail) {
                continue;
            }

            $linkedAmount = null;
            if ($linkExists) {
                $linkedAmount = DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                    ->where('servicioCliente_idservicioCliente', $serviceId)
                    ->value('montoServicio');
            }
            $oldLinkedAmount = is_numeric($linkedAmount) ? round((float) $linkedAmount, 2) : $oldAmount;
            $isProratedCharge = trim((string) ($cxc->mod_monto ?? '')) === self::MONTHLY_PRORATION_PRICE_MARKER;
            $newLinkedAmount = $isProratedCharge && $oldLinkedAmount > 0 && $oldAmount > 0
                ? round($newAmount * ($oldLinkedAmount / $oldAmount), 2)
                : $newAmount;
            $delta = round($newLinkedAmount - $oldLinkedAmount, 2);
            if (abs($delta) < 0.005) {
                continue;
            }

            $newOriginal = round(max(0, (float) $cxc->montoOriginal + $delta), 2);
            $newCurrent = round(max(0, (float) $cxc->montoActual + $delta), 2);
            if (abs($newOriginal - $newCurrent) >= 0.005) {
                continue;
            }

            DB::table('cuentasporcobrar')->where('idcuentasPorCobrar', $cxcId)->update([
                'montoOriginal' => $newOriginal,
                'montoActual' => $newCurrent,
            ]);

            if ($linkExists) {
                $linkQuery = DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                    ->where('servicioCliente_idservicioCliente', $serviceId);
                if ($linkQuery->exists()) {
                    $linkQuery->update(['montoServicio' => $newLinkedAmount]);
                } else {
                    DB::table(self::CXC_SERVICE_LINK_TABLE)->insert([
                        'cuentasPorCobrar_idcuentasPorCobrar' => $cxcId,
                        'servicioCliente_idservicioCliente' => $serviceId,
                        'montoServicio' => $newLinkedAmount,
                    ]);
                }
            }
            $changed = true;
        }

        return $changed;
    }

    public function synchronizeCurrentServiceChargeDates(int $serviceId, object $oldService, array $updatedService): bool
    {
        $oldStart = !empty($oldService->fechaInicio) ? Carbon::parse($oldService->fechaInicio)->toDateString() : null;
        $oldEnd = !empty($oldService->fecheVencimiento) ? Carbon::parse($oldService->fecheVencimiento)->toDateString() : null;
        $newStartValue = array_key_exists('fechaInicio', $updatedService)
            ? $updatedService['fechaInicio']
            : $oldStart;
        $newEndValue = array_key_exists('fecheVencimiento', $updatedService)
            ? $updatedService['fecheVencimiento']
            : $oldEnd;
        $newStart = !empty($newStartValue) ? Carbon::parse($newStartValue)->toDateString() : null;
        $newEnd = !empty($newEndValue) ? Carbon::parse($newEndValue)->toDateString() : null;

        if ($oldStart === $newStart && $oldEnd === $newEnd) {
            return false;
        }

        $oldRange = $oldStart && $oldEnd
            ? Carbon::parse($oldStart)->format('d/m/Y') . ' a ' . Carbon::parse($oldEnd)->format('d/m/Y')
            : null;
        $newRange = $newStart && $newEnd
            ? Carbon::parse($newStart)->format('d/m/Y') . ' a ' . Carbon::parse($newEnd)->format('d/m/Y')
            : null;
        if (!$newEnd || !$newRange) {
            return false;
        }

        $service = DB::table('serviciocliente')
            ->where('idservicioCliente', $serviceId)
            ->first();

        if (!$service) {
            return false;
        }

        if (!$oldEnd) {
            if (strtolower(trim((string) $service->estado)) !== 'activo') {
                return false;
            }

            $markerPattern = '/(^|[^A-Za-z0-9])SC-' . $serviceId . '([^0-9]|$)/';
            $openStates = ['1', '4', 'NUEVO', 'PENDIENTE', 'VENCIDO'];
            $isEditableCharge = static fn(object $charge): bool =>
                in_array((string) $charge->estado, $openStates, true)
                && (float) $charge->montoActual > 0
                && abs((float) $charge->montoActual - (float) $charge->montoOriginal) < 0.005;
            $undatedCharges = DB::table('cuentasporcobrar')
                ->where('cliente_idcliente', $service->cliente_idcliente)
                ->where('moneda_idmoneda', $service->moneda_idmoneda)
                ->whereNull('fechaCancelacion')
                ->get([
                    'idcuentasPorCobrar',
                    'descripcion',
                    'docReferencia',
                    'estado',
                    'montoOriginal',
                    'montoActual',
                ])
                ->filter(function (object $charge) use ($markerPattern, $oldStart): bool {
                    if (preg_match($markerPattern, (string) $charge->descripcion) !== 1) {
                        return false;
                    }
                    $period = $this->periodFromDescription((string) $charge->descripcion);
                    return $period === [] || ($oldStart !== null && $period[0] === $oldStart);
                });

            if ($undatedCharges->count() > 1) {
                throw new \RuntimeException('ambiguous_service_cxc');
            }

            $undatedCharge = $undatedCharges->first();
            if ($undatedCharge && !$isEditableCharge($undatedCharge)) {
                return false;
            }

            if (!$undatedCharge) {
                $legacyCharges = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $service->cliente_idcliente)
                    ->where('moneda_idmoneda', $service->moneda_idmoneda)
                    ->whereNull('fechaCancelacion')
                    ->get([
                        'idcuentasPorCobrar',
                        'descripcion',
                        'docReferencia',
                        'estado',
                        'montoOriginal',
                        'montoActual',
                    ])
                    ->filter(function (object $charge) use ($service, $oldStart): bool {
                        $description = (string) $charge->descripcion;
                        if (
                            preg_match('/SC-[0-9]+/', $description) === 1
                            || abs((float) $charge->montoOriginal - (float) $service->monto) >= 0.005
                            || (string) ($charge->docReferencia ?? '') !== (string) ($service->docReferencia ?? '')
                        ) {
                            return false;
                        }

                        $period = $this->periodFromDescription($description);
                        if ($period !== []) {
                            return $oldStart !== null && $period[0] === $oldStart;
                        }

                        $vehiclePlate = trim((string) ($service->vehiculo_placa ?? ''));
                        return $vehiclePlate !== '' && stripos($description, $vehiclePlate) !== false;
                    });

                if ($legacyCharges->count() > 1) {
                    throw new \RuntimeException('ambiguous_service_cxc');
                }

                $undatedCharge = $legacyCharges->first();
                if ($undatedCharge && !$isEditableCharge($undatedCharge)) {
                    return false;
                }
            }

            if ($undatedCharge) {
                $description = $this->descriptionWithUpdatedServicePeriod(
                    (string) $undatedCharge->descripcion,
                    $newRange,
                    $serviceId
                );
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $undatedCharge->idcuentasPorCobrar)
                    ->update([
                        'fechaCancelacion' => $newEnd,
                        'descripcion' => $description,
                    ]);

                return true;
            }

            return $this->crearCobroDesdeServicio([
                'cliente_idcliente' => $service->cliente_idcliente,
                'monto' => $service->monto,
                'moneda_idmoneda' => $service->moneda_idmoneda,
                'tipoCobro_idtipoCobros' => $service->tipoCobro_idtipoCobros ?? null,
                'almacen_idalmacen' => $service->almacen_idalmacen ?? null,
                'fechaInicio' => $newStart,
                'fecheVencimiento' => $newEnd,
                'idservicioCliente' => $serviceId,
                'vehiculo_placa' => $service->vehiculo_placa ?? '',
                'docReferencia' => $service->docReferencia ?? null,
            ]) > 0;
        }

        $openStates = ['1', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'VENCIDO'];
        $periodCandidates = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $service->cliente_idcliente)
            ->where('moneda_idmoneda', $service->moneda_idmoneda)
            ->where(function ($period) use ($oldEnd, $oldRange): void {
                $period->whereDate('fechaCancelacion', $oldEnd);
                if ($oldRange !== null) {
                    $period->orWhere('descripcion', 'like', '%' . $oldRange . '%');
                }
            })
            ->orderByDesc('idcuentasPorCobrar')
            ->get(['idcuentasPorCobrar', 'descripcion', 'docReferencia', 'estado', 'montoOriginal', 'montoActual']);
        $markerPattern = '(^|[^A-Za-z0-9])SC-' . $serviceId . '([^0-9]|$)';
        $markedCandidateIds = $periodCandidates
            ->filter(fn(object $charge): bool =>
                preg_match('/' . $markerPattern . '/', (string) $charge->descripcion) === 1
            )
            ->pluck('idcuentasPorCobrar')
            ->map(fn($id): int => (int) $id)
            ->all();
        if ($markedCandidateIds !== []) {
            $markedCandidates = $periodCandidates
                ->filter(fn(object $charge): bool => in_array(
                    (int) $charge->idcuentasPorCobrar,
                    $markedCandidateIds,
                    true
                ))
                ->values();
            $keptMarkedCandidates = $this->removeSafeDuplicateServiceReceivables(
                $markedCandidates,
                $serviceId
            )->pluck('idcuentasPorCobrar')->map(fn($id): int => (int) $id)->all();
            $periodCandidates = $periodCandidates
                ->reject(fn(object $charge): bool =>
                    in_array((int) $charge->idcuentasPorCobrar, $markedCandidateIds, true)
                    && !in_array((int) $charge->idcuentasPorCobrar, $keptMarkedCandidates, true)
                )
                ->values();
        }
        $hasMarkedCharge = $periodCandidates->contains(
            static fn(object $charge): bool => preg_match('/' . $markerPattern . '/', (string) $charge->descripcion) === 1
        );
        $hasPaymentDetail = static fn(object $charge): bool => Schema::hasTable('detallecxc')
            && DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $charge->idcuentasPorCobrar)
                ->where('estado', '1')
                ->exists();
        $eligible = static fn(object $charge): bool => in_array((string) $charge->estado, $openStates, true)
            && (float) $charge->montoActual > 0
            && abs((float) $charge->montoActual - (float) $charge->montoOriginal) < 0.005
            && !$hasPaymentDetail($charge);
        $markedCharges = $periodCandidates->filter(
            static fn(object $charge): bool => $eligible($charge)
                && preg_match('/' . $markerPattern . '/', (string) $charge->descripcion) === 1
        );

        $legacyMatches = collect();
        if (!$hasMarkedCharge && $oldRange !== null) {
            $legacyMatches = $periodCandidates->filter(static function (object $charge) use ($oldRange, $service): bool {
                return preg_match('/SC-[0-9]+/', (string) $charge->descripcion) !== 1
                    && str_contains((string) $charge->descripcion, $oldRange)
                    && abs((float) $charge->montoOriginal - (float) $service->monto) < 0.005
                    && (empty($service->docReferencia) || (string) $charge->docReferencia === (string) $service->docReferencia);
            });
            $markedCharges = $legacyMatches->filter($eligible);
        }

        if ($markedCharges->count() > 1) {
            throw new \RuntimeException('ambiguous_service_cxc');
        }

        $charge = $markedCharges->first();
        if (!$charge) {
            if ($hasMarkedCharge || $legacyMatches->isNotEmpty() || strtolower(trim((string) $service->estado)) !== 'activo') {
                return false;
            }

            return $this->crearCobroDesdeServicio([
                'cliente_idcliente' => $service->cliente_idcliente,
                'monto' => $service->monto,
                'moneda_idmoneda' => $service->moneda_idmoneda,
                'tipoCobro_idtipoCobros' => $service->tipoCobro_idtipoCobros ?? null,
                'almacen_idalmacen' => $service->almacen_idalmacen ?? null,
                'fechaInicio' => $newStart,
                'fecheVencimiento' => $newEnd,
                'idservicioCliente' => $serviceId,
                'vehiculo_placa' => $service->vehiculo_placa ?? '',
                'docReferencia' => $service->docReferencia ?? null,
            ]) > 0;
        }

        $description = (string) $charge->descripcion;
        $prefix = $oldRange !== null && str_contains($description, $oldRange)
            ? mb_substr($description, 0, mb_strpos($description, $oldRange, 0, 'UTF-8'), 'UTF-8')
            : 'CXC ';
        $marker = 'SC-' . $serviceId;
        $maxPrefixLength = max(0, 50 - mb_strlen($newRange, 'UTF-8') - mb_strlen($marker, 'UTF-8') - 2);
        $description = mb_substr($prefix, 0, $maxPrefixLength, 'UTF-8')
            . $newRange . ' ' . $marker;

        DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $charge->idcuentasPorCobrar)
            ->update([
                'fechaCancelacion' => $newEnd,
                'descripcion' => $description,
            ]);

        return true;
    }

    /**
     * FASE 1.5: Solo las cuentas pendientes vencidas pasan a VENCIDO.
     */
    public function verificarYActualizarVencidos(?Carbon $hoy = null, ?int $clienteId = null): int
    {
        $updatedCount = 0;
        $hoy ??= Carbon::today();
        $pendingStates = ['1', 'PENDIENTE'];

        $pendientes = DB::table('cuentasporcobrar as c')
            ->select([
                'c.idcuentasPorCobrar',
                'c.fechaRegistro',
                'c.fechaCancelacion',
                'c.descripcion',
            ])
            ->whereIn('c.estado', $pendingStates)
            ->where('c.montoActual', '>', 0)
            ->when($clienteId !== null, fn($query) => $query->where('c.cliente_idcliente', $clienteId))
            ->get();

        foreach ($pendientes as $row) {
            $periodo = $this->periodFromDescription((string) ($row->descripcion ?? ''));
            $fechaLimite = $periodo[1] ?? $row->fechaCancelacion;

            if ($fechaLimite && Carbon::parse($fechaLimite)->startOfDay()->lt($hoy->copy()->startOfDay())) {
                $updatedCount += DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $row->idcuentasPorCobrar)
                    ->whereIn('estado', $pendingStates)
                    ->update(['estado' => '4']);
            }
        }

        return $updatedCount;
    }

    /**
     * FASE 2: FACTURADO (Carga / Asignación de Documento)
     * Asigna el número de documento de referencia y actualiza el estado a 'FACTURADO'.
     */
    public function registrarFactura(
        int|string $idCxc,
        UploadedFile|string $docOrFile,
        ?string $docNumText = null,
        array|int|string|null $servicioIds = null,
        ?string $user = null
    ): bool {
        $cxc = DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $idCxc)
            ->first();

        if (!$cxc) {
            throw new \RuntimeException('Cuenta por cobrar no encontrada.');
        }

        $parsedServiceIds = [];
        if (is_array($servicioIds)) {
            $parsedServiceIds = array_values(array_filter(array_map('intval', $servicioIds)));
        } elseif ($servicioIds !== null && (int) $servicioIds > 0) {
            $parsedServiceIds = [(int) $servicioIds];
        }

        if (!empty($parsedServiceIds)) {
            $validCount = DB::table('serviciocliente')
                ->whereIn('idservicioCliente', $parsedServiceIds)
                ->where('cliente_idcliente', $cxc->cliente_idcliente)
                ->count();

            if ($validCount === 0) {
                throw new \RuntimeException('El servicio seleccionado no pertenece al cliente de la cuenta.');
            }
        }

        $docRef = '';
        if (!empty($docNumText)) {
            $docRef = mb_substr(trim($docNumText), 0, 15);
        }

        $docFactura = null;
        if ($docOrFile instanceof UploadedFile) {
            $docFactura = mb_substr($docOrFile->store('cuentasxcobrar/facturas', 'public'), 0, 50);
        } elseif (is_string($docOrFile) && !empty($docOrFile)) {
            $docFactura = mb_substr(trim($docOrFile), 0, 50);
        }

        $updateData = [
            'docReferencia' => $docRef !== '' ? $docRef : null,
            'estado' => '2',
        ];

        // Solo incluir docFactura si la columna existe (algunos entornos no la tienen)
        if ($docFactura !== null && DB::getSchemaBuilder()->hasColumn('cuentasporcobrar', 'docFactura')) {
            $updateData['docFactura'] = $docFactura;
        }

        DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $idCxc)
            ->update($updateData);

        $this->syncServiceDocumentReferences($parsedServiceIds, null, $user);

        return true;
    }

    /**
     * Keep service references aligned with invoices only after their CXC is paid.
     *
     * @param array<int, int> $serviceIds
     */
    private function syncServiceDocumentReferences(array $serviceIds, ?string $document, ?string $user): void
    {
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
        if ($serviceIds === []) {
            return;
        }

        $document = trim((string) $document);
        $document = $document !== '' ? mb_substr($document, 0, 15) : null;
        $historyUser = trim((string) $user) !== '' ? trim((string) $user) : 'anonimo';
        $services = DB::table('serviciocliente')
            ->whereIn('idservicioCliente', $serviceIds)
            ->lockForUpdate()
            ->get(['idservicioCliente', 'docReferencia']);

        foreach ($services as $service) {
            $previousDocument = trim((string) ($service->docReferencia ?? ''));
            if ($previousDocument === (string) ($document ?? '')) {
                continue;
            }

            $deviceId = $this->serviceDevice((int) $service->idservicioCliente);
            $phoneNumber = $deviceId !== null
                ? DB::table('detnumerosdispositivo')
                    ->where('dispositivoCliente_iddispositivoCliente', $deviceId)
                    ->orderByDesc('fechaAsignacion')
                    ->orderByDesc('iddetNumerosDispositivo')
                    ->value('numeroTelefonico_numeroTelefonico')
                : null;

            DB::table('serviciocliente')
                ->where('idservicioCliente', $service->idservicioCliente)
                ->update(['docReferencia' => $document]);

            DB::table('historial_servicio')->insert([
                'usuario_usuario' => $historyUser,
                'serv_usuario' => $historyUser,
                'servicioCliente_idservicioCliente' => $service->idservicioCliente,
                'fecha_accion' => Carbon::now()->format('Y-m-d H:i:s'),
                'motivo' => 'Actualización de documento',
                'descripcion' => 'Documento del servicio actualizado de '
                    . ($previousDocument !== '' ? $previousDocument : '(sin documento)')
                    . ' a ' . ($document ?? '(sin documento)'),
                'doc_referencia' => $document,
                'dispositivo' => $deviceId,
                'numerotelefono' => $phoneNumber,
            ]);
        }
    }

    /**
     * FASE 3: CANCELADO Y RENOVACIÓN (Subir Comprobante de Pago y Transacciones)
     * Transaccionalmente guarda la evidencia de pago, movimiento en bancos, transacción en detalleCXC,
     * deduce el saldo, actualiza a 'CANCELADO' y dispara la renovación del servicio.
     */
    public static function calculatePaymentBreakdown(
        float $grossAmount,
        bool $isRetention,
        float $availableCredit,
        bool $useCredit,
        float $cashReceived,
        bool $applyDeduction = true,
        bool $allowDeductionBelowThreshold = false,
        bool $preserveDeductionDecimals = false,
        bool $useGrossThreshold = true,
        float $deductionBaseReduction = 0
    ): array {
        $grossAmount = round(max(0, $grossAmount), 2);
        $deductionBase = round(max(0, $grossAmount - max(0, $deductionBaseReduction)), 2);
        $deductionRate = $isRetention ? 0.03 : 0.12;
        $deductionPrecision = $preserveDeductionDecimals || ($allowDeductionBelowThreshold && $isRetention) ? 2 : 0;
        $thresholdMet = $allowDeductionBelowThreshold || ($useGrossThreshold && $deductionBase >= 700);
        $deduction = $applyDeduction && $thresholdMet
            ? round($deductionBase * $deductionRate, $deductionPrecision)
            : 0.0;
        $afterDeduction = round($grossAmount - $deduction, 2);
        $creditApplied = $useCredit ? round(min($afterDeduction, max(0, $availableCredit)), 2) : 0.0;
        $cashDue = round(max(0, $afterDeduction - $creditApplied), 2);
        $cashApplied = round(min($cashDue, max(0, $cashReceived)), 2);
        $grossCashDue = round(max(0, $grossAmount - $creditApplied), 2);
        $newCredit = round(max(0, $cashReceived - $grossCashDue), 2);

        return [
            'gross' => $grossAmount,
            'deduction_rate' => $deductionRate,
            'deduction' => $deduction,
            'after_deduction' => $afterDeduction,
            'credit_available' => round(max(0, $availableCredit), 2),
            'credit_applied' => $creditApplied,
            'cash_due' => $cashDue,
            'cash_received' => round(max(0, $cashReceived), 2),
            'cash_applied' => $cashApplied,
            'new_credit' => $newCredit,
            'remaining_debt' => round(max(0, $grossAmount - $deduction - $creditApplied - $cashApplied), 2),
        ];
    }

    private function isDollarCurrency(int $currencyId): bool
    {
        $currency = DB::table('moneda')
            ->where('idmoneda', $currencyId)
            ->first(['detalle', 'simbolo']);
        if (!$currency) {
            return false;
        }

        $description = Str::ascii(mb_strtolower(trim((string) ($currency->detalle ?? '')), 'UTF-8'));
        $symbol = trim((string) ($currency->simbolo ?? ''));

        return $symbol === '$' || preg_match('/\b(dolar|dollar|usd)\b/i', $description) === 1;
    }

    private function activeTipoCambioRateForToday(): ?float
    {
        if (!Schema::hasTable('tipodecambio')) {
            return null;
        }

        $rate = DB::table('tipodecambio')
            ->whereDate('fecha', today()->toDateString())
            ->where('estado', '1')
            ->orderByDesc('fecha_actualizacion')
            ->orderByDesc('idtipodecambio')
            ->value('valor');

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null;
    }

    public static function creditInstallmentLabel(?int $currentInstallment = null, ?int $totalInstallments = null): string
    {
        $currentInstallment = $currentInstallment === null ? null : max(1, (int) $currentInstallment);
        $totalInstallments = $totalInstallments === null ? null : max(1, (int) $totalInstallments);

        if ($currentInstallment === null || $totalInstallments === null || $totalInstallments <= 1) {
            return 'Pendiente a credito';
        }

        return 'Pendiente a credito: ' . min($currentInstallment, $totalInstallments) . '/' . $totalInstallments;
    }

    public static function resolvePaymentState(
        float $remainingDebt,
        float $deduction,
        string $paymentMethod,
        bool $isRetention,
        ?string $periodEnd,
        ?Carbon $today = null,
        ?int $currentInstallment = null,
        ?int $totalInstallments = null,
        bool $isPartialPayment = false
    ): string {
        if (round(max(0, $remainingDebt), 2) <= 0) {
            return '3';
        }

        $method = mb_strtolower(trim($paymentMethod), 'UTF-8');
        if (str_contains($method, 'credito') || str_contains($method, 'crédito')) {
            return self::creditInstallmentLabel($currentInstallment, $totalInstallments);
        }

        if ($isPartialPayment) {
            return 'Pendiente Pago parcial';
        }

        $today ??= Carbon::today();
        if ($periodEnd && Carbon::parse($periodEnd)->startOfDay()->lt($today->copy()->startOfDay())) {
            return '4';
        }

        return 'Pendiente Pago parcial';
    }

    public static function automaticGenerationDate(?string $periodEnd): ?Carbon
    {
        if (!$periodEnd) {
            return null;
        }

        return Carbon::parse($periodEnd)->startOfMonth()->startOfDay();
    }

    public static function shouldRenewAfterFullPayment(?string $periodEnd): bool
    {
        return self::automaticGenerationDate($periodEnd) !== null;
    }

    public static function shouldGenerateNextPeriod(?string $state, ?string $periodEnd, ?Carbon $today = null): bool
    {
        $renewableStates = [
            '1',
            '2',
            '4',
            'PENDIENTE',
            'FACTURADO',
            'VENCIDO',
            'PENDIENTE PAGO PARCIAL',
            'PENDIENTE A CREDITO',
            'PENDIENTE AUTODETRACCIÓN',
            'PENDIENTE AUTODETRACCION',
            'PENDIENTE AUTORETENCIÓN',
            'PENDIENTE AUTORETENCION',
            'PENDIENTE A DETRACCIÓN',
            'PENDIENTE A DETRACCION',
            'PENDIENTE A RETENCIÓN',
            'PENDIENTE A RETENCION',
        ];
        $generationDate = self::automaticGenerationDate($periodEnd);
        $today ??= Carbon::today();
        $normalizedState = Str::upper(Str::ascii(trim((string) $state)));
        $normalizedRenewableStates = array_map(
            static fn(string $renewableState): string => Str::upper(Str::ascii($renewableState)),
            $renewableStates
        );

        return $generationDate !== null
            && (
                in_array($normalizedState, $normalizedRenewableStates, true)
                || preg_match('/^PENDIENTE A CREDITO:\s*\d+\s*\/\s*\d+$/', $normalizedState) === 1
            )
            && !$generationDate->gt($today->copy()->startOfDay());
    }

    public static function advancePeriodEnd(string $periodEnd, int $coveredPeriods, int $intervalMonths = 1): Carbon
    {
        $monthsToAdd = max(0, $coveredPeriods - 1) * max(1, $intervalMonths);

        return Carbon::parse($periodEnd)->addMonthsNoOverflow($monthsToAdd);
    }

    public static function advanceMonthsFromDescription(?string $description): int
    {
        if (preg_match('/(?:^|\s)-\s(\d{1,3})$/u', trim((string) $description), $matches) !== 1) {
            return 0;
        }

        $months = (int) $matches[1];
        return $months >= 2 && $months <= 120 ? $months : 0;
    }

    public static function descriptionWithAdvanceMonths(?string $description, int $months): string
    {
        $description = trim((string) $description);
        if ($months < 2 || $months > 120) {
            return mb_substr($description, 0, 100);
        }

        $suffix = ' - ' . $months;
        $prefix = mb_substr($description, 0, max(0, 100 - mb_strlen($suffix, 'UTF-8')), 'UTF-8');

        return rtrim($prefix) . $suffix;
    }

    public static function descriptionWithServiceComment(?string $description, ?string $comment): string
    {
        $description = trim((string) $description);
        $comment = trim((string) $comment);
        $advanceMonthsSuffix = '';
        if (preg_match('/^-\s+(\d{1,3})$/u', $comment, $advanceMatches) === 1) {
            $advanceMonthsSuffix = ' - ' . $advanceMatches[1];
            $comment = '';
        }
        if (preg_match(
            '/^((?:CXC\s+\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4}|REN-CXC-\d+\s+P\s+\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4})\s+SC-[0-9,]+)(?:\s+-\s+.*)?$/iu',
            $description,
            $matches
        ) !== 1) {
            return mb_substr($comment, 0, self::CXC_DESCRIPTION_MAX_LENGTH, 'UTF-8');
        }

        return self::appendServiceDescriptionComment($matches[1], $comment) . $advanceMonthsSuffix;
    }

    public static function visibleServiceComment(?string $description): string
    {
        $description = trim((string) $description);
        if (preg_match(
            '/^(?:CXC\s+\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4}|REN-CXC-\d+\s+P\s+\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4})\s+SC-[0-9,]+(?:\s+-\s+(.*))?$/iu',
            $description,
            $matches
        ) === 1) {
            return trim((string) ($matches[1] ?? ''));
        }

        return $description;
    }

    private static function appendServiceDescriptionComment(string $identifier, string $comment): string
    {
        $identifier = trim($identifier);
        $comment = trim($comment);
        if ($comment === '') {
            return mb_substr($identifier, 0, self::CXC_DESCRIPTION_MAX_LENGTH, 'UTF-8');
        }

        $availableLength = max(
            0,
            self::CXC_DESCRIPTION_MAX_LENGTH - mb_strlen($identifier, 'UTF-8') - 3
        );
        if ($availableLength === 0) {
            return mb_substr($identifier, 0, self::CXC_DESCRIPTION_MAX_LENGTH, 'UTF-8');
        }

        $comment = mb_substr($comment, 0, $availableLength, 'UTF-8');
        return $identifier . ' - ' . rtrim($comment);
    }

    public static function isPreviousBillingPeriod(?Carbon $periodEnd, ?Carbon $today = null): bool
    {
        if (!$periodEnd) {
            return false;
        }

        $today ??= Carbon::today();

        return $periodEnd->copy()->startOfMonth()->lt($today->copy()->startOfMonth());
    }

    public function saldoFavorDisponible(string $clientId, int $currencyId): float
    {
        if ($clientId === '' || $currencyId <= 0) {
            return 0.0;
        }

        $credits = DB::table('bancos as b')
            ->join('detallecxc as dc', 'dc.bancos_idbancos', '=', 'b.idbancos')
            ->join('cuentasporcobrar as origen', 'origen.idcuentasPorCobrar', '=', 'dc.cuentasPorCobrar_idcuentasPorCobrar')
            ->where('b.tipoMov', 'A')
            ->where('b.informacion', 'not like', '[ANULADO]%')
            ->where('dc.estado', '!=', '0')
            ->where('origen.cliente_idcliente', $clientId)
            ->where('dc.moneda_idmoneda', $currencyId)
            ->sum('b.monto');

        $used = DB::table('bancos as b')
            ->join('detallecxc as dc', 'dc.bancos_idbancos', '=', 'b.idbancos')
            ->join('cuentasporcobrar as destino', 'destino.idcuentasPorCobrar', '=', 'dc.cuentasPorCobrar_idcuentasPorCobrar')
            ->whereIn('b.tipoMov', ['C', 'S'])
            ->where(function ($query) {
                $query->where('b.informacion', 'like', 'Aplicación saldo a favor%')
                    ->orWhere('b.informacion', 'like', 'Nota de crédito:%');
            })
            ->where('b.informacion', 'not like', '[ANULADO]%')
            ->where('dc.estado', '!=', '0')
            ->where('destino.cliente_idcliente', $clientId)
            ->where('dc.moneda_idmoneda', $currencyId)
            ->sum('b.monto');

        return round(max(0, (float) $credits - (float) $used), 2);
    }

    public function notasCreditoDisponibles(string $clientId, int $currencyId): array
    {
        if ($clientId === '' || $currencyId <= 0) {
            return [];
        }

        if (! Schema::hasTable('nota_credito') || ! Schema::hasTable('nota_credito_aplicacion')) {
            return [];
        }

        $applied = DB::table('nota_credito_aplicacion')
            ->select('nota_credito_idnotacredito')
            ->where('estado', '1')
            ->groupBy('nota_credito_idnotacredito')
            ->selectRaw('SUM(monto) as monto_aplicado');

        return DB::table('nota_credito as nc')
            ->leftJoinSub($applied, 'aplicada', function ($join): void {
                $join->on('aplicada.nota_credito_idnotacredito', '=', 'nc.idnotacredito');
            })
            ->where('nc.cliente_idcliente', $clientId)
            ->where('nc.moneda_idmoneda', $currencyId)
            ->where('nc.estado', 'E')
            ->whereRaw('nc.monto > COALESCE(aplicada.monto_aplicado, 0)')
            ->select([
                'nc.idnotacredito',
                'nc.docReferencia',
                'nc.monto',
                'nc.descripcion',
                'nc.fechaEmision',
            ])
            ->selectRaw('ROUND(nc.monto - COALESCE(aplicada.monto_aplicado, 0), 2) as monto_disponible')
            ->orderBy('nc.fechaEmision')
            ->orderBy('nc.idnotacredito')
            ->get()
            ->map(fn ($note): array => [
                'idnotacredito' => (int) $note->idnotacredito,
                'docReferencia' => trim((string) ($note->docReferencia ?? '')),
                'descripcion' => trim((string) ($note->descripcion ?? '')),
                'fechaEmision' => $note->fechaEmision,
                'monto_disponible' => (float) $note->monto_disponible,
            ])
            ->all();
    }

    private function lockAvailableCreditNotes(array $noteIds, string $clientId, int $currencyId): array
    {
        $ids = collect($noteIds)
            ->filter(fn ($id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        if (count($ids) > 1) {
            throw new \RuntimeException('Solo se puede aplicar una nota de crédito por cobro.');
        }
        if ($ids === []) {
            return [];
        }

        if (! Schema::hasTable('nota_credito') || ! Schema::hasTable('nota_credito_aplicacion')) {
            throw new \RuntimeException('El módulo de notas de crédito no está disponible.');
        }

        $notes = DB::table('nota_credito')
            ->whereIn('idnotacredito', $ids)
            ->orderBy('idnotacredito')
            ->lockForUpdate()
            ->get();
        if ($notes->count() !== count($ids)) {
            throw new \RuntimeException('Una de las notas de crédito seleccionadas ya no existe.');
        }

        $appliedAmounts = DB::table('nota_credito_aplicacion')
            ->whereIn('nota_credito_idnotacredito', $ids)
            ->where('estado', '1')
            ->select('nota_credito_idnotacredito')
            ->groupBy('nota_credito_idnotacredito')
            ->selectRaw('SUM(monto) as monto_aplicado')
            ->pluck('monto_aplicado', 'nota_credito_idnotacredito');

        $result = [];
        foreach ($notes as $note) {
            if (
                (string) $note->cliente_idcliente !== $clientId
                || (int) $note->moneda_idmoneda !== $currencyId
                || (string) $note->estado !== 'E'
            ) {
                throw new \RuntimeException('Las notas seleccionadas deben estar emitidas y corresponder al cliente y moneda del cobro.');
            }

            $available = round((float) $note->monto - (float) ($appliedAmounts[$note->idnotacredito] ?? 0), 2);
            if ($available <= 0) {
                throw new \RuntimeException('Una de las notas de crédito seleccionadas ya no tiene saldo disponible.');
            }
            $result[] = [
                'idnotacredito' => (int) $note->idnotacredito,
                'monto_disponible' => $available,
            ];
        }

        return $result;
    }

    public function procesarPagoGrupo(array $cxcIds, array $pagoData, UploadedFile|string|null $fileComprobante = null): array
    {
        $ids = collect($cxcIds)->filter(fn ($id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            throw new \RuntimeException('Debe seleccionar al menos una cuenta por cobrar.');
        }

        $storedPath = $fileComprobante instanceof UploadedFile
            ? $fileComprobante->store('comprobantes-pago/cxc', 'public')
            : $fileComprobante;
        $storedByService = $fileComprobante instanceof UploadedFile;
        $withholdingProof = $pagoData['withholding_proof'] ?? null;
        $withholdingProofPath = $withholdingProof instanceof UploadedFile
            ? $withholdingProof->store('comprobantes-pago/cxc/detraccion-retencion', 'public')
            : null;
        if ($withholdingProof instanceof UploadedFile && !$withholdingProofPath) {
            throw new \RuntimeException('No se pudo guardar el comprobante de detracción/retención.');
        }
        $storedWithholdingProof = $withholdingProof instanceof UploadedFile;

        try {
            return DB::transaction(function () use ($ids, $pagoData, $storedPath, $withholdingProofPath): array {
                $unlocked = DB::table('cuentasporcobrar')->whereIn('idcuentasPorCobrar', $ids)
                    ->orderBy('idcuentasPorCobrar')->get();
                if ($unlocked->count() !== count($ids)) {
                    throw new \RuntimeException('Una de las cuentas por cobrar seleccionadas ya no existe.');
                }
                $quotationOperation = ($pagoData['origen_pago'] ?? '') === 'cotizacion';
                $quotationReceivables = $unlocked->filter(
                    fn ($cxc): bool => str_starts_with((string) ($cxc->descripcion ?? ''), 'COTIZACION:')
                );
                if (
                    ($quotationOperation && ($quotationReceivables->count() !== count($ids) || count($ids) !== 1))
                    || (!$quotationOperation && $quotationReceivables->isNotEmpty())
                ) {
                    throw new \RuntimeException('Las cuentas de cotización y de servicios deben procesarse por separado.');
                }

                $clientIds = $unlocked->pluck('cliente_idcliente')->map(fn ($id): string => (string) $id)->unique();
                $currencyIds = $unlocked->pluck('moneda_idmoneda')->map(fn ($id): int => (int) $id)->unique();
                if ($clientIds->count() !== 1 || $currencyIds->count() !== 1) {
                    throw new \RuntimeException('Las cuentas deben pertenecer al mismo cliente y moneda.');
                }

                $clientId = (string) $clientIds->first();
                $currencyId = (int) $currencyIds->first();
                $client = DB::table('cliente')->where('idcliente', $clientId)->lockForUpdate()->first();
                if (!$client) {
                    throw new \RuntimeException('No se encontró el cliente de la cuenta por cobrar.');
                }

                $cxcs = DB::table('cuentasporcobrar')->whereIn('idcuentasPorCobrar', $ids)
                    ->orderBy('idcuentasPorCobrar')->lockForUpdate()->get();
                $isPartialPaymentCompletion = filter_var(
                    $pagoData['completar_pago_parcial'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                );
                $currencyMode = ($pagoData['payment_currency_mode'] ?? 'same') === 'other' ? 'other' : 'same';
                $applyWithholding = $quotationOperation || $currencyMode !== 'other';
                $partialPaymentOriginalGross = round(
                    max(0, (float) ($pagoData['partial_payment_original_gross'] ?? 0)),
                    2
                );
                $partialGroupStates = [
                    'pendiente pago parcial',
                    'facturado',
                    'vencido',
                    'pendiente',
                    '1',
                    '2',
                    'cancelado detracción',
                    'pendiente autodetracción',
                    'pendiente autoretención',
                    'pendiente a detracción',
                    'pendiente a retención',
                ];
                $existingPendingWithholdingAmount = 0.0;
                $existingPendingWithholdingByCxc = [];
                if ($isPartialPaymentCompletion) {
                    $pendingDetails = DB::table('detallecxc')
                        ->whereIn('cuentasPorCobrar_idcuentasPorCobrar', $cxcs->pluck('idcuentasPorCobrar'))
                        ->where('estado', '0')
                        ->where(function ($query): void {
                            $query->where('descripcion', 'like', 'Detracción pendiente:%')
                                ->orWhere('descripcion', 'like', 'Retención pendiente:%');
                        })
                        ->get([
                            'cuentasPorCobrar_idcuentasPorCobrar',
                            'descripcion',
                        ]);
                    foreach ($pendingDetails as $pendingDetail) {
                        if (preg_match(
                            '/:\s*([0-9]+(?:\.[0-9]{1,2})?)/',
                            (string) $pendingDetail->descripcion,
                            $pendingAmountMatch
                        ) !== 1) {
                            continue;
                        }
                        $pendingCxcId = (int) $pendingDetail->cuentasPorCobrar_idcuentasPorCobrar;
                        $pendingAmount = round((float) $pendingAmountMatch[1], 2);
                        $existingPendingWithholdingByCxc[$pendingCxcId] = round(
                            ($existingPendingWithholdingByCxc[$pendingCxcId] ?? 0) + $pendingAmount,
                            2
                        );
                    }
                    $existingPendingWithholdingAmount = round(array_sum($existingPendingWithholdingByCxc), 2);
                }
                if ($isPartialPaymentCompletion && $cxcs->contains(
                    fn ($cxc): bool => mb_strtolower(trim((string) $cxc->estado), 'UTF-8') !== 'pendiente pago parcial'
                        && (
                            $partialPaymentOriginalGross <= 0
                            || !in_array(mb_strtolower(trim((string) $cxc->estado), 'UTF-8'), $partialGroupStates, true)
                            || trim((string) ($cxc->docReferencia ?? '')) === ''
                        )
                )) {
                    throw new \RuntimeException('Una de las cuentas ya no está pendiente de completar su pago.');
                }
                $pendingWithholdingStates = [
                    'cancelado detracción',
                    'pendiente autodetracción',
                    'pendiente autoretención',
                    'pendiente a detracción',
                    'pendiente a retención',
                ];
                if ($cxcs->contains(function ($cxc) use (
                    $isPartialPaymentCompletion,
                    $existingPendingWithholdingByCxc,
                    $pendingWithholdingStates
                ): bool {
                    $cxcId = (int) $cxc->idcuentasPorCobrar;
                    $state = mb_strtolower(trim((string) $cxc->estado), 'UTF-8');
                    $hasPendingWithholding = in_array($state, $pendingWithholdingStates, true);

                    return (float) $cxc->montoActual < -0.005
                        || in_array($state, ['3', 'cancelado'], true)
                        || ($hasPendingWithholding && (
                            !$isPartialPaymentCompletion
                            || ($existingPendingWithholdingByCxc[$cxcId] ?? 0) <= 0
                        ))
                        || ((float) $cxc->montoActual <= 0.005 && !$this->isZeroValueCxcReceivable($cxc));
                })) {
                    throw new \RuntimeException('Una de las cuentas seleccionadas ya no tiene deuda pendiente.');
                }
                $paymentMethod = DB::table('formapago')
                    ->where('idformaPago', (int) ($pagoData['formaPago_idformaPago'] ?? 0))
                    ->value('detalle');
                $groupServiceIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($pagoData['servicio_ids'] ?? [])
                ))));
                $serviceAmountsById = $groupServiceIds === []
                    ? []
                    : DB::table('serviciocliente')
                        ->whereIn('idservicioCliente', $groupServiceIds)
                        ->pluck('monto', 'idservicioCliente')
                        ->map(fn ($amount): float => (float) $amount)
                        ->all();
                $serviceIdsByCxc = [];
                $assignedServiceIds = [];
                foreach ($cxcs as $groupCxc) {
                    $groupCxcId = (int) $groupCxc->idcuentasPorCobrar;
                    $serviceIdsByCxc[$groupCxcId] = $this->serviceIdsForCxc(
                        $groupCxc,
                        $groupServiceIds,
                        $serviceAmountsById,
                        $assignedServiceIds,
                        $cxcs->count() === 1
                    );
                    $assignedServiceIds = array_values(array_unique(array_merge(
                        $assignedServiceIds,
                        $serviceIdsByCxc[$groupCxcId]
                    )));
                }
                $renewalCxcId = (int) ($pagoData['renewal_cxc_id'] ?? 0);
                $renewalCxcIds = array_fill_keys(array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($pagoData['renewal_cxc_ids'] ?? $ids)
                )))), true);
                if ($renewalCxcId > 0 && isset($serviceIdsByCxc[$renewalCxcId])) {
                    $serviceIdsByCxc[$renewalCxcId] = array_values(array_unique(array_merge(
                        $serviceIdsByCxc[$renewalCxcId],
                        array_diff($groupServiceIds, $assignedServiceIds)
                    )));
                }
                foreach ($cxcs as $groupCxc) {
                    if (
                        abs((float) $groupCxc->montoActual) <= 0.005
                        && ($serviceIdsByCxc[(int) $groupCxc->idcuentasPorCobrar] ?? []) === []
                        && !$this->isZeroValueQuotationReceivable($groupCxc)
                    ) {
                        throw new \RuntimeException('No se pudo identificar el servicio asociado a una cuenta por cobrar de importe cero.');
                    }
                }
                $this->persistCxcServiceLinks($serviceIdsByCxc, $serviceAmountsById);

                $advancePeriods = (int) ($pagoData['adelanto_meses'] ?? 0);
                $advanceServiceIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($pagoData['servicio_ids'] ?? [])
                ))));
                $advancePeriodAmount = 0.0;
                $advanceAlreadyInCxc = false;
                $advanceFrom = null;
                $advanceUntil = null;
                if ($advancePeriods > 0) {
                    $renewalCxcId = (int) ($pagoData['renewal_cxc_id'] ?? $ids[0]);
                    $renewalCxc = $cxcs->firstWhere('idcuentasPorCobrar', $renewalCxcId);
                    $services = DB::table('serviciocliente')->whereIn('idservicioCliente', $advanceServiceIds)->get();
                    $tipoCobro = $renewalCxc
                        ? DB::table('tipocobro')->where('idtipoCobros', $renewalCxc->tipoCobro_idtipoCobros)->first()
                        : null;
                    if (!$renewalCxc || $services->isEmpty() || strtoupper(trim((string) ($tipoCobro->recurrencia ?? ''))) !== 'M'
                        || (int) ($tipoCobro->tiempo ?? 0) <= 0) {
                        throw new \RuntimeException('El adelanto requiere una CXC vinculada a servicios con cobro mensual.');
                    }

                    $currentPeriod = $this->periodFromDescription((string) ($renewalCxc->descripcion ?? ''));
                    $advanceFrom = $renewalCxc->fechaCancelacion ?? ($currentPeriod[1] ?? null);
                    if (!$advanceFrom) {
                        throw new \RuntimeException('No se pudo determinar la fecha final del periodo que se está pagando.');
                    }
                    $advanceUntil = self::advancePeriodEnd(
                        (string) $advanceFrom,
                        $advancePeriods,
                        (int) $tipoCobro->tiempo
                    )->toDateString();
                    $storedAdvancePeriods = self::advanceMonthsFromDescription((string) ($renewalCxc->descripcion ?? ''));
                    if ($storedAdvancePeriods > 1 && $storedAdvancePeriods !== $advancePeriods) {
                        throw new \RuntimeException('La cantidad de mensualidades adelantadas no coincide con la factura.');
                    }
                    $advanceAlreadyInCxc = $storedAdvancePeriods === $advancePeriods;
                    if (!$advanceAlreadyInCxc) {
                        $advancePeriodAmount = round(
                            (float) $services->sum('monto') * max(0, $advancePeriods - 1),
                            2
                        );
                    }
                }

                $currentDebt = round((float) $cxcs->sum('montoActual'), 2);
                if (
                    $isPartialPaymentCompletion
                    && (
                        ($pagoData['modo_pago'] ?? null) !== 'parcial'
                        || filter_var($pagoData['usar_saldo_favor'] ?? false, FILTER_VALIDATE_BOOLEAN)
                        || !empty($pagoData['nota_credito_ids'])
                    )
                ) {
                    throw new \RuntimeException('El pago pendiente debe registrarse en efectivo, sin saldo a favor ni notas de crédito.');
                }
                $gross = round($currentDebt + $advancePeriodAmount, 2);
                $selectedCreditNotes = $this->lockAvailableCreditNotes(
                    (array) ($pagoData['nota_credito_ids'] ?? []),
                    $clientId,
                    $currencyId
                );
                $selectedNoteCredit = round((float) collect($selectedCreditNotes)->sum('monto_disponible'), 2);
                $deductionBaseGross = round(max(0, $gross - $selectedNoteCredit), 2);
                $isRetention = $quotationOperation
                    && array_key_exists('is_retention_por_tipo_servicio', $pagoData)
                    ? filter_var($pagoData['is_retention_por_tipo_servicio'], FILTER_VALIDATE_BOOLEAN)
                    : (string) ($client->detraccion ?? '') === '1';
                $isUsdServiceDetraction = ($pagoData['origen_pago'] ?? '') === 'servicios_por_vencer'
                    && $currencyMode === 'same'
                    && !$isRetention
                    && $this->isDollarCurrency($currencyId);
                $usdTipoCambio = $isUsdServiceDetraction
                    ? $this->activeTipoCambioRateForToday()
                    : null;
                if ($isUsdServiceDetraction && $usdTipoCambio === null) {
                    throw new \RuntimeException('No hay un tipo de cambio activo para hoy. Actualízalo antes de registrar el cobro en dólares.');
                }
                $usdServiceDetractionEligible = $usdTipoCambio !== null
                    && round($deductionBaseGross * $usdTipoCambio, 2) >= 700;
                $partialCompletionDeduction = 0.0;
                if ($isPartialPaymentCompletion) {
                    $originalDebt = $partialPaymentOriginalGross > 0
                        ? $partialPaymentOriginalGross
                        : round((float) $cxcs->sum(
                        fn ($cxc): float => max(0, (float) $cxc->montoOriginal)
                        ), 2);
                    if ($existingPendingWithholdingAmount > $currentDebt + 0.01) {
                        throw new \RuntimeException('La detracción/retención pendiente supera el saldo actual de las cuentas.');
                    }
                    $partialCompletionDeduction = $existingPendingWithholdingAmount > 0
                        ? $existingPendingWithholdingAmount
                        : ($applyWithholding
                            ? self::calculatePaymentBreakdown(
                            $originalDebt,
                            $isRetention,
                            0,
                            false,
                            0,
                            true,
                            $usdServiceDetractionEligible,
                            $usdServiceDetractionEligible,
                            !$isUsdServiceDetraction
                        )['deduction']
                            : 0.0);
                    $partialCompletionDeduction = round(min($currentDebt, $partialCompletionDeduction), 2);
                    $withholdingDecision = $partialCompletionDeduction > 0 ? 'pending' : '';
                    $expectedCashPayment = round($currentDebt - $partialCompletionDeduction, 2);
                    if (abs(round((float) ($pagoData['montoPago'] ?? 0), 2) - $expectedCashPayment) > 0.005) {
                        throw new \RuntimeException(sprintf(
                            'El efectivo pendiente debe ser S/ %s; la detracción/retención pendiente es S/ %s.',
                            number_format($expectedCashPayment, 2, '.', ','),
                            number_format($partialCompletionDeduction, 2, '.', ',')
                        ));
                    }
                }
                $applyDeduction = filter_var($pagoData['aplicar_deduccion'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $useCredit = filter_var($pagoData['usar_saldo_favor'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $availableBankCredit = 0.0;
                if ($useCredit) {
                    $availableBankCredit = $this->saldoFavorDisponible($clientId, $currencyId);
                    if (isset($pagoData['monto_saldo_favor']) && is_numeric($pagoData['monto_saldo_favor'])) {
                        $requestedBankCredit = round(max(0, (float) $pagoData['monto_saldo_favor']), 2);
                        $availableBankCredit = min($availableBankCredit, $requestedBankCredit);
                    }
                }
                $availableCredit = round($availableBankCredit + $selectedNoteCredit, 2);
                $applyCredit = $useCredit || $selectedNoteCredit > 0;
                $mode = ($pagoData['modo_pago'] ?? 'total') === 'parcial' ? 'parcial' : 'total';
                $withholdingDecision = $isPartialPaymentCompletion
                    ? ($partialCompletionDeduction > 0 ? 'pending' : '')
                    : ($applyWithholding
                        ? strtolower(trim((string) ($pagoData['withholding_decision'] ?? '')))
                        : '');
                $partialWithholdingPayment = $quotationOperation && $withholdingDecision === 'partial_pending';
                $serviceGrossRetentionPayment = !$quotationOperation
                    && $mode === 'total'
                    && $isRetention
                    && $withholdingDecision === 'full_pending';
                $applyDeductionToPayment = $applyDeduction
                    && $applyWithholding
                    && !$serviceGrossRetentionPayment
                    && !$partialWithholdingPayment
                    && ($quotationOperation || $mode === 'total' || $withholdingDecision !== '');
                $preview = self::calculatePaymentBreakdown(
                    $gross,
                    $isRetention,
                    $availableCredit,
                    $applyCredit,
                    0,
                    $applyDeductionToPayment || $partialWithholdingPayment,
                    $quotationOperation || $usdServiceDetractionEligible,
                    $usdServiceDetractionEligible,
                    !$isUsdServiceDetraction,
                    $selectedNoteCredit
                );
                if ($isPartialPaymentCompletion) {
                    $preview['deduction'] = $partialCompletionDeduction;
                    $preview['cash_due'] = round($currentDebt - $partialCompletionDeduction, 2);
                }

                if ($currencyMode === 'other') {
                    $received = round((float) ($pagoData['monto_cancelado'] ?? 0), 2);
                    $rate = round((float) ($pagoData['tipo_cambio'] ?? 0), 8);
                    $paymentCurrencyId = (int) ($pagoData['currency_selector'] ?? 0);
                    $cashReceived = self::convertPaymentAmountToDebtCurrency(
                        $received,
                        $rate,
                        $currencyId,
                        $paymentCurrencyId
                    );
                    if (!$quotationOperation && $mode === 'total') {
                        $expectedPaymentAmount = self::convertPaymentAmountToDebtCurrency(
                            $preview['cash_due'],
                            $rate,
                            $paymentCurrencyId,
                            $currencyId
                        );
                        if (abs($received - $expectedPaymentAmount) <= 0.005) {
                            $cashReceived = $preview['cash_due'];
                        }
                    }
                } else {
                    $rate = 1.0;
                    if ($mode === 'total' && $withholdingDecision === 'full_pending') {
                        $cashReceived = round(max(0, (float) (
                            $pagoData['montoPago']
                            ?? $pagoData['monto_factura']
                            ?? $gross
                        )), 2);
                    } elseif ($mode === 'total' && $advancePeriods <= 0) {
                        $cashReceived = round(max(0, (float) (
                            $pagoData['montoPago']
                            ?? $pagoData['monto_factura']
                            ?? $preview['cash_due']
                        )), 2);
                    } else {
                        $cashReceived = round(max(0, (float) ($pagoData['montoPago'] ?? 0)), 2);
                    }
                }

                if (
                    !$quotationOperation
                    && !$isPartialPaymentCompletion
                    && $mode === 'parcial'
                    && $withholdingDecision === ''
                    && $currencyMode === 'same'
                    && !$applyCredit
                    && $advancePeriods <= 0
                ) {
                    $withholdingBreakdown = self::calculatePaymentBreakdown(
                        $gross,
                        $isRetention,
                        0,
                        false,
                        0,
                        true,
                        $usdServiceDetractionEligible,
                        $usdServiceDetractionEligible,
                        !$isUsdServiceDetraction
                    );
                    if (
                        $withholdingBreakdown['deduction'] > 0
                        && $cashReceived + 0.01 < $withholdingBreakdown['cash_due']
                        && $withholdingBreakdown['cash_due'] - $cashReceived <= 1.00
                    ) {
                        $withholdingDecision = 'partial_pending';
                        $partialWithholdingPayment = true;
                        $pagoData['withholding_decision'] = $withholdingDecision;
                        $preview = $withholdingBreakdown;
                    }
                }

                if ($existingPendingWithholdingAmount > 0) {
                    $cashAvailableBeforeWithholding = round(max(
                        0,
                        $gross - $preview['credit_applied'] - $existingPendingWithholdingAmount
                    ), 2);
                    if ($cashReceived > $cashAvailableBeforeWithholding + 0.01) {
                        throw new \RuntimeException(
                            'El monto en efectivo supera el saldo pendiente sin incluir la detracción/retención.'
                        );
                    }
                    if ($cashReceived + 0.01 < $cashAvailableBeforeWithholding) {
                        $mode = 'parcial';
                    }
                }

                if (
                    $preview['deduction'] > 0
                    && !$partialWithholdingPayment
                    && ($mode === 'total' || $withholdingDecision !== '')
                    && !($mode === 'parcial' && $withholdingDecision === 'paid')
                    && $cashReceived + 0.01 < $preview['cash_due']
                ) {
                    throw new \RuntimeException('El monto pagado debe cubrir al menos el neto calculado.');
                }

                $withholdingPending = 0.0;
                $cashHeldForWithholding = 0.0;
                if ($isPartialPaymentCompletion) {
                    $withholdingPending = $partialCompletionDeduction;
                    $breakdown = [
                        'gross' => $currentDebt,
                        'deduction_rate' => $isRetention ? 0.03 : 0.12,
                        'deduction' => 0.0,
                        'after_deduction' => round($currentDebt - $partialCompletionDeduction, 2),
                        'credit_available' => 0.0,
                        'credit_applied' => 0.0,
                        'cash_due' => round($currentDebt - $partialCompletionDeduction, 2),
                        'cash_received' => $cashReceived,
                        'cash_applied' => $cashReceived,
                        'new_credit' => 0.0,
                        'remaining_debt' => $withholdingPending,
                    ];
                } elseif ($partialWithholdingPayment) {
                    $breakdown = self::calculatePaymentBreakdown(
                        $gross,
                        $isRetention,
                        $availableCredit,
                        $applyCredit,
                        $cashReceived,
                        false,
                        $quotationOperation || $usdServiceDetractionEligible,
                        $usdServiceDetractionEligible,
                        !$isUsdServiceDetraction
                    );
                    $withholdingPending = $preview['deduction'];
                } elseif ($preview['deduction'] > 0 && in_array($withholdingDecision, ['paid', 'pending', 'full_pending'], true)) {
                    if ($withholdingDecision === 'paid') {
                        $breakdown = self::calculatePaymentBreakdown(
                            $gross,
                            $isRetention,
                            $availableCredit,
                            $applyCredit,
                            $cashReceived,
                            $applyDeductionToPayment,
                            $quotationOperation || $usdServiceDetractionEligible,
                            $usdServiceDetractionEligible,
                            !$isUsdServiceDetraction,
                            $selectedNoteCredit
                        );
                    } else {
                        $expectedReceived = $withholdingDecision === 'full_pending'
                            ? round($gross - $preview['credit_applied'], 2)
                            : $preview['cash_due'];
                        if ($withholdingDecision === 'full_pending' && $cashReceived + 0.01 < $expectedReceived) {
                            throw new \RuntimeException('El monto no coincide con la opción de detracción/retención seleccionada.');
                        }

                        $breakdown = self::calculatePaymentBreakdown(
                            $gross,
                            $isRetention,
                            $availableCredit,
                            $applyCredit,
                            0,
                            false,
                            $quotationOperation || $usdServiceDetractionEligible,
                            $usdServiceDetractionEligible,
                            !$isUsdServiceDetraction
                        );
                        $breakdown['deduction'] = 0.0;
                        $breakdown['credit_applied'] = $preview['credit_applied'];
                        $breakdown['cash_due'] = $preview['cash_due'];
                        $breakdown['cash_received'] = $cashReceived;
                        $breakdown['cash_applied'] = $preview['cash_due'];
                        $breakdown['new_credit'] = $withholdingDecision === 'full_pending'
                            ? round(max(0, $cashReceived - $expectedReceived), 2)
                            : ($withholdingDecision === 'pending'
                                ? round(max(0, $cashReceived - $preview['cash_due']), 2)
                                : 0.0);
                        $breakdown['remaining_debt'] = $preview['deduction'];
                        $withholdingPending = $preview['deduction'];
                        $cashHeldForWithholding = $withholdingDecision === 'full_pending'
                            ? $preview['deduction']
                            : 0.0;
                    }
                } elseif ($preview['deduction'] > 0 && $cashReceived + 0.01 >= $preview['cash_due']) {
                    throw new \RuntimeException('Confirma si la detracción/retención ya fue pagada antes de guardar.');
                } else {
                    $breakdown = self::calculatePaymentBreakdown(
                        $gross,
                        $isRetention,
                        $availableCredit,
                        $applyCredit,
                        $cashReceived,
                        $applyDeductionToPayment,
                        $quotationOperation || $usdServiceDetractionEligible,
                        $usdServiceDetractionEligible,
                        !$isUsdServiceDetraction,
                        $selectedNoteCredit
                    );
                }
                if (
                    $existingPendingWithholdingAmount > 0
                    && $breakdown['remaining_debt'] <= $existingPendingWithholdingAmount + 0.01
                ) {
                    $withholdingPending = $existingPendingWithholdingAmount;
                }

                if ($advancePeriods > 0 && $breakdown['remaining_debt'] > 0) {
                    throw new \RuntimeException('El monto ingresado no cubre las cuentas seleccionadas y los periodos adelantados.');
                }
                if ($advancePeriods > 0 && $breakdown['new_credit'] > 0.01) {
                    throw new \RuntimeException('Con mensualidades adelantadas, el monto debe coincidir con los periodos indicados; el excedente no se registra como saldo a favor.');
                }
                $hasOnlyZeroValueCxcs = $cxcs->every(
                    fn ($cxc): bool => $this->isZeroValueCxcReceivable($cxc)
                );
                if (
                    $breakdown['deduction'] + $breakdown['credit_applied'] + $breakdown['cash_applied'] <= 0
                    && !$hasOnlyZeroValueCxcs
                ) {
                    throw new \RuntimeException('El monto de pago, detracción/retención y saldo a favor no cubren ninguna parte de la deuda.');
                }
                if (
                    $mode === 'total'
                    && $existingPendingWithholdingAmount <= 0
                    && $cashReceived + 0.01 < $preview['cash_due']
                ) {
                    throw new \RuntimeException(sprintf(
                        'El efectivo ingresado (S/ %s) no cubre el saldo pendiente de S/ %s. Deuda seleccionada: S/ %s; detracción/retención: S/ %s; créditos: S/ %s. Periodos vencidos explícitamente seleccionados: %d.',
                        number_format($cashReceived, 2, '.', ','),
                        number_format($preview['cash_due'], 2, '.', ','),
                        number_format($currentDebt + $advancePeriodAmount, 2, '.', ','),
                        number_format($preview['deduction'], 2, '.', ','),
                        number_format($preview['credit_applied'], 2, '.', ','),
                        count((array) ($pagoData['period_cxc_ids'] ?? []))
                    ));
                }
                if ($mode === 'parcial' && $cashReceived <= 0 && $breakdown['remaining_debt'] > 0) {
                    throw new \RuntimeException('Debe indicar el monto en efectivo recibido para el pago parcial.');
                }

                $deductionRemaining = $breakdown['deduction'];
                $creditRemaining = $breakdown['credit_applied'];
                $noteCreditRemaining = min($breakdown['credit_applied'], $selectedNoteCredit);
                $appliedNoteCredit = 0.0;
                $appliedBankCredit = 0.0;
                $noteBalancesById = collect($selectedCreditNotes)
                    ->mapWithKeys(fn (array $note): array => [
                        $note['idnotacredito'] => $note['monto_disponible'],
                    ])
                    ->all();
                $cashAppliedRemaining = $breakdown['cash_applied'];
                $newCreditRemaining = $breakdown['new_credit'];
                $currentDebtAfterDeduction = max(0, $currentDebt - min($currentDebt, $breakdown['deduction']));
                $currentDebtAfterCredit = max(0, $currentDebtAfterDeduction - min($currentDebtAfterDeduction, $breakdown['credit_applied']));
                $currentCashRequired = min($breakdown['cash_applied'], $currentDebtAfterCredit);
                $advanceCashApplied = $advanceAlreadyInCxc
                    ? 0.0
                    : min($advancePeriodAmount, max(0, $breakdown['cash_applied'] - $currentCashRequired));
                $pendingWithholdingByCxc = [];
                if ($withholdingPending > 0 && $currentDebt > 0) {
                    $pendingWithholdingRemaining = $withholdingPending;
                    if ($existingPendingWithholdingByCxc !== []) {
                        if (abs($existingPendingWithholdingAmount - $withholdingPending) > 0.01) {
                            throw new \RuntimeException('El detalle de detracción/retención pendiente no coincide con el saldo pendiente del grupo.');
                        }
                        foreach ($cxcs as $pendingCxc) {
                            $pendingWithholdingByCxc[(int) $pendingCxc->idcuentasPorCobrar] =
                                $existingPendingWithholdingByCxc[(int) $pendingCxc->idcuentasPorCobrar] ?? 0.0;
                        }
                    } else {
                        foreach ($cxcs as $index => $pendingCxc) {
                            $pendingDebt = round((float) $pendingCxc->montoActual, 2);
                            $pendingAmount = $index === $cxcs->count() - 1
                                ? $pendingWithholdingRemaining
                                : round($withholdingPending * $pendingDebt / $currentDebt, 2);
                            $pendingAmount = round(min($pendingDebt, max(0, $pendingAmount)), 2);
                            $pendingWithholdingByCxc[(int) $pendingCxc->idcuentasPorCobrar] = $pendingAmount;
                            $pendingWithholdingRemaining = round($pendingWithholdingRemaining - $pendingAmount, 2);
                        }
                    }
                }
                $isGroupedCreditPlan = $cxcs->count() > 1
                    && (int) ($pagoData['canCuotas'] ?? 0) > 1
                    && str_contains(Str::ascii(mb_strtolower((string) $paymentMethod, 'UTF-8')), 'credito');
                $groupWithholdingBankId = null;
                $groupWithholdingAmount = round((float) ($breakdown['deduction'] ?? 0), 2);
                if (!$quotationOperation && $groupWithholdingAmount > 0) {
                    $groupWithholdingLabel = $isRetention ? 'Retención' : 'Detracción';
                    $withholdingDateTime = $this->paymentDateTime(
                        (string) ($pagoData['withholding_fecha'] ?? $pagoData['fechaPago'] ?? '')
                    );
                    $groupWithholdingInformation = $this->serviceWithholdingMovementInformation(
                        $cxcs->first(),
                        $groupWithholdingLabel,
                        $withholdingDateTime,
                        trim((string) ($pagoData['withholding_description'] ?? ''))
                    );
                    $groupWithholdingBankId = DB::table('bancos')->insertGetId([
                        'entidadBancaria_identidadBancaria' => $this->bancoNacionId(),
                        'fechaRegistro' => $withholdingDateTime,
                        'informacion' => mb_substr($groupWithholdingInformation, 0, self::BANK_INFORMATION_MAX_LENGTH, 'UTF-8'),
                        'monto' => $groupWithholdingAmount,
                        'tipoMov' => 'T',
                    ]);
                    if ($withholdingProofPath) {
                        DB::table('evidenciapago')->insert([
                            'fechaCarga' => now()->format('Y-m-d H:i:s'),
                            'archivo' => $withholdingProofPath,
                            'bancos_idbancos' => $groupWithholdingBankId,
                        ]);
                    }
                }
                $installments = count($ids) === 1 || $isGroupedCreditPlan
                    ? $this->buildPaymentInstallments($pagoData, $breakdown['cash_due'])
                    : [];
                if ($isGroupedCreditPlan && $installments !== [] && $withholdingPending > 0) {
                    throw new \RuntimeException('Los planes de crédito agrupados no admiten detracción o retención pendiente.');
                }
                $cashAppliedByCxc = $isGroupedCreditPlan && $installments !== []
                    ? $this->allocateCreditPlanCashAcrossReceivables(
                        $cxcs,
                        $breakdown['cash_applied'],
                        $breakdown['deduction'],
                        $breakdown['credit_applied'],
                        $pendingWithholdingByCxc
                    )
                    : [];
                $allocatePartialCashProportionally = !$isGroupedCreditPlan
                    && $cxcs->count() > 1
                    && (
                        $isPartialPaymentCompletion
                        || (
                            $mode === 'parcial'
                            && $breakdown['deduction'] <= 0.005
                            && $breakdown['credit_applied'] <= 0.005
                        )
                    );
                if ($allocatePartialCashProportionally) {
                    $cashCapacitiesByCxc = [];
                    foreach ($cxcs as $cxc) {
                        $cxcId = (int) $cxc->idcuentasPorCobrar;
                        $cashCapacitiesByCxc[$cxcId] = max(
                            0,
                            (float) $cxc->montoActual - (float) ($pendingWithholdingByCxc[$cxcId] ?? 0)
                        );
                    }
                    $cashAppliedByCxc = $this->allocateAmountProportionally(
                        $cashCapacitiesByCxc,
                        (float) $breakdown['cash_applied']
                    );
                }
                $results = [];
                $paymentItems = [];
                $cashReceivedInPaymentCurrencyAllocated = 0.0;
                foreach ($cxcs as $index => $cxc) {
                    $debt = round((float) $cxc->montoActual, 2);
                    $deduction = round(min($debt, $deductionRemaining), 2);
                    $deductionRemaining = round($deductionRemaining - $deduction, 2);
                    $afterDeduction = round(max(0, $debt - $deduction), 2);
                    $pendingWithholdingForCxc = $pendingWithholdingByCxc[(int) $cxc->idcuentasPorCobrar] ?? 0.0;
                    $creditLimit = round(max(0, $afterDeduction - $pendingWithholdingForCxc), 2);
                    $credit = round(min($creditLimit, $creditRemaining), 2);
                    $creditRemaining = round($creditRemaining - $credit, 2);
                    $noteCredit = round(min($credit, $noteCreditRemaining), 2);
                    $noteCreditRemaining = round($noteCreditRemaining - $noteCredit, 2);
                    $bankCredit = round($credit - $noteCredit, 2);
                    $appliedNoteCredit = round($appliedNoteCredit + $noteCredit, 2);
                    $appliedBankCredit = round($appliedBankCredit + $bankCredit, 2);
                    $afterCredit = round(max(0, $afterDeduction - $credit), 2);
                    $cashLimit = round(max(0, $afterCredit - $pendingWithholdingForCxc), 2);
                    $cashApplied = $isGroupedCreditPlan && $installments !== []
                        ? round((float) ($cashAppliedByCxc[(int) $cxc->idcuentasPorCobrar] ?? 0), 2)
                        : ($allocatePartialCashProportionally
                            ? round((float) ($cashAppliedByCxc[(int) $cxc->idcuentasPorCobrar] ?? 0), 2)
                            : round(min($cashLimit, $cashAppliedRemaining), 2));
                    $cashAppliedRemaining = round($cashAppliedRemaining - $cashApplied, 2);
                    $excess = $index === $cxcs->count() - 1 ? $newCreditRemaining : 0.0;
                    $isRenewalCxc = (int) $cxc->idcuentasPorCobrar === (int) ($pagoData['renewal_cxc_id'] ?? (count($ids) === 1 ? $ids[0] : 0));
                    $renewsServices = isset($renewalCxcIds[(int) $cxc->idcuentasPorCobrar]);
                    $advanceForCxc = $isRenewalCxc ? $advanceCashApplied : 0.0;
                    $cashHeldForWithholdingCxc = $isRenewalCxc ? $cashHeldForWithholding : 0.0;
                    $isZeroValueCxc = $this->isZeroValueCxcReceivable($cxc);
                    if (
                        $deduction + $credit + $cashApplied + $excess + $advanceForCxc + $cashHeldForWithholdingCxc <= 0
                        && !$isZeroValueCxc
                    ) {
                        continue;
                    }

                    $noteApplications = [];
                    $noteRemainingForCxc = $noteCredit;
                    foreach ($noteBalancesById as $noteId => $noteBalance) {
                        if ($noteRemainingForCxc <= 0) {
                            break;
                        }
                        $noteAmount = round(min($noteBalance, $noteRemainingForCxc), 2);
                        if ($noteAmount <= 0) {
                            continue;
                        }
                        $noteApplications[] = [
                            'nota_credito_idnotacredito' => (int) $noteId,
                            'monto' => $noteAmount,
                        ];
                        $noteBalancesById[$noteId] = round($noteBalance - $noteAmount, 2);
                        $noteRemainingForCxc = round($noteRemainingForCxc - $noteAmount, 2);
                    }

                    $cashConverted = round(
                        $cashApplied
                            + $advanceForCxc
                            + $cashHeldForWithholdingCxc
                            + ($quotationOperation ? $excess : 0),
                        2
                    );
                    $cashReceivedInPaymentCurrency = $currencyMode === 'other' && $cashConverted > 0
                        ? self::convertPaymentAmountToDebtCurrency(
                                $cashConverted,
                                $rate,
                                $paymentCurrencyId,
                                $currencyId
                        )
                        : $cashConverted;
                    if ($currencyMode === 'other' && !$quotationOperation) {
                        $cashRequiredInPaymentCurrency = round(
                            (float) ($pagoData['monto_cancelado'] ?? $breakdown['cash_received']),
                            2
                        );
                        if ($index === $cxcs->count() - 1) {
                            $cashReceivedInPaymentCurrency = round(max(
                                0,
                                $cashRequiredInPaymentCurrency - $cashReceivedInPaymentCurrencyAllocated
                            ), 2);
                        }
                        $cashReceivedInPaymentCurrencyAllocated = round(
                            $cashReceivedInPaymentCurrencyAllocated + $cashReceivedInPaymentCurrency,
                            2
                        );
                    }
                    $excessInPaymentCurrency = $excess;
                    if (
                        $excess > 0
                        && $currencyMode === 'other'
                    ) {
                        $cashRequiredInPaymentCurrency = self::convertPaymentAmountToDebtCurrency(
                            max(0, $breakdown['cash_received'] - $breakdown['new_credit']),
                            $rate,
                            $paymentCurrencyId,
                            $currencyId
                        );
                        $excessInPaymentCurrency = round(max(
                            0,
                            (float) ($pagoData['monto_cancelado'] ?? 0) - $cashRequiredInPaymentCurrency
                        ), 2);
                    }
                    $itemData = array_merge($pagoData, [
                        'payment_currency_mode' => $currencyMode,
                        'tipo_cambio' => $rate,
                        'moneda_idmoneda' => $currencyId,
                        'monto_recibido' => $cashReceivedInPaymentCurrency,
                        'monto_banco' => $quotationOperation && isset($pagoData['monto_banco'])
                            ? $pagoData['monto_banco']
                            : $cashReceivedInPaymentCurrency,
                        'monto_convertido' => $cashConverted,
                        'monto_aplicado' => $cashApplied,
                        'monto_deduccion' => $deduction,
                        'monto_saldo_favor_aplicado' => $bankCredit,
                        'monto_nota_credito_aplicado' => $noteCredit,
                        'nota_credito_aplicaciones' => $noteApplications,
                        'monto_excedente' => $excessInPaymentCurrency,
                        'monto_adelantado' => $advanceForCxc,
                        'monto_deduccion_pendiente' => $pendingWithholdingForCxc,
                        'registrar_cxc_sin_monto' => $isZeroValueCxc,
                        'withholding_proof_path' => $withholdingProofPath,
                        'withholding_bank_id' => $groupWithholdingBankId,
                        'adelanto_hasta' => $renewsServices ? $advanceUntil : null,
                        'adelanto_desde' => $renewsServices ? $advanceFrom : null,
                        'fechaFin' => $renewsServices ? ($pagoData['fechaFin'] ?? null) : null,
                        'montoPago' => $cashApplied,
                        'modo_pago' => $mode,
                        'cuotas' => $installments,
                        'servicio_ids' => $serviceIdsByCxc[(int) $cxc->idcuentasPorCobrar] ?? [],
                        'renewal_service_ids' => $renewsServices
                            ? ($serviceIdsByCxc[(int) $cxc->idcuentasPorCobrar] ?? [])
                            : [],
                        'renewal_cxc_ids' => array_keys($renewalCxcIds),
                    ]);
                    $paymentItems[] = [
                        'id' => (int) $cxc->idcuentasPorCobrar,
                        'balance' => $debt,
                        'data' => $itemData,
                    ];
                }

                if ($isGroupedCreditPlan && $installments !== []) {
                    $paymentItems = $this->distributeCreditInstallmentsAcrossReceivables(
                        $installments,
                        $paymentItems
                    );
                }
                $paymentItemsByMovement = $paymentItems;
                usort($paymentItemsByMovement, static function (array $left, array $right): int {
                    return (int) ((float) ($right['data']['monto_convertido'] ?? 0) > 0)
                        <=> (int) ((float) ($left['data']['monto_convertido'] ?? 0) > 0);
                });
                $resultsByCxcId = [];
                $sharedPaymentBankMovementId = null;
                foreach ($paymentItemsByMovement as $paymentItem) {
                    $itemData = $paymentItem['data'];
                    if ($sharedPaymentBankMovementId !== null) {
                        $itemData['group_payment_bank_movement_id'] = $sharedPaymentBankMovementId;
                    }
                    $itemResult = $this->procesarPagoCancelacion(
                        $paymentItem['id'],
                        $itemData,
                        $storedPath
                    );
                    $resultsByCxcId[$paymentItem['id']] = $itemResult;
                    $sharedPaymentBankMovementId ??= $itemResult['paymentBankMovementId'] ?? null;
                }
                foreach ($paymentItems as $paymentItem) {
                    $results[] = $resultsByCxcId[$paymentItem['id']];
                }

                $breakdown['retencion'] = $isRetention;
                $breakdown['cash_held_for_withholding'] = $cashHeldForWithholding;
                $breakdown['withholding_pending'] = $withholdingPending;
                $breakdown['currency_symbol'] = (string) (DB::table('moneda')->where('idmoneda', $currencyId)->value('simbolo') ?: 'S/');
                $breakdown['payment_currency_mode'] = $currencyMode;
                if ($currencyMode === 'other') {
                    $breakdown['payment_currency_symbol'] = (string) (
                        DB::table('moneda')->where('idmoneda', $paymentCurrencyId)->value('simbolo') ?: '$'
                    );
                    $breakdown['cash_applied_payment_currency'] = self::convertPaymentAmountToDebtCurrency(
                        (float) $breakdown['cash_applied'],
                        $rate,
                        $paymentCurrencyId,
                        $currencyId
                    );
                }
                $breakdown['monto_nota_credito_aplicado'] = $appliedNoteCredit;
                $breakdown['monto_saldo_favor_aplicado'] = $appliedBankCredit;
                $breakdown['results'] = $results;
                return $breakdown;
            });
        } catch (\Throwable $exception) {
            if ($storedByService && $storedPath && Storage::disk('public')->exists($storedPath)) {
                Storage::disk('public')->delete($storedPath);
            }
            if ($storedWithholdingProof && $withholdingProofPath && Storage::disk('public')->exists($withholdingProofPath)) {
                Storage::disk('public')->delete($withholdingProofPath);
            }
            throw $exception;
        }
    }

    private function buildPaymentInstallments(array $pagoData, float $total): array
    {
        $count = (int) ($pagoData['canCuotas'] ?? 0);
        $formaPagoId = (int) ($pagoData['formaPago_idformaPago'] ?? 0);
        if ($count <= 0 || $formaPagoId <= 0 || $total <= 0) {
            return [];
        }

        $payment = DB::table('formapago')->where('idformaPago', $formaPagoId)->first(['detalle', 'tiempo']);
        $paymentName = Str::ascii(mb_strtolower((string) ($payment->detalle ?? ''), 'UTF-8'));
        if (!$payment || !str_contains($paymentName, 'credito')) {
            return [];
        }

        $count = max(1, min($count, 60));
        $defaultAmount = round($total / $count, 2);
        $creditDays = max(0, (int) ($payment->tiempo ?? 0));
        $baseDate = Carbon::parse($pagoData['fechaPago'] ?? now()->format('Y-m-d'));
        $amounts = (array) ($pagoData['cuotas_montos'] ?? []);
        $dates = (array) ($pagoData['cuotas_fechas'] ?? []);
        $installments = [];
        $remaining = round($total, 2);

        for ($index = 0; $index < $count; $index++) {
            $amount = isset($amounts[$index]) && (float) $amounts[$index] > 0
                ? round((float) $amounts[$index], 2)
                : ($index === $count - 1 ? $remaining : $defaultAmount);
            $amount = $index === $count - 1 ? $remaining : min($amount, $remaining);
            $dueDate = !empty($dates[$index])
                ? Carbon::parse($dates[$index])
                : $baseDate->copy()->addDays($creditDays * $index);
            $installments[] = ['numero' => $index + 1, 'monto' => $amount, 'fecha' => $dueDate->format('Y-m-d')];
            $remaining = round($remaining - $amount, 2);
        }

        if ($remaining !== 0.0 && $installments !== []) {
            $last = array_key_last($installments);
            $installments[$last]['monto'] = round($installments[$last]['monto'] + $remaining, 2);
        }

        return $installments;
    }

    private function allocateCreditPlanCashAcrossReceivables(
        Collection $cxcs,
        float $cashApplied,
        float $deduction,
        float $creditApplied,
        array $pendingWithholdingByCxc
    ): array {
        $deductionRemaining = round($deduction, 2);
        $creditRemaining = round($creditApplied, 2);
        $capacities = [];

        foreach ($cxcs as $cxc) {
            $id = (int) $cxc->idcuentasPorCobrar;
            $debt = round((float) $cxc->montoActual, 2);
            $deductionForCxc = round(min($debt, $deductionRemaining), 2);
            $deductionRemaining = round($deductionRemaining - $deductionForCxc, 2);
            $afterDeduction = round(max(0, $debt - $deductionForCxc), 2);
            $withholdingPending = round((float) ($pendingWithholdingByCxc[$id] ?? 0), 2);
            $creditForCxc = round(min(
                max(0, $afterDeduction - $withholdingPending),
                $creditRemaining
            ), 2);
            $creditRemaining = round($creditRemaining - $creditForCxc, 2);
            $capacities[$id] = max(0, $this->amountToCents(
                $afterDeduction - $withholdingPending - $creditForCxc
            ));
        }

        $target = $this->amountToCents($cashApplied);
        $totalCapacity = array_sum($capacities);
        if ($target > $totalCapacity) {
            throw new \RuntimeException('La primera cuota supera el saldo que puede aplicarse a las cuentas seleccionadas.');
        }
        $activeIds = array_keys(array_filter($capacities, fn (int $capacity): bool => $capacity > 0));
        if ($target < count($activeIds)) {
            throw new \RuntimeException('La primera cuota debe cubrir al menos 0.01 de cada cuenta que mantendrá cuotas pendientes.');
        }

        $allocations = array_fill_keys(array_keys($capacities), 0);
        foreach ($activeIds as $id) {
            $allocations[$id] = 1;
        }

        $remaining = $target - count($activeIds);
        $weights = [];
        foreach ($activeIds as $id) {
            $weights[$id] = $capacities[$id] - 1;
        }
        $totalWeight = array_sum($weights);
        $remainders = [];
        if ($remaining > 0 && $totalWeight > 0) {
            foreach ($activeIds as $id) {
                $weightedShare = $remaining * $weights[$id];
                $share = intdiv($weightedShare, $totalWeight);
                $share = min($share, $weights[$id]);
                $allocations[$id] += $share;
                $remainders[$id] = $weightedShare % $totalWeight;
            }
        }

        $unallocated = $target - array_sum($allocations);
        arsort($remainders);
        foreach (array_keys($remainders) as $id) {
            if ($unallocated <= 0) {
                break;
            }
            $additional = min($unallocated, $capacities[$id] - $allocations[$id]);
            $allocations[$id] += $additional;
            $unallocated -= $additional;
        }
        if ($unallocated > 0) {
            throw new \RuntimeException('No se pudo distribuir por completo el monto de la primera cuota.');
        }

        return array_map(fn (int $amount): float => (float) ($amount / 100), $allocations);
    }

    private function allocateAmountProportionally(array $capacities, float $amount): array
    {
        $capacityCents = array_map(
            fn ($capacity): int => max(0, $this->amountToCents((float) $capacity)),
            $capacities
        );
        $totalCapacity = array_sum($capacityCents);
        $target = $this->amountToCents(max(0, $amount));
        if ($target > $totalCapacity) {
            throw new \RuntimeException('El pago parcial supera el saldo distribuible entre las cuentas.');
        }
        $allocations = array_fill_keys(array_keys($capacityCents), 0);

        if ($target === 0 || $totalCapacity === 0) {
            return array_map(fn (int $cents): float => $cents / 100, $allocations);
        }

        $remainders = [];
        foreach ($capacityCents as $id => $capacity) {
            if ($capacity === 0) {
                continue;
            }
            $weightedShare = $target * $capacity;
            $allocations[$id] = min($capacity, intdiv($weightedShare, $totalCapacity));
            $remainders[$id] = $weightedShare % $totalCapacity;
        }

        $unallocated = $target - array_sum($allocations);
        arsort($remainders);
        foreach (array_keys($remainders) as $id) {
            if ($unallocated <= 0) {
                break;
            }
            $additional = min(1, $unallocated, $capacityCents[$id] - $allocations[$id]);
            $allocations[$id] += $additional;
            $unallocated -= $additional;
        }
        if ($unallocated > 0) {
            throw new \RuntimeException('No se pudo distribuir por completo el pago parcial entre las cuentas.');
        }

        return array_map(fn (int $cents): float => $cents / 100, $allocations);
    }

    private function distributeCreditInstallmentsAcrossReceivables(array $installments, array $paymentItems): array
    {
        if (count($installments) < 2) {
            return $paymentItems;
        }

        $firstInstallment = $this->amountToCents((float) $installments[0]['monto']);
        $cashApplied = array_sum(array_map(
            fn (array $item): int => $this->amountToCents((float) ($item['data']['monto_aplicado'] ?? 0)),
            $paymentItems
        ));
        if (abs($firstInstallment - $cashApplied) > 1) {
            throw new \RuntimeException('El monto de la primera cuota debe coincidir con el efectivo aplicado.');
        }

        $remainingByCxc = [];
        $installmentsByCxc = [];
        foreach ($paymentItems as $item) {
            $id = (int) $item['id'];
            $data = $item['data'];
            foreach (['monto_deduccion_pendiente', 'monto_adelantado', 'monto_excedente'] as $unsupportedAmount) {
                if ((float) ($data[$unsupportedAmount] ?? 0) > 0.01) {
                    throw new \RuntimeException('El plan de crédito agrupado no admite detracciones pendientes, adelantos ni saldos a favor nuevos.');
                }
            }

            $remainingBalance = $this->amountToCents(
                (float) $item['balance']
                - (float) ($data['monto_deduccion'] ?? 0)
                - (float) ($data['monto_saldo_favor_aplicado'] ?? 0)
                - (float) ($data['monto_nota_credito_aplicado'] ?? 0)
                - (float) ($data['monto_aplicado'] ?? 0)
            );
            if ($remainingBalance < 0) {
                throw new \RuntimeException('El reparto del plan de crédito produce un saldo negativo en una cuenta.');
            }

            $remainingByCxc[$id] = $remainingBalance;
            $firstForCxc = $installments[0];
            $firstForCxc['monto'] = (float) ($this->amountToCents((float) ($data['monto_aplicado'] ?? 0)) / 100);
            $installmentsByCxc[$id] = [$firstForCxc];
        }

        $futureTotal = array_sum(array_map(
            fn (array $item): int => $this->amountToCents((float) $item['monto']),
            array_slice($installments, 1)
        ));
        if (abs($futureTotal - array_sum($remainingByCxc)) > 1) {
            throw new \RuntimeException('Las cuotas futuras no coinciden con el saldo pendiente de las cuentas seleccionadas.');
        }

        foreach (array_slice($installments, 1) as $installment) {
            $quotaRemaining = $this->amountToCents((float) $installment['monto']);
            foreach ($paymentItems as $item) {
                if ($quotaRemaining <= 0) {
                    break;
                }

                $id = (int) $item['id'];
                $amount = min($quotaRemaining, $remainingByCxc[$id]);
                $quotaForCxc = $installment;
                $quotaForCxc['monto'] = (float) ($amount / 100);
                $installmentsByCxc[$id][] = $quotaForCxc;
                $remainingByCxc[$id] -= $amount;
                $quotaRemaining -= $amount;
            }
            if ($quotaRemaining > 0) {
                throw new \RuntimeException('No se pudo asignar una cuota futura a las cuentas por cobrar.');
            }
        }

        foreach ($paymentItems as &$item) {
            $id = (int) $item['id'];
            if ($remainingByCxc[$id] > 0) {
                throw new \RuntimeException('El saldo de una cuenta no quedó cubierto por las cuotas futuras.');
            }
            $item['data']['cuotas'] = $installmentsByCxc[$id];
        }
        unset($item);

        return $paymentItems;
    }

    private function amountToCents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function createServiceCreditInstallmentReceivables(object $parentCxc, array $installments, array $paymentData): void
    {
        $parentId = (int) $parentCxc->idcuentasPorCobrar;
        $serviceIds = $this->serviceIdsForCreditPlan($parentCxc);
        $pendingInstallments = array_slice($installments, 1);
        $pendingTotal = round((float) collect($pendingInstallments)->sum('monto'), 2);
        $remainingBalance = (float) DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $parentId)
            ->value('montoActual');
        if (abs($pendingTotal - $remainingBalance) > 0.01) {
            throw new \RuntimeException('Las cuotas futuras deben coincidir con el saldo pendiente después del pago de la primera cuota.');
        }
        if (DB::table('cuentasporcobrar')->where('descripcion', 'like', 'CCXC:' . $parentId . ':%')->exists()) {
            throw new \RuntimeException('Esta cuenta ya tiene cuotas de crédito registradas.');
        }

        foreach ($pendingInstallments as $installment) {
            if ((float) $installment['monto'] <= 0.005) {
                continue;
            }
            $serviceMarker = $serviceIds !== [] ? ' SC-' . $serviceIds[0] : '';
            $description = mb_substr(
                'CCXC:' . $parentId . ':' . (int) $installment['numero'] . $serviceMarker,
                0,
                50
            );
            $installmentCxcId = DB::table('cuentasporcobrar')->insertGetId([
                'cliente_idcliente' => $parentCxc->cliente_idcliente,
                'tipoCobro_idtipoCobros' => $parentCxc->tipoCobro_idtipoCobros,
                'moneda_idmoneda' => $parentCxc->moneda_idmoneda,
                'docReferencia' => $parentCxc->docReferencia,
                'descripcion' => $description,
                'montoOriginal' => round((float) $installment['monto'], 2),
                'montoActual' => round((float) $installment['monto'], 2),
                'canCuotas' => null,
                'fechaRegistro' => $this->paymentDateTime((string) ($paymentData['fechaPago'] ?? now()->format('Y-m-d'))),
                'fechaCancelacion' => $installment['fecha'],
                'estado' => 'Pendiente cuota crédito',
            ]);

            if ($serviceIds !== [] && Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                $serviceAmounts = DB::table('serviciocliente')
                    ->whereIn('idservicioCliente', $serviceIds)
                    ->pluck('monto', 'idservicioCliente');
                $linkRows = [];
                foreach ($serviceIds as $serviceId) {
                    $linkRows[] = [
                        'cuentasPorCobrar_idcuentasPorCobrar' => $installmentCxcId,
                        'servicioCliente_idservicioCliente' => $serviceId,
                        'montoServicio' => $serviceAmounts[$serviceId] ?? null,
                    ];
                }
                DB::table(self::CXC_SERVICE_LINK_TABLE)->insertOrIgnore($linkRows);
            }
        }
    }

    private function creditInstallmentParentId(string $description): ?int
    {
        return preg_match('/^CCXC:(\d+):(\d+)(?:\s|$)/', $description, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    private function creditInstallmentNumber(string $description): ?int
    {
        return preg_match('/^CCXC:\d+:(\d+)(?:\s|$)/', $description, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    private function serviceIdsForCreditPlan(object $parentCxc): array
    {
        $serviceIds = [];
        $parentDescription = (string) ($parentCxc->descripcion ?? '');
        if (preg_match('/SC-([0-9,]+)/', $parentDescription, $matches) === 1) {
            $serviceIds = array_values(array_filter(array_map('intval', explode(',', $matches[1]))));
        }
        if (
            Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            && DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $parentCxc->idcuentasPorCobrar)
                ->exists()
        ) {
            $serviceIds = array_merge($serviceIds, DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $parentCxc->idcuentasPorCobrar)
                ->pluck('servicioCliente_idservicioCliente')
                ->map(fn ($id): int => (int) $id)
                ->all());
        }

        return array_values(array_unique(array_filter($serviceIds)));
    }

    private function syncServiceCreditPlanParent(
        int $parentId,
        int $paidInstallmentCxcId,
        string $paymentDate,
        ?int $bankMovementId
    ): void {
        $parent = DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $parentId)
            ->lockForUpdate()
            ->first();
        $paidInstallment = DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $paidInstallmentCxcId)
            ->first(['descripcion', 'montoActual']);
        if (!$parent || !$paidInstallment) {
            throw new \RuntimeException('No se encontró la cuenta principal del plan de crédito.');
        }

        $installmentNumber = $this->creditInstallmentNumber((string) $paidInstallment->descripcion);
        if ($installmentNumber !== null && (float) $paidInstallment->montoActual <= 0.01) {
            DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $parentId)
                ->where('nCuota', $installmentNumber)
                ->where('estado', '0')
                ->update([
                    'fechaPago' => $paymentDate,
                    'bancos_idbancos' => $bankMovementId,
                    'estado' => '1',
                ]);
        }

        $children = DB::table('cuentasporcobrar')
            ->where('descripcion', 'like', 'CCXC:' . $parentId . ':%')
            ->get(['descripcion', 'montoActual']);
        $remainingBalance = round((float) $children->sum('montoActual'), 2);
        $newState = $remainingBalance <= 0.01 ? 'CANCELADO' : 'Pendiente a credito';

        DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $parentId)
            ->update([
                'montoActual' => $remainingBalance,
                'estado' => $newState,
            ]);

        if ($remainingBalance > 0.01 || !self::shouldRenewAfterFullPayment(
            $parent->fechaCancelacion ? Carbon::parse($parent->fechaCancelacion)->toDateString() : null
        )) {
            return;
        }

        $serviceIds = $this->serviceIdsForCreditPlan($parent);
        if ($serviceIds === []) {
            return;
        }
        $nextCxcId = $this->renovarServicioVinculado(
            $parent,
            0,
            Carbon::now(),
            $serviceIds,
            (int) ($parent->tipoCobro_idtipoCobros ?? 0),
            null,
            false,
            null,
            $paymentDate
        );
        if ($nextCxcId) {
            $this->registrarFechaPagoSiguienteCxc((int) $nextCxcId, $paymentDate);
        }
    }

    private function serviceIdsForCxc(
        object $cxc,
        array $selectedServiceIds,
        array $serviceAmountsById,
        array $assignedServiceIds,
        bool $singleCxc
    ): array {
        $selectedServiceIds = array_values(array_unique(array_map('intval', $selectedServiceIds)));
        if ($selectedServiceIds === []) {
            return [];
        }

        if ($singleCxc) {
            return $selectedServiceIds;
        }

        if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            $linkedIds = DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                ->pluck('servicioCliente_idservicioCliente')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $selectedLinkedIds = array_values(array_intersect($selectedServiceIds, $linkedIds));
            if ($selectedLinkedIds !== []) {
                return $selectedLinkedIds;
            }
        }

        if (preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? ''), $match) === 1) {
            $linkedIds = array_values(array_filter(array_map('intval', explode(',', $match[1]))));
            return array_values(array_intersect($selectedServiceIds, $linkedIds));
        }

        $unassignedIds = array_diff($selectedServiceIds, $assignedServiceIds);
        $matchingIds = array_values(array_filter($unassignedIds, fn (int $serviceId): bool =>
            isset($serviceAmountsById[$serviceId])
            && abs((float) $serviceAmountsById[$serviceId] - (float) ($cxc->montoOriginal ?? 0)) < 0.005
        ));

        return count($matchingIds) === 1 ? $matchingIds : [];
    }

    private function isZeroValueServiceReceivable(object $cxc): bool
    {
        if (
            abs((float) ($cxc->montoOriginal ?? 0)) > 0.005
            || abs((float) ($cxc->montoActual ?? 0)) > 0.005
            || !in_array(
                mb_strtoupper(trim((string) ($cxc->estado ?? '')), 'UTF-8'),
                ['1', '2', '4', 'PENDIENTE', 'FACTURADO', 'VENCIDO', 'NUEVO'],
                true
            )
        ) {
            return false;
        }

        $hasServiceMarker = preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? '')) === 1;
        $hasLinkedServices = Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            && DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                ->exists();
        if (!$hasServiceMarker && !$hasLinkedServices) {
            return false;
        }

        return !Schema::hasTable('detallecxc')
            || !DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                ->where('estado', '1')
                ->exists();
    }

    private function isZeroValueCxcReceivable(object $cxc): bool
    {
        return $this->isZeroValueServiceReceivable($cxc)
            || $this->isZeroValueQuotationReceivable($cxc);
    }

    private function isZeroValueQuotationReceivable(object $cxc): bool
    {
        $state = mb_strtoupper(trim((string) ($cxc->estado ?? '')), 'UTF-8');
        $description = trim((string) ($cxc->descripcion ?? ''));
        if (
            abs((float) ($cxc->montoOriginal ?? 0)) > 0.005
            || abs((float) ($cxc->montoActual ?? 0)) > 0.005
            || !in_array($state, ['1', '2', '4', 'PENDIENTE', 'FACTURADO', 'VENCIDO', 'NUEVO'], true)
            || !str_starts_with($description, 'COTIZACION:')
            || !Schema::hasTable('cotizacion')
            || !Schema::hasColumn('cotizacion', 'total')
        ) {
            return false;
        }

        $quoteId = trim(substr($description, strlen('COTIZACION:')));
        $quoteTotal = $quoteId !== ''
            ? DB::table('cotizacion')->where('nroCotizacion', $quoteId)->value('total')
            : null;
        if ($quoteTotal === null || abs((float) $quoteTotal) > 0.005) {
            return false;
        }

        return !Schema::hasTable('detallecxc')
            || !DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                ->where('estado', '1')
                ->exists();
    }

    public function isMonthlyProrationCharge(
        object $cxc,
        array $serviceIds,
        array $serviceAmountsById
    ): bool {
        if (trim((string) ($cxc->mod_monto ?? '')) === self::MONTHLY_PRORATION_PRICE_MARKER) {
            return true;
        }

        $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
        if ($serviceIds === [] || count($serviceIds) !== count($serviceAmountsById)) {
            return false;
        }
        if (
            !Schema::hasTable('almacen')
            || !Schema::hasColumn('serviciocliente', 'almacen_idalmacen')
        ) {
            return false;
        }

        $periodsByServiceId = DB::table('serviciocliente as sc')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
            ->whereIn('sc.idservicioCliente', $serviceIds)
            ->pluck('a.periodo', 'sc.idservicioCliente')
            ->all();
        if (
            count($periodsByServiceId) !== count($serviceIds)
            || collect($periodsByServiceId)->contains(
                fn($period): bool => ServicePeriod::months($period) !== 1
            )
        ) {
            return false;
        }

        if (preg_match(
            '/^REN-CXC-(\d+)\s+P\s+(\d{2}\/\d{2}\/\d{4})\s+a\s+(\d{2}\/\d{2}\/\d{4})\b/',
            (string) ($cxc->descripcion ?? ''),
            $matches
        ) !== 1) {
            return false;
        }

        $parentCxcId = (int) $matches[1];
        $periodStart = Carbon::createFromFormat('d/m/Y', $matches[2]);
        $periodEnd = Carbon::createFromFormat('d/m/Y', $matches[3]);
        $parentPeriodEnd = DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $parentCxcId)
            ->value('fechaCancelacion');

        return $parentCxcId > 0
            && $parentPeriodEnd !== null
            && Carbon::parse($parentPeriodEnd)->toDateString() === $periodStart->toDateString()
            && !$periodStart->isLastOfMonth()
            && $periodEnd->isLastOfMonth()
            && abs(round(array_sum($serviceAmountsById), 2) - round((float) $cxc->montoOriginal, 2)) >= 0.005;
    }

    public function linkServicesToReceivables(array $cxcIds, array $selectedServiceIds, int $renewalCxcId = 0): void
    {
        $cxcIds = array_values(array_unique(array_filter(array_map('intval', $cxcIds))));
        $selectedServiceIds = array_values(array_unique(array_filter(array_map('intval', $selectedServiceIds))));
        if ($cxcIds === [] || $selectedServiceIds === [] || !Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            return;
        }

        $cxcs = DB::table('cuentasporcobrar')
            ->whereIn('idcuentasPorCobrar', $cxcIds)
            ->orderBy('idcuentasPorCobrar')
            ->get(['idcuentasPorCobrar', 'cliente_idcliente', 'descripcion', 'montoOriginal']);
        if ($cxcs->count() !== count($cxcIds)) {
            throw new \RuntimeException('Una de las cuentas por cobrar seleccionadas ya no existe.');
        }

        $clientIds = $cxcs->pluck('cliente_idcliente')->map(fn ($id): string => (string) $id)->unique();
        $serviceRows = DB::table('serviciocliente')
            ->whereIn('idservicioCliente', $selectedServiceIds)
            ->get(['idservicioCliente', 'cliente_idcliente', 'monto']);
        if (
            $clientIds->count() !== 1
            || $serviceRows->count() !== count($selectedServiceIds)
            || $serviceRows->contains(fn ($service): bool =>
                (string) $service->cliente_idcliente !== (string) $clientIds->first()
            )
        ) {
            throw new \RuntimeException('Los servicios seleccionados no pertenecen al cliente de las cuentas por cobrar.');
        }

        $serviceAmountsById = $serviceRows
            ->mapWithKeys(fn ($service): array => [(int) $service->idservicioCliente => (float) $service->monto])
            ->all();
        $serviceIdsByCxc = [];
        $assignedServiceIds = [];
        foreach ($cxcs as $cxc) {
            $cxcId = (int) $cxc->idcuentasPorCobrar;
            $serviceIdsByCxc[$cxcId] = $this->serviceIdsForCxc(
                $cxc,
                $selectedServiceIds,
                $serviceAmountsById,
                $assignedServiceIds,
                $cxcs->count() === 1
            );
            $assignedServiceIds = array_values(array_unique(array_merge(
                $assignedServiceIds,
                $serviceIdsByCxc[$cxcId]
            )));
        }

        $renewalCxcId = $renewalCxcId > 0 ? $renewalCxcId : (int) $cxcs->first()->idcuentasPorCobrar;
        if (isset($serviceIdsByCxc[$renewalCxcId])) {
            $serviceIdsByCxc[$renewalCxcId] = array_values(array_unique(array_merge(
                $serviceIdsByCxc[$renewalCxcId],
                array_diff($selectedServiceIds, $assignedServiceIds)
            )));
        }
        $this->persistCxcServiceLinks($serviceIdsByCxc, $serviceAmountsById);
    }

    public function isolateSelectedServiceReceivables(array $cxcIds, array $selectedServiceIds): array
    {
        $cxcIds = array_values(array_unique(array_filter(array_map('intval', $cxcIds))));
        $selectedServiceIds = array_values(array_unique(array_filter(array_map('intval', $selectedServiceIds))));
        if ($selectedServiceIds === [] || $cxcIds === []) {
            return [
                'cxc_ids' => $cxcIds,
                'renewal_cxc_id' => $cxcIds[0] ?? 0,
                'renewal_cxc_ids' => $cxcIds,
            ];
        }

        $selectedServiceLookup = array_fill_keys($selectedServiceIds, true);
        $selectedCxcIds = [];
        $matchedServiceIds = [];
        foreach ($cxcIds as $cxcId) {
            $cxc = DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $cxcId)
                ->lockForUpdate()
                ->first();
            if (!$cxc) {
                throw new \RuntimeException('Una de las cuentas por cobrar seleccionadas ya no existe.');
            }

            $linkedServiceAmounts = [];
            if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                $linkedServiceAmounts = DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                    ->pluck('montoServicio', 'servicioCliente_idservicioCliente')
                    ->map(fn ($amount): ?float => $amount === null ? null : (float) $amount)
                    ->all();
            }

            $descriptionServiceIds = [];
            if (preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? ''), $matches) === 1) {
                $descriptionServiceIds = array_values(array_filter(array_map('intval', explode(',', $matches[1]))));
            }

            $memberServiceIds = $linkedServiceAmounts !== []
                ? array_map('intval', array_keys($linkedServiceAmounts))
                : $descriptionServiceIds;
            if ($memberServiceIds === [] && !empty($cxc->fechaCancelacion)) {
                $legacyServices = DB::table('serviciocliente')
                    ->where('cliente_idcliente', $cxc->cliente_idcliente)
                    ->whereDate('fecheVencimiento', $cxc->fechaCancelacion)
                    ->get(['idservicioCliente', 'monto']);
                if (
                    $legacyServices->isNotEmpty()
                    && abs((float) $legacyServices->sum('monto') - (float) $cxc->montoOriginal) < 0.005
                ) {
                    $memberServiceIds = $legacyServices
                        ->pluck('idservicioCliente')
                        ->map(fn($serviceId): int => (int) $serviceId)
                        ->all();
                }
            }

            $cxcSelectedServiceIds = array_values(array_filter(
                $memberServiceIds,
                fn(int $serviceId): bool => isset($selectedServiceLookup[$serviceId])
            ));
            if ($cxcSelectedServiceIds === []) {
                continue;
            }

            $services = DB::table('serviciocliente')
                ->whereIn('idservicioCliente', $memberServiceIds)
                ->where('cliente_idcliente', $cxc->cliente_idcliente)
                ->get(['idservicioCliente', 'monto']);
            $currentServiceAmounts = $services->mapWithKeys(fn ($service): array => [
                (int) $service->idservicioCliente => round((float) $service->monto, 2),
            ])->all();

            $gross = round((float) $cxc->montoOriginal, 2);
            $balance = round((float) $cxc->montoActual, 2);
            if ($gross < 0 || count($currentServiceAmounts) !== count($memberServiceIds)) {
                throw new \RuntimeException('No se pudo determinar con seguridad el importe de cada vehículo seleccionado.');
            }

            $isMonthlyProration = $this->isMonthlyProrationCharge(
                $cxc,
                $memberServiceIds,
                $currentServiceAmounts
            );
            if ($isMonthlyProration) {
                $this->markMonthlyProrationCharge($cxcId);
            }
            $hasPeriodSpecificPrice = (
                Schema::hasColumn('cuentasporcobrar', 'mod_monto')
                && in_array(trim((string) ($cxc->mod_monto ?? '')), [
                    'Si mantener precio pasado',
                    self::MONTHLY_PRORATION_PRICE_MARKER,
                ], true)
            ) || $isMonthlyProration;
            $canRefreshUnpaidCharge = !$hasPeriodSpecificPrice
                && in_array((string) $cxc->estado, ['1', '4', 'NUEVO', 'PENDIENTE', 'VENCIDO'], true)
                && trim((string) ($cxc->docReferencia ?? '')) === ''
                && abs($balance - $gross) < 0.005
                && (
                    !Schema::hasTable('detallecxc')
                    || !DB::table('detallecxc')
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                        ->where('estado', '1')
                        ->exists()
                );
            $serviceAmounts = $canRefreshUnpaidCharge
                ? $currentServiceAmounts
                : array_map(
                    fn (int $serviceId): float => round(
                        (float) ($linkedServiceAmounts[$serviceId] ?? $currentServiceAmounts[$serviceId]),
                        2
                    ),
                    array_keys($currentServiceAmounts)
                );
            if ($canRefreshUnpaidCharge) {
                $totalCurrentAmount = round(array_sum($currentServiceAmounts), 2);
                if (abs($gross - $totalCurrentAmount) >= 0.005) {
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $cxcId)
                        ->update([
                            'montoOriginal' => $totalCurrentAmount,
                            'montoActual' => $totalCurrentAmount,
                        ]);
                    $gross = $totalCurrentAmount;
                    $balance = $totalCurrentAmount;
                }
                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    foreach ($currentServiceAmounts as $serviceId => $amount) {
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                            ->where('servicioCliente_idservicioCliente', $serviceId)
                            ->update(['montoServicio' => $amount]);
                    }
                }
            }

            $totalBasis = round(array_sum($serviceAmounts), 2);
            $allServiceAmountsAreZero = $serviceAmounts !== []
                && collect($serviceAmounts)->every(fn(float $amount): bool => abs($amount) < 0.005);
            $isZeroValueReceivable = abs($gross) < 0.005
                && abs($balance) < 0.005
                && $allServiceAmountsAreZero;
            if ($totalBasis < 0 || ($totalBasis === 0.0 && !$isZeroValueReceivable)) {
                throw new \RuntimeException('No se pudo determinar con seguridad el importe de cada vehículo seleccionado.');
            }

            $matchedServiceIds = array_merge($matchedServiceIds, $cxcSelectedServiceIds);
            if (count($cxcSelectedServiceIds) === count($memberServiceIds)) {
                $selectedCxcIds[] = $cxcId;
                continue;
            }

            $grossRemaining = $gross;
            $balanceRemaining = $balance;
            $grossByService = [];
            $balanceByService = [];
            foreach (array_keys($serviceAmounts) as $index => $serviceId) {
                $basis = $serviceAmounts[$serviceId];
                $isLast = $index === count($serviceAmounts) - 1;
                $serviceGross = $totalBasis === 0.0
                    ? 0.0
                    : ($isLast
                        ? $grossRemaining
                        : round($gross * (float) $basis / $totalBasis, 2));
                $serviceBalance = $totalBasis === 0.0
                    ? 0.0
                    : ($isLast
                        ? $balanceRemaining
                        : round($balance * (float) $basis / $totalBasis, 2));
                $grossByService[$serviceId] = $serviceGross;
                $balanceByService[$serviceId] = $serviceBalance;
                $grossRemaining = round($grossRemaining - $serviceGross, 2);
                $balanceRemaining = round($balanceRemaining - $serviceBalance, 2);
            }

            foreach ($cxcSelectedServiceIds as $serviceId) {
                $selectedRecord = get_object_vars($cxc);
                unset($selectedRecord['idcuentasPorCobrar']);
                $selectedRecord['descripcion'] = $this->descriptionWithServiceIds(
                    (string) ($cxc->descripcion ?? ''),
                    [$serviceId]
                );
                $selectedRecord['montoOriginal'] = $grossByService[$serviceId];
                $selectedRecord['montoActual'] = $balanceByService[$serviceId];
                foreach (array_keys($selectedRecord) as $column) {
                    if (strtolower((string) $column) === 'docfactura') {
                        $selectedRecord[$column] = null;
                    }
                }
                $isolatedCxcId = (int) DB::table('cuentasporcobrar')->insertGetId($selectedRecord);

                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                        ->where('servicioCliente_idservicioCliente', $serviceId)
                        ->delete();
                    DB::table(self::CXC_SERVICE_LINK_TABLE)->insertOrIgnore([
                        'cuentasPorCobrar_idcuentasPorCobrar' => $isolatedCxcId,
                        'servicioCliente_idservicioCliente' => $serviceId,
                        'montoServicio' => $serviceAmounts[$serviceId],
                    ]);
                }
                $selectedCxcIds[] = $isolatedCxcId;
            }

            $remainingServiceIds = array_values(array_diff($memberServiceIds, $cxcSelectedServiceIds));
            if ($remainingServiceIds !== []) {
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $cxcId)
                    ->update([
                        'descripcion' => $this->descriptionWithServiceIds(
                            (string) ($cxc->descripcion ?? ''),
                            $remainingServiceIds
                        ),
                        'montoOriginal' => round(array_sum(array_intersect_key($grossByService, array_flip($remainingServiceIds))), 2),
                        'montoActual' => round(array_sum(array_intersect_key($balanceByService, array_flip($remainingServiceIds))), 2),
                    ]);

                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                        ->whereIn('servicioCliente_idservicioCliente', $cxcSelectedServiceIds)
                        ->delete();
                }
            } else {
                $selectedCxcIds[] = $cxcId;
            }
        }

        $matchedServiceIds = array_values(array_unique($matchedServiceIds));
        $unmatchedSelectedServiceIds = array_values(array_diff($selectedServiceIds, $matchedServiceIds));
        if ($unmatchedSelectedServiceIds !== []) {
            throw new \RuntimeException('No se encontró una cuenta por cobrar pendiente para uno o más vehículos seleccionados.');
        }
        $selectedCxcIds = array_values(array_unique($selectedCxcIds));

        return [
            'cxc_ids' => $selectedCxcIds,
            'renewal_cxc_id' => $selectedCxcIds[0] ?? 0,
            'renewal_cxc_ids' => $selectedCxcIds,
        ];
    }

    private function descriptionWithServiceIds(string $description, array $serviceIds): string
    {
        $marker = $serviceIds === [] ? '' : 'SC-' . implode(',', $serviceIds);
        $description = preg_replace('/\s*SC-[0-9,]+/', '', $description, 1) ?? $description;
        $prefix = trim($description);
        $prefixLength = max(0, 255 - mb_strlen($marker, 'UTF-8') - ($marker === '' ? 0 : 1));
        $prefix = mb_substr($prefix, 0, $prefixLength, 'UTF-8');

        return trim($prefix . ($marker !== '' ? ' ' . $marker : ''));
    }

    private function persistCxcServiceLinks(array $serviceIdsByCxc, array $serviceAmountsById = []): void
    {
        if (!Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            return;
        }

        $serviceIds = array_values(array_unique(array_merge(...array_values($serviceIdsByCxc ?: [[]]))));
        $storedAmounts = $serviceIds === []
            ? []
            : DB::table('serviciocliente')
                ->whereIn('idservicioCliente', $serviceIds)
                ->pluck('monto', 'idservicioCliente')
                ->map(fn ($amount): float => (float) $amount)
                ->all();
        $serviceAmountsById = $serviceAmountsById + $storedAmounts;
        foreach ($serviceIdsByCxc as $cxcId => $serviceIds) {
            $rows = [];
            foreach (array_unique(array_map('intval', $serviceIds)) as $serviceId) {
                if ($serviceId <= 0) {
                    continue;
                }
                $rows[] = [
                    'cuentasPorCobrar_idcuentasPorCobrar' => (int) $cxcId,
                    'servicioCliente_idservicioCliente' => $serviceId,
                    'montoServicio' => $serviceAmountsById[$serviceId] ?? null,
                ];
            }
            if ($rows !== []) {
                DB::table(self::CXC_SERVICE_LINK_TABLE)->insertOrIgnore($rows);
            }
        }
    }

    public function procesarPagoCancelacion(int|string $idCxc, array $pagoData, UploadedFile|string|null $fileComprobante = null): array
    {
        return DB::transaction(function () use ($idCxc, $pagoData, $fileComprobante) {
            $cxc = DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $idCxc)
                ->lockForUpdate()
                ->first();

            if (!$cxc) {
                throw new \RuntimeException('Cuenta por cobrar no encontrada.');
            }

            $entidadBancariaId = (int) ($pagoData['entidadBancaria_identidadBancaria'] ?? 0);
            $formaPagoId = (int) ($pagoData['formaPago_idformaPago'] ?? 0);
            $montoPago = round((float) ($pagoData['montoPago'] ?? $cxc->montoActual), 2);
            $montoDeduccion = round(max(0, (float) ($pagoData['monto_deduccion'] ?? 0)), 2);
            $montoDeduccionPendiente = round(max(0, (float) ($pagoData['monto_deduccion_pendiente'] ?? 0)), 2);
            $montoFavorAplicado = round(max(0, (float) ($pagoData['monto_saldo_favor_aplicado'] ?? 0)), 2);
            $montoNotaCreditoAplicado = round(max(0, (float) ($pagoData['monto_nota_credito_aplicado'] ?? 0)), 2);
            $notaCreditoAplicaciones = array_values((array) ($pagoData['nota_credito_aplicaciones'] ?? []));
            $docRef = trim((string) (
                ($pagoData['docReferencia'] ?? '') !== ''
                    ? $pagoData['docReferencia']
                    : ($cxc->docReferencia ?? '')
            ));
            $descripcion = trim((string) ($pagoData['descripcion'] ?? 'Pago de CXC #' . $idCxc));
            $quotationNumber = preg_match('/^COTIZACION:(.+)$/u', trim((string) ($cxc->descripcion ?? '')), $quotationMatch) === 1
                ? trim($quotationMatch[1])
                : null;
            $bankPaymentInformation = $quotationNumber !== null && $quotationNumber !== ''
                ? 'Pago ' . $quotationNumber . ($descripcion !== '' ? ' (' . $descripcion . ')' : '')
                : $descripcion;
            $fechaPago = $this->paymentDateTime($pagoData['fechaPago'] ?? null);
            $cuotas = array_values($pagoData['cuotas'] ?? []);

            $deudaActual = round((float) $cxc->montoActual, 2);
            $montoNotasDetalle = round((float) collect($notaCreditoAplicaciones)->sum(
                fn (array $application): float => (float) ($application['monto'] ?? 0)
            ), 2);
            $registrarCxcSinMonto = filter_var(
                $pagoData['registrar_cxc_sin_monto'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            ) && $this->isZeroValueCxcReceivable($cxc);
            if ($montoPago < 0 || $montoPago > $deudaActual
                || abs($montoNotasDetalle - $montoNotaCreditoAplicado) > 0.01
                || (
                    $montoDeduccion + $montoFavorAplicado + $montoNotaCreditoAplicado + $montoPago <= 0
                    && !$registrarCxcSinMonto
                )
                || $montoDeduccion + $montoFavorAplicado + $montoNotaCreditoAplicado + $montoPago > $deudaActual) {
                throw new \RuntimeException('El monto aplicado a la CXC es inválido.');
            }
            foreach ($notaCreditoAplicaciones as $application) {
                if ((int) ($application['nota_credito_idnotacredito'] ?? 0) <= 0 || (float) ($application['monto'] ?? 0) <= 0) {
                    throw new \RuntimeException('El detalle de aplicación de la nota de crédito es inválido.');
                }
            }

            $entidadBancaria = DB::table('entidadbancaria')
                ->where('identidadBancaria', $entidadBancariaId)
                ->first();
            if (!$entidadBancaria) {
                throw new \RuntimeException('La entidad bancaria seleccionada no existe.');
            }

            $monedaBaseId = (int) ($cxc->moneda_idmoneda ?? 1);
            $paymentCurrencyMode = ($pagoData['payment_currency_mode'] ?? 'same') === 'other' ? 'other' : 'same';
            $monedaPagoId = $paymentCurrencyMode === 'other'
                ? (int) ($pagoData['currency_selector'] ?? $pagoData['moneda_idmoneda'] ?? 0)
                : $monedaBaseId;
            if (
                ($pagoData['origen_pago'] ?? '') === 'cotizacion'
                && $paymentCurrencyMode === 'other'
                && $monedaPagoId === $monedaBaseId
            ) {
                throw new \RuntimeException('La moneda de pago debe ser distinta a la moneda de la deuda.');
            }
            if ($monedaPagoId <= 0 && (float) ($pagoData['monto_convertido'] ?? 0) <= 0) {
                $monedaPagoId = $monedaBaseId;
            }
            if ($monedaPagoId <= 0) {
                throw new \RuntimeException('Debe seleccionar la moneda del pago.');
            }

            $montoRecibido = round((float) ($pagoData['monto_recibido'] ?? $pagoData['monto_cancelado'] ?? $montoPago), 2);
            $tipoCambio = $paymentCurrencyMode === 'other'
                ? round((float) ($pagoData['tipo_cambio'] ?? 0), 8)
                : 1.0;
            $montoBanco = round((float) ($pagoData['monto_banco'] ?? 0), 2);
            if ($montoRecibido < 0 || $tipoCambio <= 0) {
                throw new \RuntimeException('El monto recibido y el tipo de cambio deben ser mayores a cero.');
            }

            $montoConvertido = round((float) ($pagoData['monto_convertido'] ?? ($montoRecibido * $tipoCambio)), 2);
            if ($montoBanco <= 0) {
                $montoBanco = $montoConvertido;
            }
            $montoAplicado = round(min($deudaActual, (float) ($pagoData['monto_aplicado'] ?? $montoPago)), 2);
            $montoExcedente = round(max(0, (float) ($pagoData['monto_excedente'] ?? ($montoConvertido - $montoAplicado))), 2);
            $montoAdelantado = round(max(0, (float) ($pagoData['monto_adelantado'] ?? 0)), 2);
            if ($montoConvertido + 0.01 < $montoAplicado
                || $montoConvertido + 0.01 < $montoAplicado + $montoAdelantado
                || ($montoConvertido <= 0 && $montoRecibido > 0)) {
                throw new \RuntimeException('El monto recibido no coincide con el efectivo aplicado.');
            }
            $montoPago = $montoAplicado;
            $serviceIds = $pagoData['servicio_ids'] ?? null;
            $parsedServiceIds = !empty($serviceIds)
                ? array_values(array_filter(array_map('intval', (array) $serviceIds)))
                : [];

            $servicesList = collect();
            if (!empty($parsedServiceIds)) {
                $serviceQuery = DB::table('serviciocliente as sc')
                    ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
                    ->whereIn('sc.idservicioCliente', $parsedServiceIds);
                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    $serviceQuery->leftJoin(self::CXC_SERVICE_LINK_TABLE . ' as csc', function ($join) use ($idCxc): void {
                        $join->on('csc.servicioCliente_idservicioCliente', '=', 'sc.idservicioCliente')
                            ->where('csc.cuentasPorCobrar_idcuentasPorCobrar', '=', $idCxc);
                    });
                    $serviceQuery->addSelect(DB::raw('COALESCE(csc.montoServicio, sc.monto) as monto'));
                } else {
                    $serviceQuery->addSelect('sc.monto');
                }
                $servicesList = $serviceQuery
                    ->addSelect([
                        'sc.idservicioCliente',
                        'sc.vehiculo_placa',
                        DB::raw('COALESCE(a.detalle, "Servicio") as servicio_nombre'),
                    ])
                    ->get();
            }

            $storedPath = null;
            if ($fileComprobante instanceof UploadedFile) {
                $storedPath = $fileComprobante->store('comprobantes-pago/cxc', 'public');
            } elseif (is_string($fileComprobante)) {
                $storedPath = $fileComprobante;
            }

            $paymentBankMovementId = null;
            if ($montoConvertido > 0 && $servicesList->isNotEmpty()) {
                $totalServiciosMonto = round((float) $servicesList->sum('monto'), 2);
                $montoRestante = $montoBanco;
                $count = $servicesList->count();
                $idx = 0;

                foreach ($servicesList as $srv) {
                    $idx++;
                    if ($idx === $count) {
                        $montoSrv = $montoRestante;
                    } else {
                        $prop = $totalServiciosMonto > 0 ? ((float) $srv->monto / $totalServiciosMonto) : (1 / $count);
                        $montoSrv = round($montoBanco * $prop, 2);
                        $montoRestante = round($montoRestante - $montoSrv, 2);
                    }

                    $advanceLabel = $montoAdelantado > 0 ? 'Pago adelantado ' . (int) ($pagoData['adelanto_meses'] ?? 0) . ' periodos - ' : 'Pago ';
                    $infoMov = mb_substr(
                        $quotationNumber !== null && $quotationNumber !== ''
                            ? $bankPaymentInformation
                            : $advanceLabel . $srv->servicio_nombre . ($srv->vehiculo_placa ? ' - ' . $srv->vehiculo_placa : '') . ' (' . $descripcion . ')',
                        0,
                        self::BANK_INFORMATION_MAX_LENGTH,
                        'UTF-8'
                    );

                    $idBancoMov = DB::table('bancos')->insertGetId([
                        'entidadBancaria_identidadBancaria' => $entidadBancariaId,
                        'fechaRegistro' => $fechaPago,
                        'informacion' => $infoMov,
                        'monto' => round($montoSrv, 2),
                        'tipoMov' => 'I',
                    ]);
                    $paymentBankMovementId ??= $idBancoMov;

                    if ($storedPath) {
                        DB::table('evidenciapago')->insert([
                            'fechaCarga' => now()->format('Y-m-d H:i:s'),
                            'archivo' => $storedPath,
                            'bancos_idbancos' => $idBancoMov,
                        ]);
                    }

                    DB::table('detallecxc')->insertGetId([
                        'formaPago_idformaPago' => $formaPagoId,
                        'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                        'moneda_idmoneda' => $monedaPagoId,
                        'descripcion' => mb_substr('Obs: ' . $descripcion, 0, 80),
                        'fechaPagoProgramada' => $cuotas[0]['fecha'] ?? $fechaPago,
                        'fechaPago' => $fechaPago,
                        'nCuota' => $cuotas[0]['numero'] ?? null,
                        'bancos_idbancos' => $idBancoMov,
                        'estado' => '1',
                    ]);
                }
            } elseif ($montoConvertido > 0) {
                $idBancoMov = DB::table('bancos')->insertGetId([
                    'entidadBancaria_identidadBancaria' => $entidadBancariaId,
                    'fechaRegistro' => $fechaPago,
                    'informacion' => mb_substr($bankPaymentInformation, 0, self::BANK_INFORMATION_MAX_LENGTH, 'UTF-8'),
                    'monto' => $montoBanco,
                    'tipoMov' => 'I',
                ]);
                $paymentBankMovementId = $idBancoMov;

                if ($storedPath) {
                    DB::table('evidenciapago')->insert([
                        'fechaCarga' => now()->format('Y-m-d H:i:s'),
                        'archivo' => $storedPath,
                        'bancos_idbancos' => $idBancoMov,
                    ]);
                }

                $quoteInstallmentNumber = ($pagoData['origen_pago'] ?? '') === 'cotizacion'
                    ? (int) ($pagoData['cuota_cotizacion_numero'] ?? 0)
                    : 0;
                $scheduledQuoteDetail = $quoteInstallmentNumber > 0 && empty($cuotas)
                    ? DB::table('detallecxc')
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                        ->where('nCuota', $quoteInstallmentNumber)
                        ->where('estado', '0')
                        ->lockForUpdate()
                        ->first(['iddetalleCXC'])
                    : null;
                $paymentDetailData = [
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => $monedaPagoId,
                    'descripcion' => mb_substr($descripcion, 0, 80),
                    'fechaPagoProgramada' => $cuotas[0]['fecha'] ?? $pagoData['cuota_cotizacion_fecha'] ?? $fechaPago,
                    'fechaPago' => $fechaPago,
                    'nCuota' => $cuotas[0]['numero'] ?? ($quoteInstallmentNumber > 0 ? $quoteInstallmentNumber : null),
                    'bancos_idbancos' => $idBancoMov,
                    'estado' => '1',
                ];
                if ($scheduledQuoteDetail) {
                    DB::table('detallecxc')
                        ->where('iddetalleCXC', $scheduledQuoteDetail->iddetalleCXC)
                        ->update($paymentDetailData);
                    $detallePagoId = (int) $scheduledQuoteDetail->iddetalleCXC;
                } else {
                    $detallePagoId = DB::table('detallecxc')->insertGetId($paymentDetailData);
                }
            } elseif ($registrarCxcSinMonto) {
                $zeroValuePaymentInformation = $quotationNumber !== null && $quotationNumber !== ''
                    ? $bankPaymentInformation
                    : 'Registro CXC sin importe #' . $idCxc . ' - ' . $descripcion;
                $zeroValuePaymentDetailDescription = $quotationNumber !== null && $quotationNumber !== ''
                    ? 'Registro de cotización sin importe: ' . $descripcion
                    : 'Registro de servicio sin importe: ' . $descripcion;
                $idBancoMov = DB::table('bancos')->insertGetId([
                    'entidadBancaria_identidadBancaria' => $entidadBancariaId,
                    'fechaRegistro' => $fechaPago,
                    'informacion' => mb_substr(
                        $zeroValuePaymentInformation,
                        0,
                        self::BANK_INFORMATION_MAX_LENGTH,
                        'UTF-8'
                    ),
                    'monto' => 0,
                    'tipoMov' => 'I',
                ]);
                $paymentBankMovementId = $idBancoMov;

                if ($storedPath) {
                    DB::table('evidenciapago')->insert([
                        'fechaCarga' => now()->format('Y-m-d H:i:s'),
                        'archivo' => $storedPath,
                        'bancos_idbancos' => $idBancoMov,
                    ]);
                }

                DB::table('detallecxc')->insert([
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => $monedaPagoId,
                    'descripcion' => mb_substr($zeroValuePaymentDetailDescription, 0, 80),
                    'fechaPagoProgramada' => $fechaPago,
                    'fechaPago' => $fechaPago,
                    'nCuota' => null,
                    'bancos_idbancos' => $idBancoMov,
                    'estado' => '1',
                ]);
            } else {
                $idBancoMov = null;
            }

            foreach ($idBancoMov ? array_slice($cuotas, 1) : [] as $cuota) {
                if ((float) ($cuota['monto'] ?? 0) <= 0.005) {
                    continue;
                }
                $scheduledDescription = ($pagoData['origen_pago'] ?? '') === 'cotizacion'
                    ? 'Cuota programada ' . $cuota['numero'] . ' - Monto: ' . number_format((float) $cuota['monto'], 2, '.', '')
                    : 'Cuota programada ' . $cuota['numero'];
                DB::table('detallecxc')->insert([
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => ($pagoData['origen_pago'] ?? '') === 'cotizacion'
                        ? $monedaBaseId
                        : $monedaPagoId,
                    'descripcion' => mb_substr($scheduledDescription, 0, 80),
                    'fechaPagoProgramada' => $cuota['fecha'],
                    'fechaPago' => null,
                    'nCuota' => $cuota['numero'],
                    'bancos_idbancos' => $idBancoMov,
                    'estado' => '0',
                ]);
            }

            if (Schema::hasTable('nota_credito_aplicacion') && Schema::hasTable('nota_credito')) {
                foreach ($notaCreditoAplicaciones as $application) {
                    DB::table('nota_credito_aplicacion')->insert([
                        'nota_credito_idnotacredito' => (int) $application['nota_credito_idnotacredito'],
                        'cuentasPorCobrar_idcuentasPorCobrar' => (int) $idCxc,
                        'monto' => round((float) $application['monto'], 2),
                        'fechaAplicacion' => $fechaPago,
                        'estado' => '1',
                    ]);
                }
                foreach (collect($notaCreditoAplicaciones)->pluck('nota_credito_idnotacredito')->unique() as $noteId) {
                    $noteAmount = (float) DB::table('nota_credito')->where('idnotacredito', $noteId)->value('monto');
                    $noteUsed = (float) DB::table('nota_credito_aplicacion')
                        ->where('nota_credito_idnotacredito', $noteId)
                        ->where('estado', '1')
                        ->sum('monto');
                    if ($noteAmount > 0 && $noteUsed + 0.01 >= $noteAmount) {
                        DB::table('nota_credito')
                            ->where('idnotacredito', $noteId)
                            ->where('estado', 'E')
                            ->update(['estado' => 'A']);
                    }
                }
            }

            $deudaPendiente = round(max(
                0,
                $deudaActual - $montoAplicado - $montoDeduccion - $montoFavorAplicado - $montoNotaCreditoAplicado
            ), 2);
            $pagoCompleto = $deudaPendiente <= 0;
            $paymentMethod = DB::table('formapago')->where('idformaPago', $formaPagoId)->value('detalle');
            $isRetention = ($pagoData['origen_pago'] ?? '') === 'cotizacion'
                && array_key_exists('is_retention_por_tipo_servicio', $pagoData)
                ? filter_var($pagoData['is_retention_por_tipo_servicio'], FILTER_VALIDATE_BOOLEAN)
                : (string) DB::table('cliente')
                    ->where('idcliente', $cxc->cliente_idcliente)
                    ->value('detraccion') === '1';
            $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
            $periodEnd = $pagoData['fechaFin'] ?? $cxc->fechaCancelacion ?? $period[1] ?? null;
            $creditInstallments = max(1, (int) ($cxc->canCuotas ?? count($cuotas) ?: 1));
            $paidInstallments = (int) DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                ->where('estado', '1')
                ->whereNotNull('nCuota')
                ->max('nCuota');
            $nextCreditInstallment = $creditInstallments > 1
                ? min($creditInstallments, max(1, ($paidInstallments ?? 0) + 1))
                : 1;
            $nuevoEstado = self::resolvePaymentState(
                $deudaPendiente,
                $montoDeduccion,
                (string) $paymentMethod,
                $isRetention,
                $periodEnd,
                null,
                $nextCreditInstallment,
                $creditInstallments,
                ($pagoData['modo_pago'] ?? 'total') === 'parcial'
            );
            if ($montoDeduccionPendiente > 0) {
                if ($deudaPendiente + 0.01 < $montoDeduccionPendiente) {
                    throw new \RuntimeException('El saldo pendiente de detracción/retención no coincide con el monto restante de la cuenta.');
                }
                if (abs($deudaPendiente - $montoDeduccionPendiente) <= 0.01) {
                    $isAutodetraccionPending = !$isRetention
                        && ($pagoData['withholding_decision'] ?? null) === 'full_pending';
                    $nuevoEstado = $isRetention
                        ? 'Pendiente a Retención'
                        : ($isAutodetraccionPending ? 'Pendiente Autodetracción' : 'Pendiente a Detracción');
                } elseif (($pagoData['withholding_decision'] ?? null) !== 'partial_pending') {
                    throw new \RuntimeException('El saldo pendiente de detracción/retención no coincide con el monto restante de la cuenta.');
                }
            }
            $persistedState = str_contains(mb_strtolower((string) $nuevoEstado, 'UTF-8'), 'pendiente a credito')
                ? 'Pendiente a credito'
                : $nuevoEstado;
            $pagoCompletoParaRenovar = $pagoCompleto
                || in_array($persistedState, [
                    'Pendiente Autodetracción',
                    'Pendiente Autoretención',
                    'Pendiente a Detracción',
                    'Pendiente a Retención',
                ], true);

            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $idCxc)
                ->update([
                    'montoActual' => $deudaPendiente,
                    'canCuotas' => !empty($cuotas) ? count($cuotas) : $cxc->canCuotas,
                    'moneda_idmoneda' => $monedaBaseId,
                    'docReferencia' => $docRef !== '' ? mb_substr($docRef, 0, 15) : $cxc->docReferencia,
                    'estado' => $persistedState,
                ]);

            if (
                in_array(mb_strtoupper(trim((string) $persistedState), 'UTF-8'), ['3', 'CANCELADO'], true)
                && trim($docRef) !== ''
            ) {
                $this->syncServiceDocumentReferences(
                    (array) ($pagoData['servicio_ids'] ?? []),
                    $docRef,
                    $pagoData['usuario_usuario'] ?? null
                );
            }

            $isServiceCreditPlan = ($pagoData['origen_pago'] ?? '') !== 'cotizacion'
                && count($cuotas) > 1
                && $paymentMethod
                && str_contains(Str::ascii(mb_strtolower((string) $paymentMethod, 'UTF-8')), 'credito');
            if ($isServiceCreditPlan) {
                $this->createServiceCreditInstallmentReceivables($cxc, $cuotas, $pagoData);
            }

            if (($creditInstallmentParentId = $this->creditInstallmentParentId((string) ($cxc->descripcion ?? ''))) !== null) {
                $this->syncServiceCreditPlanParent(
                    $creditInstallmentParentId,
                    (int) $cxc->idcuentasPorCobrar,
                    $fechaPago,
                    $paymentBankMovementId
                );
            }

            if ($montoDeduccion > 0 || (int) ($pagoData['withholding_bank_id'] ?? 0) > 0) {
                $deductionLabel = $isRetention ? 'Retención' : 'Detracción';
                $deductionDateTime = $this->paymentDateTime(
                    (string) ($pagoData['withholding_fecha'] ?? $fechaPago)
                );
                $withholdingDescription = trim((string) ($pagoData['withholding_description'] ?? ''));
                $deductionBankId = (int) ($pagoData['withholding_bank_id'] ?? 0);
                if ($deductionBankId <= 0) {
                    if (($pagoData['origen_pago'] ?? '') === 'cotizacion') {
                        $quotationNumber = preg_match('/^COTIZACION:(.+)$/u', (string) ($cxc->descripcion ?? ''), $quotationMatch) === 1
                            ? trim($quotationMatch[1])
                            : 'CXC #' . $idCxc;
                        $quotationClient = DB::table('cliente')
                            ->where('idcliente', $cxc->cliente_idcliente)
                            ->first(['razonSocial', 'nombreComercial']);
                        $clientName = trim((string) ($quotationClient->razonSocial ?? $quotationClient->nombreComercial ?? ''));
                        $movementInformation = implode(' | ', array_filter([
                            $deductionLabel . ' pagada ' . $quotationNumber,
                            $clientName !== '' ? 'Cliente: ' . $clientName : '',
                            $withholdingDescription,
                        ]));
                    } else {
                        $movementInformation = $this->serviceWithholdingMovementInformation(
                            $cxc,
                            $deductionLabel,
                            $deductionDateTime,
                            $withholdingDescription
                        );
                    }
                    $deductionBankId = DB::table('bancos')->insertGetId([
                        'entidadBancaria_identidadBancaria' => $this->bancoNacionId(),
                        'fechaRegistro' => $deductionDateTime,
                        'informacion' => mb_substr($movementInformation, 0, self::BANK_INFORMATION_MAX_LENGTH, 'UTF-8'),
                        'monto' => $montoDeduccion,
                        'tipoMov' => 'T',
                    ]);
                    $deductionProofPath = $pagoData['withholding_proof_path'] ?? $storedPath;
                    if ($deductionProofPath) {
                        DB::table('evidenciapago')->insert([
                            'fechaCarga' => now()->format('Y-m-d H:i:s'),
                            'archivo' => $deductionProofPath,
                            'bancos_idbancos' => $deductionBankId,
                        ]);
                    }
                }
                DB::table('detallecxc')->insert([
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => $monedaBaseId,
                    'descripcion' => $deductionLabel . ' aplicada',
                    'fechaPagoProgramada' => $deductionDateTime,
                    'fechaPago' => $deductionDateTime,
                    'nCuota' => null,
                    'bancos_idbancos' => $deductionBankId,
                    'estado' => '1',
                ]);
            }

            $creditBankId = null;
            if ($montoFavorAplicado > 0) {
                $creditBankId = DB::table('bancos')->insertGetId([
                    'entidadBancaria_identidadBancaria' => $entidadBancariaId,
                    'fechaRegistro' => $fechaPago,
                    'informacion' => mb_substr('Aplicación saldo a favor a CXC #' . $idCxc, 0, 100),
                    'monto' => $montoFavorAplicado,
                    'tipoMov' => 'C',
                ]);
                if ($storedPath) {
                    DB::table('evidenciapago')->insert([
                        'fechaCarga' => now()->format('Y-m-d H:i:s'),
                        'archivo' => $storedPath,
                        'bancos_idbancos' => $creditBankId,
                    ]);
                }
            }

            if ($montoDeduccionPendiente > 0) {
                $paymentBankMovementId ??= $creditBankId;
                $paymentBankMovementId ??= isset($pagoData['group_payment_bank_movement_id'])
                    ? (int) $pagoData['group_payment_bank_movement_id']
                    : null;
                if ($paymentBankMovementId === null) {
                    throw new \RuntimeException('No se encontró el movimiento bancario que respalda el pago con detracción/retención pendiente.');
                }
                $existingPendingWithholding = DB::table('detallecxc')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                    ->where('estado', '0')
                    ->where(function ($query): void {
                        $query->where('descripcion', 'like', 'Detracción pendiente:%')
                            ->orWhere('descripcion', 'like', 'Retención pendiente:%');
                    })
                    ->exists();
                if (!$existingPendingWithholding) {
                    $pendingWithholdingLabel = $isRetention ? 'Retención pendiente: ' : 'Detracción pendiente: ';
                    DB::table('detallecxc')->insert([
                        'formaPago_idformaPago' => $formaPagoId,
                        'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                        'moneda_idmoneda' => $monedaBaseId,
                        'descripcion' => mb_substr($pendingWithholdingLabel . number_format($montoDeduccionPendiente, 2, '.', ''), 0, 50),
                        'fechaPagoProgramada' => $fechaPago,
                        'fechaPago' => null,
                        'nCuota' => null,
                        'bancos_idbancos' => $paymentBankMovementId,
                        'estado' => '0',
                    ]);
                }
            }

            if ($montoFavorAplicado > 0) {
                DB::table('detallecxc')->insert([
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => $monedaBaseId,
                    'descripcion' => 'Aplicación saldo a favor',
                    'fechaPagoProgramada' => $fechaPago,
                    'fechaPago' => $fechaPago,
                    'nCuota' => null,
                    'bancos_idbancos' => $creditBankId,
                    'estado' => '1',
                ]);
            }

            if ($montoExcedente > 0) {
                $saldoFavorCurrencyId = $paymentCurrencyMode === 'other'
                    ? $monedaPagoId
                    : $monedaBaseId;
                $quotationNumber = preg_match('/^COTIZACION:(.+)$/u', trim((string) ($cxc->descripcion ?? '')), $quotationMatch) === 1
                    ? trim($quotationMatch[1])
                    : null;
                if ($quotationNumber !== null && $quotationNumber !== '') {
                    $overpaymentInformation = $bankPaymentInformation;
                } else {
                    $clientName = DB::table('cliente')
                        ->where('idcliente', $cxc->cliente_idcliente)
                        ->selectRaw("COALESCE(NULLIF(TRIM(razonSocial), ''), NULLIF(TRIM(nombreComercial), ''), idcliente) as resultado_final")
                        ->value('resultado_final');
                    $servicePeriodDate = !empty($cxc->fechaCancelacion)
                        ? Carbon::parse($cxc->fechaCancelacion)
                        : Carbon::parse($fechaPago);
                    $servicePeriod = $servicePeriodDate->locale('es')->monthName . ' ' . $servicePeriodDate->year;
                    $overpaymentInformation = 'Saldo a favor del cliente por sobrepago de '
                        . $servicePeriod . ' - ' . trim((string) $clientName);
                }
                $saldoBancoId = DB::table('bancos')->insertGetId([
                    'entidadBancaria_identidadBancaria' => $entidadBancariaId,
                    'fechaRegistro' => $fechaPago,
                    'informacion' => mb_substr($overpaymentInformation, 0, 100),
                    'monto' => $montoExcedente,
                    'tipoMov' => 'A',
                ]);

                DB::table('detallecxc')->insert([
                    'formaPago_idformaPago' => $formaPagoId,
                    'cuentasPorCobrar_idcuentasPorCobrar' => $idCxc,
                    'moneda_idmoneda' => $saldoFavorCurrencyId,
                    'descripcion' => mb_substr('Saldo a favor por sobrepago: ' . number_format($montoExcedente, 2, '.', ''), 0, 50),
                    'fechaPagoProgramada' => $fechaPago,
                    'fechaPago' => $fechaPago,
                    'nCuota' => null,
                    'bancos_idbancos' => $saldoBancoId,
                    'estado' => 'A',
                ]);

            }

            // 5. Solo un pago completo renueva el servicio y crea el siguiente periodo.
            $serviceIds = $pagoData['servicio_ids'] ?? null;
            if (empty($serviceIds) && !empty($pagoData['servicioCliente_idservicioCliente'])) {
                $serviceIds = [(int) $pagoData['servicioCliente_idservicioCliente']];
            }
            $renewalServiceIds = $pagoData['renewal_service_ids'] ?? $serviceIds;
            $parsedRenewalServiceIds = array_values(array_unique(array_filter(array_map(
                'intval',
                (array) $renewalServiceIds
            ))));
            $tipoCobroId = !empty($pagoData['tipoCobro_idtipoCobros'])
                ? (int) $pagoData['tipoCobro_idtipoCobros']
                : null;
            $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
            $periodEnd = $cxc->fechaCancelacion ?? ($period[1] ?? null);
            $isCreditInstallment = $this->creditInstallmentParentId((string) ($cxc->descripcion ?? '')) !== null;
            $renewalCxcId = (int) ($pagoData['renewal_cxc_id'] ?? $idCxc);
            $renewalCxcIds = array_values(array_unique(array_filter(array_map(
                'intval',
                (array) ($pagoData['renewal_cxc_ids'] ?? [$renewalCxcId])
            ))));
            $isRenewalCxc = !$isCreditInstallment && in_array((int) $idCxc, $renewalCxcIds, true);
            $advanceUntil = $pagoData['adelanto_hasta'] ?? null;
            $advanceMonths = (int) ($pagoData['adelanto_meses'] ?? 0);
            if ($pagoCompletoParaRenovar && $isRenewalCxc && $periodEnd) {
                if ($advanceMonths > 1 && $advanceUntil && $parsedRenewalServiceIds !== []) {
                    $this->cancelarCxcsCubiertasPorAdelanto(
                        $cxc,
                        $parsedRenewalServiceIds,
                        (string) ($pagoData['adelanto_desde'] ?? $periodEnd),
                        (string) $advanceUntil
                    );
                }
            }
            $nextCxcId = $pagoCompletoParaRenovar
                && $isRenewalCxc
                && $parsedRenewalServiceIds !== []
                && self::shouldRenewAfterFullPayment($periodEnd)
                ? $this->renovarServicioVinculado(
                    $cxc,
                    0,
                    Carbon::now(),
                    $parsedRenewalServiceIds,
                    $tipoCobroId,
                    $advanceMonths > 1 ? (string) $advanceUntil : null,
                    $advanceMonths > 1,
                    $advanceMonths > 1 ? null : ($pagoData['fechaFin'] ?? null),
                    $fechaPago
                )
                : null;
            if ($nextCxcId) {
                $this->registrarFechaPagoSiguienteCxc((int) $nextCxcId, $fechaPago);
            }

            return [
                'idcuentasPorCobrar' => $idCxc,
                'montoPagado' => $montoAplicado,
                'montoDeduccion' => $montoDeduccion,
                'montoSaldoFavorAplicado' => $montoFavorAplicado,
                'montoNotaCreditoAplicado' => $montoNotaCreditoAplicado,
                'montoRecibido' => $montoRecibido,
                'montoConvertido' => $montoConvertido,
                'paymentBankMovementId' => $paymentBankMovementId,
                'montoExcedente' => $montoExcedente,
                'montoActual' => $deudaPendiente,
                'estado' => $nuevoEstado,
                'renovado' => $pagoCompletoParaRenovar,
                'siguienteCxcId' => $nextCxcId,
            ];
        });
    }

    private function registrarFechaPagoSiguienteCxc(int $nextCxcId, string $fechaPago): void
    {
        DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $nextCxcId)
            ->whereNull('fechaRegistro')
            ->update(['fechaRegistro' => $fechaPago]);
    }

    private function paymentDateTime(?string $selectedDate): string
    {
        $date = Carbon::parse($selectedDate ?? now())->format('Y-m-d');

        return $date . ' ' . now()->format('H:i:s');
    }

    private function serviceWithholdingPeriodKey(object $cxc, string $fallbackDate): string
    {
        $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
        $periodEnd = $cxc->fechaCancelacion ?? $period[1] ?? $fallbackDate;

        return Carbon::parse($periodEnd)->format('Y-m');
    }

    private function serviceWithholdingMovementInformation(
        object $cxc,
        string $deductionLabel,
        string $paymentDate,
        string $comment = ''
    ): string {
        $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
        $periodEnd = $cxc->fechaCancelacion ?? $period[1] ?? $paymentDate;
        $periodLabel = mb_strtolower(Carbon::parse($periodEnd)->locale('es')->translatedFormat('F Y'), 'UTF-8');
        $clientColumns = array_values(array_filter(
            ['razonSocial', 'nombreComercial'],
            static fn (string $column): bool => Schema::hasColumn('cliente', $column)
        ));
        $client = $clientColumns === []
            ? null
            : DB::table('cliente')->where('idcliente', $cxc->cliente_idcliente)->first($clientColumns);
        $clientNames = array_values(array_filter(array_map(
            static fn (string $column): string => trim((string) ($client->{$column} ?? '')),
            $clientColumns
        )));
        $clientName = implode(' - ', array_unique($clientNames));
        $prefix = $deductionLabel . ' pagada de ' . $periodLabel;
        $comment = trim($comment);
        $commentSuffix = $comment !== '' ? ' | ' . $comment : '';
        $clientPrefix = $clientName !== '' ? ' - ' : '';
        $remainingClientLength = max(
            0,
            self::BANK_INFORMATION_MAX_LENGTH
                - mb_strlen($prefix, 'UTF-8')
                - mb_strlen($clientPrefix, 'UTF-8')
                - mb_strlen($commentSuffix, 'UTF-8')
        );
        $clientName = mb_substr($clientName, 0, $remainingClientLength, 'UTF-8');
        $information = $prefix . ($clientName !== '' ? $clientPrefix . $clientName : '') . $commentSuffix;

        return $information;
    }

    public function registrarDetraccionPendiente(
        int|string $idCxc,
        ?UploadedFile $comprobante,
        array|int|string|null $servicioIds = null,
        string $descripcion = '',
        ?string $fechaPago = null,
        bool $preservePendingAmountInDetail = false,
        ?int $sharedBankMovementId = null
    ): array {
        $storedPath = $comprobante?->store('comprobantes-pago/cxc', 'public');
        if ($comprobante !== null && !$storedPath) {
            throw new \RuntimeException('No se pudo guardar el comprobante de detracción/retención.');
        }

        try {
            return DB::transaction(function () use ($idCxc, $storedPath, $servicioIds, $descripcion, $fechaPago, $preservePendingAmountInDetail, $sharedBankMovementId): array {
                $cxc = DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $idCxc)
                    ->lockForUpdate()
                    ->first();

                if (!$cxc || !in_array((string) $cxc->estado, ['Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención'], true) || (float) $cxc->montoActual <= 0) {
                    throw new \RuntimeException('La cuenta no tiene una detracción/retención pendiente por confirmar.');
                }

                $pendingDetail = DB::table('detallecxc')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                    ->where('estado', '0')
                    ->where(function ($query): void {
                        $query->where('descripcion', 'like', 'Detracción pendiente:%')
                            ->orWhere('descripcion', 'like', 'Retención pendiente:%');
                    })
                    ->orderByDesc('iddetalleCXC')
                    ->first();
                if (!$pendingDetail) {
                    throw new \RuntimeException('No se encontró el detalle de detracción/retención pendiente de esta cuenta.');
                }

                $nationBankId = $this->bancoNacionId();
                $paymentDateTime = $this->paymentDateTime($fechaPago);
                $deductionAmount = round((float) $cxc->montoActual, 2);
                $recordedDeductionAmount = preg_match(
                    '/:\s*([0-9]+(?:\.[0-9]{1,2})?)/',
                    (string) $pendingDetail->descripcion,
                    $pendingAmountMatch
                ) === 1
                    ? number_format((float) $pendingAmountMatch[1], 2, '.', '')
                    : number_format($deductionAmount, 2, '.', '');
                $isRetention = str_starts_with((string) $pendingDetail->descripcion, 'Retención pendiente:');
                $isAutodetraccion = !$isRetention && (string) $cxc->estado === 'Pendiente Autodetracción';
                $isAutoretention = !$preservePendingAmountInDetail
                    && $isRetention
                    && (string) $cxc->estado === 'Pendiente Autoretención';
                $deductionLabel = $isRetention
                    ? 'Retención'
                    : ($isAutodetraccion ? 'Autodetracción' : 'Detracción');
                $currencySymbol = trim((string) DB::table('moneda')
                    ->where('idmoneda', $pendingDetail->moneda_idmoneda)
                    ->value('simbolo')) ?: 'S/';
                if (mb_strtolower($currencySymbol, 'UTF-8') === 's') {
                    $currencySymbol = 'S/';
                }
                $paymentComment = trim($descripcion);
                $bankMovementId = $sharedBankMovementId ?? 0;
                if ($bankMovementId <= 0) {
                    if (str_starts_with((string) ($cxc->descripcion ?? ''), 'COTIZACION:')) {
                        $quotationNumber = trim(substr((string) $cxc->descripcion, strlen('COTIZACION:')));
                        $movementInformation = $isAutodetraccion || $isAutoretention
                            ? ($isAutodetraccion ? 'Autodetracción' : 'Autoretención') . ' pagada de ' . $quotationNumber . ' | '
                                . $currencySymbol . ' ' . number_format((float) $cxc->montoOriginal, 2, '.', ',')
                                . ' | Se pagó ' . ($isAutodetraccion ? 'autodetracción' : 'autoretención') . ': '
                                . number_format($deductionAmount, 0, '.', ',') . ' soles'
                            : $deductionLabel . ' pagada de ' . $quotationNumber . ' del monto '
                                . $currencySymbol . ' ' . number_format((float) $cxc->montoOriginal, 2, '.', ',');
                        if ($preservePendingAmountInDetail && $paymentComment !== '') {
                            $movementLabel = $isAutodetraccion
                                ? 'Autodetracción'
                                : ($isAutoretention ? 'Autoretención' : $deductionLabel);
                            $movementInformation = $movementLabel . ' pagada de CXC #' . $idCxc . ' | ' . $paymentComment;
                            if (mb_strlen($movementInformation, 'UTF-8') > self::BANK_INFORMATION_MAX_LENGTH) {
                                $movementInformation = $movementLabel . ' #' . $idCxc . ' | ' . $paymentComment;
                            }
                        } elseif ($isAutodetraccion && $paymentComment !== '') {
                            $movementInformation .= ' | Comentario: ' . $paymentComment;
                        } elseif (!$isAutodetraccion && !$isAutoretention && $paymentComment !== '') {
                            $movementInformation .= ' | ' . $paymentComment;
                        }
                    } else {
                        $serviceDeductionLabel = (string) $cxc->estado === 'Pendiente Autodetracción'
                            ? 'Autodetracción'
                            : ((string) $cxc->estado === 'Pendiente Autoretención'
                                ? 'Autoretención'
                                : $deductionLabel);
                        $movementInformation = $this->serviceWithholdingMovementInformation(
                            $cxc,
                            $serviceDeductionLabel,
                            $paymentDateTime,
                            $paymentComment
                        );
                    }
                    $bankMovementId = DB::table('bancos')->insertGetId([
                        'entidadBancaria_identidadBancaria' => $nationBankId,
                        'fechaRegistro' => $paymentDateTime,
                        'informacion' => mb_substr($movementInformation, 0, self::BANK_INFORMATION_MAX_LENGTH, 'UTF-8'),
                        'monto' => $deductionAmount,
                        'tipoMov' => 'T',
                    ]);

                    if ($storedPath !== null) {
                        DB::table('evidenciapago')->insert([
                            'fechaCarga' => now()->format('Y-m-d H:i:s'),
                            'archivo' => $storedPath,
                            'bancos_idbancos' => $bankMovementId,
                        ]);
                    }
                }
                DB::table('detallecxc')
                    ->where('iddetalleCXC', $pendingDetail->iddetalleCXC)
                    ->update([
                        'fechaPago' => $paymentDateTime,
                        'bancos_idbancos' => $bankMovementId,
                        'descripcion' => $deductionLabel . ' aplicada'
                            . ($preservePendingAmountInDetail ? ': ' . $recordedDeductionAmount : ''),
                        'estado' => '1',
                    ]);

                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $idCxc)
                    ->update(['montoActual' => 0, 'estado' => '3']);

                $parsedServiceIds = [];
                if (is_array($servicioIds)) {
                    $parsedServiceIds = array_values(array_filter(array_map('intval', $servicioIds)));
                } elseif ($servicioIds !== null && (int) $servicioIds > 0) {
                    $parsedServiceIds = [(int) $servicioIds];
                }
                if ($parsedServiceIds === []
                    && preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? ''), $match) === 1) {
                    $parsedServiceIds = array_values(array_filter(array_map('intval', explode(',', $match[1]))));
                }

                $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
                $periodEnd = $cxc->fechaCancelacion ?? $period[1] ?? null;
                $nextCxcId = $periodEnd && $parsedServiceIds !== []
                    ? $this->renovarServicioVinculado(
                        $cxc,
                        0,
                        Carbon::now(),
                        $parsedServiceIds,
                        (int) ($cxc->tipoCobro_idtipoCobros ?? 0),
                        null,
                        false,
                        null,
                        $paymentDateTime
                    )
                    : null;

                return [
                    'idcuentasPorCobrar' => (int) $idCxc,
                    'montoDeduccion' => $deductionAmount,
                    'tipoDeduccion' => $deductionLabel,
                    'estado' => '3',
                    'renovado' => $nextCxcId !== null,
                    'siguienteCxcId' => $nextCxcId,
                ];
            });
        } catch (\Throwable $exception) {
            if ($storedPath !== null && Storage::disk('public')->exists($storedPath)) {
                Storage::disk('public')->delete($storedPath);
            }
            throw $exception;
        }
    }

    public function registrarDetraccionesPendientes(
        array $cxcIds,
        ?UploadedFile $comprobante,
        array|int|string|null $servicioIds = null,
        string $descripcion = '',
        ?string $fechaPago = null
    ): array {
        $cxcIds = array_values(array_unique(array_filter(
            array_map('intval', $cxcIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($cxcIds === []) {
            throw new \RuntimeException('Debe seleccionar al menos una cuenta con detracción/retención pendiente.');
        }

        $storedPath = $comprobante?->store('comprobantes-pago/cxc', 'public');
        if ($comprobante !== null && !$storedPath) {
            throw new \RuntimeException('No se pudo guardar el comprobante de detracción/retención.');
        }

        try {
            return DB::transaction(function () use ($cxcIds, $storedPath, $servicioIds, $descripcion, $fechaPago): array {
                $inputServiceIds = is_array($servicioIds)
                    ? array_values(array_filter(array_map('intval', $servicioIds)))
                    : (($servicioIds !== null && (int) $servicioIds > 0) ? [(int) $servicioIds] : []);
                $paymentDateTime = $this->paymentDateTime($fechaPago);
                $cxcs = DB::table('cuentasporcobrar')
                    ->whereIn('idcuentasPorCobrar', $cxcIds)
                    ->orderBy('idcuentasPorCobrar')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('idcuentasPorCobrar');
                if ($cxcs->count() !== count($cxcIds)) {
                    throw new \RuntimeException('Una de las cuentas por cobrar seleccionadas ya no existe.');
                }

                $groups = [];
                foreach ($cxcIds as $cxcId) {
                    $cxc = $cxcs->get($cxcId);
                    $pendingDetail = DB::table('detallecxc')
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                        ->where('estado', '0')
                        ->where(function ($query): void {
                            $query->where('descripcion', 'like', 'Detracción pendiente:%')
                                ->orWhere('descripcion', 'like', 'Retención pendiente:%');
                        })
                        ->orderByDesc('iddetalleCXC')
                        ->first();
                    if (!$pendingDetail) {
                        throw new \RuntimeException('No se encontró el detalle de detracción/retención pendiente de esta cuenta.');
                    }

                    $deductionLabel = (string) $cxc->estado === 'Pendiente Autodetracción'
                        ? 'Autodetracción'
                        : ((string) $cxc->estado === 'Pendiente Autoretención'
                            ? 'Autoretención'
                            : (str_starts_with((string) $pendingDetail->descripcion, 'Retención pendiente:')
                                ? 'Retención'
                                : 'Detracción'));
                    $groupKey = implode('|', [
                        (string) $cxc->cliente_idcliente,
                        (string) $pendingDetail->moneda_idmoneda,
                        $deductionLabel,
                        $this->serviceWithholdingPeriodKey($cxc, $paymentDateTime),
                    ]);
                    $groups[$groupKey] ??= [
                        'cxc_ids' => [],
                        'representative_cxc' => $cxc,
                        'deduction_label' => $deductionLabel,
                        'amount' => 0.0,
                    ];
                    $groups[$groupKey]['cxc_ids'][] = $cxcId;
                    $groups[$groupKey]['amount'] = round(
                        $groups[$groupKey]['amount'] + (float) $cxc->montoActual,
                        2
                    );
                }

                $sharedBankMovementIdByCxc = [];
                foreach ($groups as $group) {
                    $movementInformation = $this->serviceWithholdingMovementInformation(
                        $group['representative_cxc'],
                        $group['deduction_label'],
                        $paymentDateTime,
                        trim($descripcion)
                    );
                    $bankMovementId = DB::table('bancos')->insertGetId([
                        'entidadBancaria_identidadBancaria' => $this->bancoNacionId(),
                        'fechaRegistro' => $paymentDateTime,
                        'informacion' => mb_substr($movementInformation, 0, self::BANK_INFORMATION_MAX_LENGTH, 'UTF-8'),
                        'monto' => $group['amount'],
                        'tipoMov' => 'T',
                    ]);
                    if ($storedPath !== null) {
                        DB::table('evidenciapago')->insert([
                            'fechaCarga' => now()->format('Y-m-d H:i:s'),
                            'archivo' => $storedPath,
                            'bancos_idbancos' => $bankMovementId,
                        ]);
                    }
                    foreach ($group['cxc_ids'] as $cxcId) {
                        $sharedBankMovementIdByCxc[$cxcId] = $bankMovementId;
                    }
                }

                $results = [];

                foreach ($cxcIds as $cxcId) {
                    $cxc = $cxcs->get($cxcId);

                    $linkedServiceIds = $this->serviceIdsForCreditPlan($cxc);
                    if ($linkedServiceIds === [] && count($cxcIds) === 1) {
                        $linkedServiceIds = $inputServiceIds;
                    }
                    $results[] = $this->registrarDetraccionPendiente(
                        $cxcId,
                        null,
                        $linkedServiceIds,
                        $descripcion,
                        $fechaPago,
                        true,
                        $sharedBankMovementIdByCxc[$cxcId]
                    );
                }

                return [
                    'montoDeduccion' => round((float) collect($results)->sum('montoDeduccion'), 2),
                    'tipoDeduccion' => $results[0]['tipoDeduccion'],
                    'estado' => '3',
                    'resultados' => $results,
                ];
            });
        } catch (\Throwable $exception) {
            if ($storedPath !== null && Storage::disk('public')->exists($storedPath)) {
                Storage::disk('public')->delete($storedPath);
            }
            throw $exception;
        }
    }

    private function bancoNacionId(): int
    {
        $nameColumns = array_values(array_filter(
            ['razonSocial', 'descripcion'],
            static fn(string $column): bool => Schema::hasColumn('entidadbancaria', $column)
        ));
        if ($nameColumns === []) {
            throw new \RuntimeException('Debe registrar la entidad bancaria Banco de la Nación para contabilizar la detracción/retención.');
        }

        $bank = DB::table('entidadbancaria')->get(array_merge(['identidadBancaria'], $nameColumns))
            ->first(static function ($row) use ($nameColumns): bool {
                foreach ($nameColumns as $column) {
                    $name = Str::ascii(mb_strtolower(trim((string) ($row->{$column} ?? '')), 'UTF-8'));
                    if (preg_match('/\bbanco\s+de\s+la\s+nacion\b/', $name) === 1) {
                        return true;
                    }
                }

                return false;
            });

        if (!$bank) {
            throw new \RuntimeException('Debe registrar la entidad bancaria Banco de la Nación para contabilizar la detracción/retención.');
        }

        return (int) $bank->identidadBancaria;
    }

    /**
     * Renovación automática del servicio vinculado y generación de la siguiente CXC 'PENDIENTE'.
     */

    public function renovarServicioVinculado(object $cxc, float $deudaPendiente = 0, mixed $fechaProceso = null, array|int|string|null $servicioIds = null, ?int $tipoCobroId = null, ?string $periodEndOverride = null, bool $preserveServiceEnd = false, ?string $nextPeriodEndOverride = null, ?string $successorRegistrationDate = null): ?int
    {
        $fechaProceso = $fechaProceso !== null
            ? Carbon::parse($fechaProceso)
            : Carbon::now();

        $parsedServiceIds = [];
        if (is_array($servicioIds)) {
            $parsedServiceIds = array_values(array_filter(array_map('intval', $servicioIds)));
        } elseif ($servicioIds !== null && (int) $servicioIds > 0) {
            $parsedServiceIds = [(int) $servicioIds];
        }

        $serviciosQuery = DB::table('serviciocliente as sc')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
            ->where('sc.cliente_idcliente', $cxc->cliente_idcliente)
            ->where('sc.estado', 'activo');
        $scheduledServiceIds = $this->scheduledDeactivationHistories()
            ->pluck('servicioCliente_idservicioCliente')
            ->map(fn($id): int => (int) $id)
            ->all();
        if ($scheduledServiceIds !== []) {
            $serviciosQuery->whereNotIn('sc.idservicioCliente', $scheduledServiceIds);
        }

        if (!empty($parsedServiceIds)) {
            $serviciosQuery->whereIn('sc.idservicioCliente', $parsedServiceIds);
        } else {
            preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? ''), $serviceMatch);
            $serviceIdsFromDescription = isset($serviceMatch[1])
                ? array_values(array_filter(array_map('intval', explode(',', $serviceMatch[1]))))
                : [];
            if ($serviceIdsFromDescription === []) {
                return null;
            }
            $serviciosQuery->whereIn('sc.idservicioCliente', $serviceIdsFromDescription);
        }

        $servicios = $serviciosQuery
            ->select(['sc.*', 'a.periodo as servicio_periodo'])
            ->orderBy('sc.fecheVencimiento')
            ->get();

        if ($servicios->isEmpty()) {
            return null;
        }

        $serviceTipoCobroId = $this->tipoCobroIdDesdeServicio([
            'servicio_periodo' => $servicios->first()->servicio_periodo ?? null,
        ]);
        $resolvedTipoCobroId = $serviceTipoCobroId > 0
            ? $serviceTipoCobroId
            : ($tipoCobroId ?? $cxc->tipoCobro_idtipoCobros ?? null);
        $tipoCobro = $resolvedTipoCobroId
            ? DB::table('tipocobro')->where('idtipoCobros', $resolvedTipoCobroId)->first()
            : null;

        if ($successorRegistrationDate !== null && !$preserveServiceEnd) {
            $existingSuccessorId = $this->refreshExistingSuccessorsAfterPayment(
                $cxc,
                $servicios,
                $resolvedTipoCobroId,
                $successorRegistrationDate
            );
            if ($existingSuccessorId !== null) {
                return $existingSuccessorId;
            }
        }

        $periodos = [];
        $montoPorServicio = [];
        $hasDistinctServiceEnds = $servicios
            ->pluck('fecheVencimiento')
            ->filter()
            ->map(fn($date): string => Carbon::parse($date)->toDateString())
            ->unique()
            ->count() > 1;
        $preserveIndividualPeriods = $hasDistinctServiceEnds && $nextPeriodEndOverride !== null;
        $currentPeriod = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
        $sourcePeriodEnd = $cxc->fechaCancelacion ?? ($currentPeriod[1] ?? null);
        $nextStart = $periodEndOverride
            ?? $sourcePeriodEnd
            ?? ($currentPeriod[1] ?? ($servicios->first()->fecheVencimiento ?? $fechaProceso->format('Y-m-d')));
        $nextStart = Carbon::parse($nextStart)->format('Y-m-d');
        foreach ($servicios as $servicio) {
            $serviceStart = $periodEndOverride
                ?? (
                    $successorRegistrationDate !== null && $servicios->count() === 1 && !$preserveServiceEnd
                        ? ($sourcePeriodEnd ?? ($servicio->fecheVencimiento ?? $nextStart))
                        : ($servicio->fecheVencimiento ?? ($sourcePeriodEnd ?? $nextStart))
                );
            $serviceStart = Carbon::parse($serviceStart)->format('Y-m-d');
            $serviceTipoCobroId = $this->tipoCobroIdDesdeServicio([
                'servicio_periodo' => $servicio->servicio_periodo ?? null,
            ]) ?: (int) ($servicio->tipoCobro_idtipoCobros ?? $resolvedTipoCobroId ?? 0);
            $serviceTipoCobro = $serviceTipoCobroId > 0
                ? DB::table('tipocobro')->where('idtipoCobros', $serviceTipoCobroId)->first()
                : $tipoCobro;
            $rec = strtoupper(trim((string) ($serviceTipoCobro->recurrencia ?? '')));
            $tiempo = (int) ($serviceTipoCobro->tiempo ?? 0);
            $mesesPeriodo = $this->monthsForService(
                $servicio->servicio_periodo ?? null,
                $serviceTipoCobro
            );

            if ($mesesPeriodo !== null) {
                $nuevaFechaVencimiento = ServicePeriod::addToDate($serviceStart, $mesesPeriodo)->format('Y-m-d');
            } elseif ($serviceTipoCobro && $rec === 'M' && $tiempo > 0) {
                $nuevaFechaVencimiento = Carbon::parse($serviceStart)->addMonthsNoOverflow($tiempo)->format('Y-m-d');
            } elseif ($serviceTipoCobro && $rec === 'D' && $tiempo > 0) {
                $nuevaFechaVencimiento = Carbon::parse($serviceStart)->addDays($tiempo)->format('Y-m-d');
            } else {
                $nuevaFechaVencimiento = ServicePeriod::addToDate($serviceStart, 1)->format('Y-m-d');
            }

            $serviceEndOverride = $nextPeriodEndOverride;
            if ($serviceEndOverride) {
                $requestedEnd = Carbon::parse($serviceEndOverride)->toDateString();
                if (
                    ($preserveIndividualPeriods && $requestedEnd !== $nuevaFechaVencimiento)
                    || (!$preserveIndividualPeriods && $requestedEnd === $nuevaFechaVencimiento)
                ) {
                    $serviceEndOverride = null;
                }
            }

            $montoServicio = round((float) ($servicio->monto ?? 0), 2);
            $isProratedPeriod = false;
            if (
                $mesesPeriodo === 1
                && !$periodEndOverride
                && !$preserveServiceEnd
                && !$serviceEndOverride
                && !$preserveIndividualPeriods
            ) {
                $serviceStartDate = Carbon::parse($serviceStart);
                if ($this->isMonthlyPeriodEnd($serviceStartDate)) {
                    $nuevaFechaVencimiento = $serviceStartDate->copy()->addMonthNoOverflow()->endOfMonth()->format('Y-m-d');
                } else {
                    $proration = $this->monthlyProrationForNextPeriod(
                        $cxc,
                        $servicio,
                        $serviceStart,
                        $montoServicio,
                        $serviceTipoCobro
                    );
                    if ($proration !== null) {
                        $nuevaFechaVencimiento = $proration['fecha_fin'];
                        $montoServicio = $proration['monto'];
                        $isProratedPeriod = true;
                    }
                }
            }

            $nuevaFechaVencimiento = $this->applyPeriodEndDay($nuevaFechaVencimiento, $serviceEndOverride);

            $periodos[] = [$serviceStart, $nuevaFechaVencimiento];
            $montoPorServicio[(int) $servicio->idservicioCliente] = $montoServicio;
        }

        $fechaInicio = collect($periodos)->min(fn(array $periodo) => $periodo[0]);
        $fechaFin = collect($periodos)->max(fn(array $periodo) => $periodo[1]);
        $montoServicios = round((float) array_sum($montoPorServicio), 2);
        $serviceMarker = 'SC-' . implode(',', $servicios->pluck('idservicioCliente')->all());
        if ($servicios->count() > 1) {
            return $this->renovarServiciosIndividuales(
                $cxc,
                $servicios,
                $fechaInicio,
                $fechaFin,
                $resolvedTipoCobroId,
                $periodEndOverride,
                $preserveServiceEnd,
                $successorRegistrationDate,
                $nextPeriodEndOverride
            );
        }
        $singleServiceId = (int) $servicios->first()->idservicioCliente;
        $existingPeriodForService = $this->findCxcForServicePeriod(
            $cxc,
            $singleServiceId,
            Carbon::parse($fechaInicio)->toDateString(),
            Carbon::parse($fechaFin)->toDateString()
        );
        if ($existingPeriodForService) {
            if ($successorRegistrationDate !== null) {
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $existingPeriodForService->idcuentasPorCobrar)
                    ->whereNull('fechaRegistro')
                    ->update(['fechaRegistro' => $successorRegistrationDate]);
            }

            return (int) $existingPeriodForService->idcuentasPorCobrar;
        }

        $successorPrefix = 'REN-CXC-' . $cxc->idcuentasPorCobrar . ' P ';
        $openStates = [
            '1',
            '2',
            '4',
            'NUEVO',
            'PagoCredito',
            'Pendiente cuota crédito',
            'PENDIENTE',
            'FACTURADO',
            'VENCIDO',
            'Pendiente Pago parcial',
            'Pendiente a credito',
            'Pendiente Autodetracción',
            'Pendiente Autoretención',
            'Pendiente a Detracción',
            'Pendiente a Retención',
        ];
        $existingSuccessor = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $cxc->cliente_idcliente)
            ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
            ->where('descripcion', 'like', $successorPrefix . '%')
            ->whereIn('estado', $openStates)
            ->orderByDesc('idcuentasPorCobrar')
            ->get()
            ->first(fn($candidate): bool => preg_match(
                '/(^|[^A-Za-z0-9])SC-' . $singleServiceId . '([^0-9]|$)/',
                (string) ($candidate->descripcion ?? '')
            ) === 1);
        if ($existingSuccessor) {
            if ($successorRegistrationDate !== null) {
                $successorAmount = $montoServicios;
                if (
                    trim((string) ($existingSuccessor->mod_monto ?? '')) === self::MONTHLY_PRORATION_PRICE_MARKER
                    && $cxc->fechaCancelacion
                ) {
                    $service = $servicios->first();
                    $serviceTipoCobro = DB::table('tipocobro')
                        ->where('idtipoCobros', $resolvedTipoCobroId)
                        ->first();
                    $proration = $this->monthlyProrationForNextPeriod(
                        $cxc,
                        $service,
                        Carbon::parse($cxc->fechaCancelacion)->toDateString(),
                        $montoServicios,
                        $serviceTipoCobro
                    );
                    $successorAmount = $proration['monto'] ?? (float) $existingSuccessor->montoOriginal;
                }
                $this->updateRenewalChargeAmount(
                    (int) $existingSuccessor->idcuentasPorCobrar,
                    $successorAmount
                );
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $existingSuccessor->idcuentasPorCobrar)
                    ->whereNull('fechaRegistro')
                    ->update([
                        'fechaRegistro' => $successorRegistrationDate,
                        'tipoCobro_idtipoCobros' => $resolvedTipoCobroId ?: ($cxc->tipoCobro_idtipoCobros ?? null),
                    ]);
                if ($isProratedPeriod || isset($proration)) {
                    $this->markMonthlyProrationCharge((int) $existingSuccessor->idcuentasPorCobrar);
                }

                return (int) $existingSuccessor->idcuentasPorCobrar;
            }

            $description = mb_substr(
                $successorPrefix . Carbon::parse($fechaInicio)->format('d/m/Y') . ' a '
                    . Carbon::parse($fechaFin)->format('d/m/Y') . ' SC-' . $singleServiceId,
                0,
                50
            );
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $existingSuccessor->idcuentasPorCobrar)
                ->update([
                    'descripcion' => $description,
                    'fechaCancelacion' => $fechaFin,
                    'tipoCobro_idtipoCobros' => $resolvedTipoCobroId ?? $cxc->tipoCobro_idtipoCobros,
                ]);
            $this->updateRenewalChargeAmount(
                (int) $existingSuccessor->idcuentasPorCobrar,
                $montoServicios
            );
            if ($isProratedPeriod) {
                $this->markMonthlyProrationCharge((int) $existingSuccessor->idcuentasPorCobrar);
            }
            DB::table('serviciocliente')
                ->where('idservicioCliente', $singleServiceId)
                ->update(['fecheVencimiento' => $fechaFin]);
            return (int) $existingSuccessor->idcuentasPorCobrar;
        }

        $nextRange = Carbon::parse($fechaInicio)->format('d/m/Y') . ' a ' . Carbon::parse($fechaFin)->format('d/m/Y');
        $existingPeriod = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $cxc->cliente_idcliente)
            ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
            ->where('descripcion', 'like', '%' . $nextRange . '%')
            ->whereIn('estado', ['1', '2', '3', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'FACTURADO', 'CANCELADO', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito', 'Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención'])
            ->get(['idcuentasPorCobrar', 'descripcion', 'montoOriginal', 'montoActual', 'fechaRegistro', 'estado'])
            ->first(function ($candidate) use ($singleServiceId, $servicios): bool {
                if (preg_match('/SC-([0-9,]+)/', (string) ($candidate->descripcion ?? ''), $match) === 1) {
                    return in_array(
                        $singleServiceId,
                        array_map('intval', explode(',', $match[1])),
                        true
                    );
                }

                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    return DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $candidate->idcuentasPorCobrar)
                        ->where('servicioCliente_idservicioCliente', $singleServiceId)
                        ->exists();
                }

                return abs((float) $candidate->montoOriginal - (float) $servicios->first()->monto) < 0.005;
            });
        if ($existingPeriod) {
            if ($successorRegistrationDate !== null) {
                if (in_array((string) ($existingPeriod->estado ?? ''), ['3', 'CANCELADO'], true)) {
                    return null;
                }
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $existingPeriod->idcuentasPorCobrar)
                    ->whereNull('fechaRegistro')
                    ->update(['fechaRegistro' => $successorRegistrationDate]);

                return (int) $existingPeriod->idcuentasPorCobrar;
            }

            if (in_array((string) ($existingPeriod->estado ?? ''), $openStates, true)) {
                $this->updateRenewalChargeAmount(
                    (int) $existingPeriod->idcuentasPorCobrar,
                    $montoServicios
                );
            }
            if ($isProratedPeriod) {
                $this->markMonthlyProrationCharge((int) $existingPeriod->idcuentasPorCobrar);
            }
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $existingPeriod->idcuentasPorCobrar)
                ->update(['tipoCobro_idtipoCobros' => $resolvedTipoCobroId ?? $cxc->tipoCobro_idtipoCobros]);
            DB::table('serviciocliente')
                ->whereIn('idservicioCliente', $servicios->pluck('idservicioCliente')->all())
                ->update(['fecheVencimiento' => $fechaFin]);

            return (int) $existingPeriod;
        }

        if ($nextPeriodEndOverride) {
            $successorPrefix = 'REN-CXC-' . $cxc->idcuentasPorCobrar . ' P ';
            $existingSuccessor = DB::table('cuentasporcobrar')
                ->where('cliente_idcliente', $cxc->cliente_idcliente)
                ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
                ->where('descripcion', 'like', $successorPrefix . '%')
                ->whereIn('estado', [
                    '1',
                    '2',
                    '4',
                    'NUEVO',
                    'PagoCredito',
                    'PENDIENTE',
                    'FACTURADO',
                    'VENCIDO',
                    'Pendiente Pago parcial',
                    'Pendiente a credito',
                    'Pendiente Autodetracción',
                    'Pendiente Autoretención',
                    'Pendiente a Detracción',
                    'Pendiente a Retención',
                ])
                ->orderByDesc('idcuentasPorCobrar')
                ->first();
            if ($existingSuccessor) {
                $marker = 'REN-CXC-' . $cxc->idcuentasPorCobrar;
                $description = mb_substr(
                    $marker . ' P ' . Carbon::parse($fechaInicio)->format('d/m/Y') . ' a ' . Carbon::parse($fechaFin)->format('d/m/Y') . ' ' . $serviceMarker,
                    0,
                    50
                );
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $existingSuccessor->idcuentasPorCobrar)
                    ->update([
                        'descripcion' => $description,
                        'fechaCancelacion' => $fechaFin,
                        'tipoCobro_idtipoCobros' => $resolvedTipoCobroId ?? $cxc->tipoCobro_idtipoCobros,
                    ]);
                $this->updateRenewalChargeAmount(
                    (int) $existingSuccessor->idcuentasPorCobrar,
                    $montoServicios
                );
                if ($isProratedPeriod) {
                    $this->markMonthlyProrationCharge((int) $existingSuccessor->idcuentasPorCobrar);
                }
                DB::table('serviciocliente')
                    ->whereIn('idservicioCliente', $servicios->pluck('idservicioCliente')->all())
                    ->update(['fecheVencimiento' => $fechaFin]);

                return (int) $existingSuccessor->idcuentasPorCobrar;
            }
        }

        $marker = 'REN-CXC-' . $cxc->idcuentasPorCobrar;
        $descripcion = mb_substr(
            $marker . ' P ' . Carbon::parse($fechaInicio)->format('d/m/Y') . ' a ' . Carbon::parse($fechaFin)->format('d/m/Y') . ' ' . $serviceMarker,
            0,
            50
        );

        $nextCxcId = $this->crearCobroDesdeServicio([
            'cliente_idcliente' => $cxc->cliente_idcliente,
            'montoServicioBase' => $montoServicios,
            'moneda_idmoneda' => $cxc->moneda_idmoneda,
            'tipoCobro_idtipoCobros' => $resolvedTipoCobroId ?? $cxc->tipoCobro_idtipoCobros,
            'descripcion' => $descripcion,
            'vehiculo_placa' => $servicios->first()->vehiculo_placa ?? '',
            'idservicioCliente' => $servicios->first()->idservicioCliente ?? null,
            'fechaInicio' => $fechaInicio,
            'fecheVencimiento' => $fechaFin,
            'docReferencia' => null,
        ]);
        if ($isProratedPeriod) {
            $this->markMonthlyProrationCharge($nextCxcId);
        }
        if ($successorRegistrationDate !== null) {
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $nextCxcId)
                ->whereNull('fechaRegistro')
                ->update(['fechaRegistro' => $successorRegistrationDate]);
        }

        DB::table('serviciocliente')
            ->whereIn('idservicioCliente', $servicios->pluck('idservicioCliente')->all())
            ->update(['fecheVencimiento' => $fechaFin]);

        return $nextCxcId;
    }

    private function refreshExistingSuccessorsAfterPayment(
        object $sourceCxc,
        Collection $services,
        ?int $tipoCobroId,
        string $paymentDate
    ): ?int {
        $sourcePeriod = $this->periodFromDescription((string) ($sourceCxc->descripcion ?? ''));
        $sourcePeriodEnd = $sourceCxc->fechaCancelacion ?? ($sourcePeriod[1] ?? null);
        if (!$sourcePeriodEnd) {
            return null;
        }

        $openStates = [
            '1',
            '2',
            '4',
            'NUEVO',
            'PagoCredito',
            'Pendiente cuota crédito',
            'PENDIENTE',
            'FACTURADO',
            'VENCIDO',
            'Pendiente Pago parcial',
            'Pendiente a credito',
            'Pendiente Autodetracción',
            'Pendiente Autoretención',
            'Pendiente a Detracción',
            'Pendiente a Retención',
        ];
        $successorPrefix = 'REN-CXC-' . (int) $sourceCxc->idcuentasPorCobrar . ' P ';
        $successors = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $sourceCxc->cliente_idcliente)
            ->where('moneda_idmoneda', $sourceCxc->moneda_idmoneda)
            ->where('descripcion', 'like', $successorPrefix . '%')
            ->whereIn('estado', $openStates)
            ->orderBy('idcuentasPorCobrar')
            ->get();
        $existingSuccessorIds = [];
        $missingServices = collect();

        foreach ($services as $service) {
            $serviceId = (int) $service->idservicioCliente;
            $successor = $successors->first(fn($candidate): bool => $this->descriptionContainsServiceId(
                (string) ($candidate->descripcion ?? ''),
                $serviceId
            ));
            if (!$successor) {
                $missingServices->push($service);
                continue;
            }

            $existingSuccessorIds[] = (int) $successor->idcuentasPorCobrar;
        }

        if ($existingSuccessorIds === []) {
            return null;
        }
        $uniqueSuccessorIds = array_values(array_unique($existingSuccessorIds));
        if (count($uniqueSuccessorIds) < count($existingSuccessorIds)) {
            $existingGroupSuccessor = $successors->firstWhere(
                'idcuentasPorCobrar',
                $uniqueSuccessorIds[0]
            );
            if (!$existingGroupSuccessor || empty($existingGroupSuccessor->fechaRegistro)) {
                return null;
            }
        }
        DB::table('cuentasporcobrar')
            ->whereIn('idcuentasPorCobrar', $uniqueSuccessorIds)
            ->whereNull('fechaRegistro')
            ->update(['fechaRegistro' => $paymentDate]);

        if ($missingServices->isNotEmpty()) {
            $missingStart = Carbon::parse($sourcePeriodEnd)->toDateString();

            return $this->renovarServiciosIndividuales(
                $sourceCxc,
                $missingServices,
                $missingStart,
                $missingStart,
                $tipoCobroId,
                null,
                false,
                $paymentDate,
                null
            ) ?? $existingSuccessorIds[0];
        }

        return $existingSuccessorIds[0];
    }

    private function renovarServiciosIndividuales(
        object $cxc,
        object $servicios,
        string $fechaInicio,
        string $fechaFin,
        ?int $tipoCobroId,
        ?string $periodEndOverride,
        bool $preserveServiceEnd,
        ?string $successorRegistrationDate,
        ?string $nextPeriodEndOverride
    ): ?int {
        $serviceTotal = round((float) $servicios->sum('monto'), 2);
        $openStates = ['1', '2', '4', 'NUEVO', 'PagoCredito', 'Pendiente cuota crédito', 'PENDIENTE', 'FACTURADO', 'VENCIDO', 'Pendiente Pago parcial', 'Pendiente a credito'];
        $periodCharges = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $cxc->cliente_idcliente)
            ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
            ->whereIn('estado', $openStates)
            ->orderBy('idcuentasPorCobrar')
            ->get();
        $successorPrefix = 'REN-CXC-' . (int) $cxc->idcuentasPorCobrar . ' P ';
        if ($successorRegistrationDate !== null) {
            $existingSuccessorIds = [];
            foreach ($servicios as $servicio) {
                $serviceId = (int) $servicio->idservicioCliente;
                $existingSuccessor = $periodCharges->first(fn($charge): bool =>
                    str_starts_with((string) ($charge->descripcion ?? ''), $successorPrefix)
                    && $this->descriptionContainsServiceId(
                        (string) ($charge->descripcion ?? ''),
                        $serviceId
                    )
                );
                if (!$existingSuccessor) {
                    $existingSuccessorIds = [];
                    break;
                }

                $existingSuccessorIds[] = (int) $existingSuccessor->idcuentasPorCobrar;
            }

            if (
                count($existingSuccessorIds) === $servicios->count()
                && count(array_unique($existingSuccessorIds)) === count($existingSuccessorIds)
            ) {
                DB::table('cuentasporcobrar')
                    ->whereIn('idcuentasPorCobrar', $existingSuccessorIds)
                    ->whereNull('fechaRegistro')
                    ->update(['fechaRegistro' => $successorRegistrationDate]);

                return $existingSuccessorIds[0] ?? null;
            }
        }
        $periodEndByService = [];
        $periodStartByService = [];
        $tipoCobroByService = [];
        $amountByService = [];
        $isProratedByService = [];
        $hasDistinctServiceEnds = $servicios
            ->pluck('fecheVencimiento')
            ->filter()
            ->map(fn($date): string => Carbon::parse($date)->toDateString())
            ->unique()
            ->count() > 1;
        $preserveIndividualPeriods = $hasDistinctServiceEnds && $nextPeriodEndOverride !== null;
        $currentPeriod = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
        $sourcePeriodEnd = $cxc->fechaCancelacion ?? ($currentPeriod[1] ?? $fechaFin);
        foreach ($servicios as $servicio) {
            $serviceId = (int) $servicio->idservicioCliente;
            $serviceTipoCobroId = $this->tipoCobroIdDesdeServicio([
                    'servicio_periodo' => $servicio->servicio_periodo ?? null,
                ]);
            if ($serviceTipoCobroId <= 0) {
                $serviceTipoCobroId = (int) ($servicio->tipoCobro_idtipoCobros ?? $tipoCobroId ?? $cxc->tipoCobro_idtipoCobros);
            }
            $serviceTipoCobro = DB::table('tipocobro')->where('idtipoCobros', $serviceTipoCobroId)->first();
            $months = $this->monthsForService(
                $servicio->servicio_periodo ?? null,
                $serviceTipoCobro
            );
            $serviceStart = $periodEndOverride
                ?? (
                    $successorRegistrationDate !== null && $servicios->count() === 1 && !$preserveServiceEnd
                        ? ($sourcePeriodEnd ?? ($servicio->fecheVencimiento ?? $fechaInicio))
                        : ($servicio->fecheVencimiento ?? ($sourcePeriodEnd ?? $fechaInicio))
                );
            $serviceStart = Carbon::parse($serviceStart)->toDateString();
            $serviceEnd = $months !== null
                ? ServicePeriod::addToDate($serviceStart, $months)->format('Y-m-d')
                : (strtoupper(trim((string) ($serviceTipoCobro->recurrencia ?? ''))) === 'D'
                    ? Carbon::parse($serviceStart)->addDays(max(1, (int) ($serviceTipoCobro->tiempo ?? 1)))->format('Y-m-d')
                    : Carbon::parse($serviceStart)->addMonthsNoOverflow(max(1, (int) ($serviceTipoCobro->tiempo ?? 1)))->format('Y-m-d'));
            $serviceEndOverride = $nextPeriodEndOverride;
            if ($serviceEndOverride) {
                $requestedEnd = Carbon::parse($serviceEndOverride)->toDateString();
                if (
                    ($preserveIndividualPeriods && $requestedEnd !== $serviceEnd)
                    || (!$preserveIndividualPeriods && $requestedEnd === $serviceEnd)
                ) {
                    $serviceEndOverride = null;
                }
            }

            $serviceAmount = round((float) $servicio->monto, 2);
            $isProratedByService[$serviceId] = false;
            if (
                $months === 1
                && !$periodEndOverride
                && !$preserveServiceEnd
                && !$serviceEndOverride
                && !$preserveIndividualPeriods
            ) {
                $serviceStartDate = Carbon::parse($serviceStart);
                if ($this->isMonthlyPeriodEnd($serviceStartDate)) {
                    $serviceEnd = $serviceStartDate->copy()->addMonthNoOverflow()->endOfMonth()->format('Y-m-d');
                } else {
                    $proration = $this->monthlyProrationForNextPeriod(
                        $cxc,
                        $servicio,
                        $serviceStart,
                        $serviceAmount,
                        $serviceTipoCobro
                    );
                    if ($proration !== null) {
                        $serviceEnd = $proration['fecha_fin'];
                        $serviceAmount = $proration['monto'];
                        $isProratedByService[$serviceId] = true;
                    }
                }
            }
            $serviceEnd = $this->applyPeriodEndDay($serviceEnd, $serviceEndOverride);
            $periodStartByService[$serviceId] = $serviceStart;
            $periodEndByService[$serviceId] = $serviceEnd;
            $tipoCobroByService[$serviceId] = $serviceTipoCobroId;
            $amountByService[$serviceId] = $serviceAmount;
        }

        $legacyGroup = $periodCharges->first(fn ($charge): bool =>
            abs((float) $charge->montoOriginal - $serviceTotal) < 0.005
            && (float) $charge->montoActual <= (float) $charge->montoOriginal
            && preg_match('/SC-([0-9,]+)/', (string) ($charge->descripcion ?? '')) === 1
            && str_starts_with((string) ($charge->descripcion ?? ''), $successorPrefix)
            && count(array_unique($periodEndByService)) === 1
            && !empty($charge->fechaCancelacion)
            && Carbon::parse($charge->fechaCancelacion)->toDateString() === reset($periodEndByService)
        );
        $legacyBalanceRemaining = round((float) ($legacyGroup->montoActual ?? 0), 2);
        $nextIds = [];

        foreach ($servicios as $index => $servicio) {
            $serviceId = (int) $servicio->idservicioCliente;
            $serviceAmount = $amountByService[$serviceId];
            $serviceBaseAmount = round((float) $servicio->monto, 2);
            $serviceStart = $periodStartByService[$serviceId];
            $serviceEnd = $periodEndByService[$serviceId];
            $serviceTipoCobroId = $tipoCobroByService[$serviceId];
            $serviceDescription = mb_substr(
                'REN-CXC-' . (int) $cxc->idcuentasPorCobrar
                    . ' P ' . Carbon::parse($serviceStart)->format('d/m/Y')
                    . ' a ' . Carbon::parse($serviceEnd)->format('d/m/Y')
                    . ' SC-' . $serviceId,
                0,
                50
            );
            $legacyUnitBalance = $legacyGroup
                ? ($index === $servicios->count() - 1
                    ? $legacyBalanceRemaining
                    : round((float) $legacyGroup->montoActual * $serviceBaseAmount / max($serviceTotal, 0.01), 2))
                : 0.0;
            $unitBalance = $legacyGroup
                ? round(max(0, $serviceAmount - max(0, $serviceBaseAmount - $legacyUnitBalance)), 2)
                : $serviceAmount;
            $legacyBalanceRemaining = round($legacyBalanceRemaining - ($legacyGroup ? $legacyUnitBalance : 0), 2);
            $existingServiceCxc = $this->findCxcForServicePeriod(
                $cxc,
                $serviceId,
                $serviceStart,
                $serviceEnd,
                true
            );
            $successorId = null;

            if ($existingServiceCxc) {
                $successorId = (int) $existingServiceCxc->idcuentasPorCobrar;
                if ($successorRegistrationDate !== null) {
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $successorId)
                        ->whereNull('fechaRegistro')
                        ->update(['fechaRegistro' => $successorRegistrationDate]);
                }
                $nextIds[] = $successorId;
                continue;
            } elseif ($legacyGroup && $index === 0) {
                $successorId = (int) $legacyGroup->idcuentasPorCobrar;
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $successorId)
                    ->update([
                        'descripcion' => $serviceDescription,
                        'montoOriginal' => $serviceAmount,
                        'montoActual' => min($unitBalance, $serviceAmount),
                        'fechaCancelacion' => $serviceEnd,
                        'tipoCobro_idtipoCobros' => $serviceTipoCobroId,
                    ]);
            } else {
                $successorId = $this->crearCobroDesdeServicio([
                    'cliente_idcliente' => $cxc->cliente_idcliente,
                    'montoServicioBase' => $serviceAmount,
                    'moneda_idmoneda' => $cxc->moneda_idmoneda,
                    'tipoCobro_idtipoCobros' => $serviceTipoCobroId,
                    'descripcion' => $serviceDescription,
                    'vehiculo_placa' => $servicio->vehiculo_placa ?? '',
                    'idservicioCliente' => $serviceId,
                    'fechaInicio' => $serviceStart,
                    'fecheVencimiento' => $serviceEnd,
                    'docReferencia' => $legacyGroup->docReferencia ?? null,
                ]);
            }
            if ($successorId > 0 && $isProratedByService[$serviceId]) {
                $this->markMonthlyProrationCharge($successorId);
            }

            if ($successorId > 0) {
                if ($legacyGroup && !($index === 0 && (int) $successorId === (int) $legacyGroup->idcuentasPorCobrar)) {
                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $successorId)
                        ->update([
                            'montoOriginal' => $serviceAmount,
                            'montoActual' => $unitBalance,
                            'estado' => $legacyGroup->estado,
                            'docReferencia' => $legacyGroup->docReferencia,
                            'tipoCobro_idtipoCobros' => $serviceTipoCobroId,
                        ]);
                }
                $nextIds[] = $successorId;
                $registrationDate = $successorRegistrationDate ?? ($legacyGroup->fechaRegistro ?? null);
                if ($registrationDate !== null) {
                    $registrationQuery = DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $successorId)
                        ->whereNull('fechaRegistro');
                    $registrationQuery->update(['fechaRegistro' => $registrationDate]);
                }
                if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
                    if (
                        $legacyGroup
                        && $index === 0
                        && (int) $successorId === (int) $legacyGroup->idcuentasPorCobrar
                    ) {
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $successorId)
                            ->where('servicioCliente_idservicioCliente', '!=', $serviceId)
                            ->delete();
                        DB::table(self::CXC_SERVICE_LINK_TABLE)
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $successorId)
                            ->where('servicioCliente_idservicioCliente', $serviceId)
                            ->update(['montoServicio' => $serviceAmount]);
                    }
                    DB::table(self::CXC_SERVICE_LINK_TABLE)->insertOrIgnore([
                        'cuentasPorCobrar_idcuentasPorCobrar' => $successorId,
                        'servicioCliente_idservicioCliente' => $serviceId,
                        'montoServicio' => $serviceAmount,
                    ]);
                }
            }
        }

        foreach ($servicios as $servicio) {
            $serviceId = (int) $servicio->idservicioCliente;
            DB::table('serviciocliente')
                ->where('idservicioCliente', $serviceId)
                ->update(['fecheVencimiento' => $periodEndByService[$serviceId]]);
        }

        return $nextIds[0] ?? null;
    }

    private function findCxcForServicePeriod(
        object $cxc,
        int $serviceId,
        string $periodStart,
        string $periodEnd,
        bool $requireIndividualService = false
    ): ?object {
        $formattedEnd = Carbon::parse($periodEnd)->format('d/m/Y');
        $candidates = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $cxc->cliente_idcliente)
            ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
            ->where(function ($query) use ($periodEnd, $formattedEnd): void {
                $query->whereDate('fechaCancelacion', $periodEnd)
                    ->orWhere('descripcion', 'like', '%' . $formattedEnd . '%');
            })
            ->orderBy('idcuentasPorCobrar')
            ->get();

        foreach ($candidates as $candidate) {
            $description = (string) ($candidate->descripcion ?? '');
            $hasExplicitServiceMarker = preg_match('/SC-([0-9,]+)/', $description, $matches) === 1;
            $hasServiceMarker = $this->descriptionContainsServiceId($description, $serviceId);
            if ($requireIndividualService && $hasExplicitServiceMarker) {
                $serviceIds = array_map('intval', explode(',', $matches[1]));
                if (count($serviceIds) !== 1 || $serviceIds[0] !== $serviceId) {
                    continue;
                }
            }
            if (
                !$hasServiceMarker
                && Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            ) {
                $serviceLinks = DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $candidate->idcuentasPorCobrar)
                    ->where('servicioCliente_idservicioCliente', $serviceId);
                $hasServiceMarker = $serviceLinks->exists();
                if (
                    $requireIndividualService
                    && $hasServiceMarker
                    && DB::table(self::CXC_SERVICE_LINK_TABLE)
                        ->where('cuentasPorCobrar_idcuentasPorCobrar', $candidate->idcuentasPorCobrar)
                        ->count() !== 1
                ) {
                    continue;
                }
            }
            if (!$hasServiceMarker) {
                continue;
            }

            $candidatePeriod = $this->periodFromDescription((string) ($candidate->descripcion ?? ''));
            $candidateEnd = $candidate->fechaCancelacion
                ? Carbon::parse($candidate->fechaCancelacion)->toDateString()
                : ($candidatePeriod[1] ?? null);
            $candidateStart = $candidatePeriod[0] ?? null;
            if (
                $candidateEnd === $periodEnd
                && ($candidateStart === null || $candidateStart === $periodStart)
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function monthlyProrationForNextPeriod(
        object $cxc,
        object $service,
        string $currentPeriodEnd,
        float $serviceAmount,
        ?object $serviceTipoCobro
    ): ?array {
        if (in_array(mb_strtoupper(trim((string) ($cxc->estado ?? '')), 'UTF-8'), [
            '3',
            'CANCELADO',
            'CANCELADO DETRACCIÓN',
        ], true)) {
            return null;
        }

        if (
            $this->monthsForService($service->servicio_periodo ?? null, $serviceTipoCobro) !== 1
            || !$this->isInitialServiceCharge($cxc)
        ) {
            return null;
        }

        $periodEnd = Carbon::parse($currentPeriodEnd);
        if ($this->isMonthlyPeriodEnd($periodEnd)) {
            return null;
        }

        $daysToMonthEnd = (int) $periodEnd->diffInDays($periodEnd->copy()->endOfMonth());
        $proration = round(($serviceAmount / 30) * $daysToMonthEnd, 2);
        $deferToFollowingMonth = $proration <= 5;

        return [
            'monto' => $deferToFollowingMonth
                ? round($serviceAmount + $proration, 2)
                : $proration,
            'fecha_fin' => $periodEnd->copy()
                ->addMonthsNoOverflow($deferToFollowingMonth ? 2 : 1)
                ->endOfMonth()
                ->toDateString(),
        ];
    }

    private function isMonthlyPeriodEnd(Carbon $date): bool
    {
        return $date->day >= 30 || $date->isLastOfMonth();
    }

    private function monthsForService(mixed $servicePeriod, ?object $serviceTipoCobro): ?int
    {
        $months = ServicePeriod::months($servicePeriod);
        if ($months !== null) {
            return $months;
        }

        if (strtoupper(trim((string) ($serviceTipoCobro->recurrencia ?? ''))) !== 'M') {
            return null;
        }

        $months = (int) ($serviceTipoCobro->tiempo ?? 0);

        return $months > 0 ? $months : null;
    }

    private function isInitialServiceCharge(object $cxc): bool
    {
        if (preg_match('/^REN-CXC-(\d+)\s+P\b/i', trim((string) ($cxc->descripcion ?? '')), $matches) !== 1) {
            return true;
        }

        return (int) $matches[1] === 0;
    }

    private function descriptionContainsServiceId(string $description, int $serviceId): bool
    {
        if (preg_match('/SC-([0-9,]+)/', $description, $matches) !== 1) {
            return false;
        }

        return in_array($serviceId, array_map('intval', explode(',', $matches[1])), true);
    }

    private function updateRenewalChargeAmount(int $cxcId, float $newAmount): void
    {
        $charge = DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $cxcId)
            ->first(['montoOriginal', 'montoActual']);
        if (!$charge) {
            throw new \RuntimeException('No se encontró el CxC de renovación que se debe actualizar.');
        }

        $previouslyPaid = max(0, round((float) $charge->montoOriginal - (float) $charge->montoActual, 2));
        DB::table('cuentasporcobrar')
            ->where('idcuentasPorCobrar', $cxcId)
            ->update([
                'montoOriginal' => round($newAmount, 2),
                'montoActual' => round(max(0, $newAmount - $previouslyPaid), 2),
            ]);
    }

    private function markMonthlyProrationCharge(int $cxcId): void
    {
        if (Schema::hasColumn('cuentasporcobrar', 'mod_monto')) {
            DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $cxcId)
                ->update(['mod_monto' => self::MONTHLY_PRORATION_PRICE_MARKER]);
        }
    }

    private function applyPeriodEndDay(string $periodEnd, ?string $requestedPeriodEnd): string
    {
        $periodEndDate = Carbon::parse($periodEnd);
        if (!$requestedPeriodEnd) {
            return $periodEndDate->toDateString();
        }

        $requestedDay = Carbon::parse($requestedPeriodEnd)->day;

        return $periodEndDate->day(min($requestedDay, $periodEndDate->daysInMonth))->toDateString();
    }

    private function cancelarCxcsCubiertasPorAdelanto(object $currentCxc, array $serviceIds, string $periodEnd, string $advanceEnd): void
    {
        $tipoCobro = DB::table('tipocobro')->where('idtipoCobros', $currentCxc->tipoCobro_idtipoCobros)->first();
        $intervalMonths = max(1, (int) ($tipoCobro->tiempo ?? 1));
        $coveredEndDates = [];
        $periodCursor = Carbon::parse($periodEnd)->startOfDay();
        $advanceEndDate = Carbon::parse($advanceEnd)->startOfDay();
        while ($periodCursor->lt($advanceEndDate)) {
            $periodCursor = $periodCursor->copy()->addMonthsNoOverflow($intervalMonths);
            if (!$periodCursor->gt($advanceEndDate)) {
                $coveredEndDates[] = $periodCursor->toDateString();
            }
        }

        $candidates = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $currentCxc->cliente_idcliente)
            ->where('moneda_idmoneda', $currentCxc->moneda_idmoneda)
            ->where('tipoCobro_idtipoCobros', $currentCxc->tipoCobro_idtipoCobros)
            ->where('idcuentasPorCobrar', '!=', $currentCxc->idcuentasPorCobrar)
            ->whereIn('estado', [
                '1',
                '2',
                '4',
                'NUEVO',
                'PagoCredito',
                'Pendiente cuota crédito',
                'PENDIENTE',
                'FACTURADO',
                'VENCIDO',
                'Pendiente Pago parcial',
                'Pendiente a credito',
                'Pendiente Autodetracción',
                'Pendiente Autoretención',
                'Pendiente a Detracción',
                'Pendiente a Retención',
            ])
            ->get(['idcuentasPorCobrar', 'descripcion', 'fechaCancelacion']);

        $currentEnd = Carbon::parse($periodEnd)->startOfDay();
        foreach ($candidates as $candidate) {
            $hasServiceMarker = preg_match('/SC-([0-9,]+)/', (string) $candidate->descripcion, $match) === 1;
            if ($hasServiceMarker) {
                $candidateServiceIds = array_map('intval', explode(',', $match[1]));
                if (array_intersect($serviceIds, $candidateServiceIds) === []) {
                    continue;
                }
            }
            $period = $this->periodFromDescription((string) $candidate->descripcion);
            if ($period) {
                $start = Carbon::parse($period[0])->startOfDay();
                $end = Carbon::parse($period[1])->startOfDay();
                $isCovered = !$start->lt($currentEnd) && !$end->gt($advanceEndDate);
            } else {
                $candidateEnd = $candidate->fechaCancelacion
                    ? Carbon::parse($candidate->fechaCancelacion)->toDateString()
                    : '';
                $isCovered = !$hasServiceMarker && in_array($candidateEnd, $coveredEndDates, true);
            }
            if ($isCovered) {
                DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $candidate->idcuentasPorCobrar)
                    ->update(['estado' => 'CANCELADO', 'montoActual' => 0]);
            }
        }
    }

    public function recuperarPeriodosDesdeCxcCanceladas(
        Carbon $periodoReferencia,
        bool $execute = false,
        ?int $serviceId = null
    ): array {
        $summary = [
            'reviewed' => 0,
            'eligible' => 0,
            'existing' => 0,
            'ambiguous' => 0,
            'skipped' => 0,
            'to_create' => 0,
            'created' => 0,
            'candidates' => [],
            'created_cxc_ids' => [],
            'ambiguous_service_ids' => [],
        ];
        $referenceStart = $periodoReferencia->copy()->startOfMonth();
        $referenceEnd = $periodoReferencia->copy()->endOfMonth();
        $servicesQuery = DB::table('serviciocliente as sc')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
            ->whereRaw('LOWER(TRIM(COALESCE(sc.estado, ""))) = ?', ['activo'])
            ->whereNotNull('sc.fechaInicio')
            ->whereNotNull('sc.fecheVencimiento')
            ->select('sc.*', 'a.periodo as servicio_periodo')
            ->orderBy('sc.idservicioCliente');
        $scheduledServiceIds = $this->scheduledDeactivationHistories()
            ->pluck('servicioCliente_idservicioCliente')
            ->map(fn($id): int => (int) $id)
            ->all();
        if ($scheduledServiceIds !== []) {
            $servicesQuery->whereNotIn('sc.idservicioCliente', $scheduledServiceIds);
        }
        if ($serviceId !== null) {
            $servicesQuery->where('sc.idservicioCliente', $serviceId);
        }

        $plans = [];
        foreach ($servicesQuery->get() as $service) {
            $summary['reviewed']++;
            $sourceQuery = DB::table('cuentasporcobrar')
                ->where('cliente_idcliente', $service->cliente_idcliente)
                ->where('moneda_idmoneda', $service->moneda_idmoneda)
                ->where('descripcion', 'not like', 'CCXC:%')
                ->where(function ($query) use ($referenceStart, $referenceEnd, $service): void {
                    $query->whereBetween('fechaCancelacion', [
                        $referenceStart->toDateString(),
                        $referenceEnd->toDateString(),
                    ])->orWhere('descripcion', 'like', '%SC-' . $service->idservicioCliente . '%');
                })
                ->orderByDesc('idcuentasPorCobrar')
                ->get();
            $matchingSources = $sourceQuery->filter(function ($charge) use (
                $service,
                $referenceStart,
                $referenceEnd
            ): bool {
                $state = Str::upper(Str::ascii(trim((string) ($charge->estado ?? ''))));
                if (!in_array($state, ['3', 'CANCELADO'], true) || !$this->cxcContainsServiceId(
                    $charge,
                    (int) $service->idservicioCliente
                )) {
                    return false;
                }

                $period = $this->periodFromDescription((string) ($charge->descripcion ?? ''));
                $periodEnd = $charge->fechaCancelacion ?? ($period[1] ?? null);
                if (!$periodEnd) {
                    return false;
                }
                $periodEnd = Carbon::parse($periodEnd)->startOfDay();
                $serviceEnd = Carbon::parse($service->fecheVencimiento)->startOfDay();

                return $periodEnd->betweenIncluded($referenceStart, $referenceEnd)
                    && $serviceEnd->format('Y-m') === $referenceStart->format('Y-m');
            })->values();

            if ($matchingSources->isEmpty()) {
                continue;
            }
            if ($matchingSources->count() !== 1) {
                $summary['ambiguous']++;
                $summary['ambiguous_service_ids'][] = (int) $service->idservicioCliente;
                continue;
            }

            $source = $matchingSources->first();
            $summary['eligible']++;
            $nextEnd = $this->nextPeriodEndForService($source, $service);
            $sourcePeriod = $this->periodFromDescription((string) ($source->descripcion ?? ''));
            $sourceEnd = $source->fechaCancelacion ?? ($sourcePeriod[1] ?? $service->fecheVencimiento);
            $serviceEnd = Carbon::parse($service->fecheVencimiento)->toDateString();
            $existing = $this->findExistingNextPeriodForService(
                $source,
                (int) $service->idservicioCliente,
                $nextEnd,
                $serviceEnd
            );
            $candidate = [
                'service_id' => (int) $service->idservicioCliente,
                'source_cxc_id' => (int) $source->idcuentasPorCobrar,
                'source_end' => Carbon::parse($sourceEnd)->toDateString(),
                'service_end' => $serviceEnd,
                'next_end' => $nextEnd,
                'status' => $existing === null ? 'missing' : 'exists',
                'existing_cxc_id' => $existing,
            ];
            $summary['candidates'][] = $candidate;
            if ($existing !== null) {
                $summary['existing']++;
                continue;
            }

            $summary['to_create']++;
            $plans[] = [
                'service_id' => (int) $service->idservicioCliente,
                'source_cxc_id' => (int) $source->idcuentasPorCobrar,
            ];
        }

        if (!$execute) {
            return $summary;
        }

        foreach ($plans as $plan) {
            $createdId = DB::transaction(function () use ($plan, $referenceStart, $referenceEnd): array {
                $service = DB::table('serviciocliente')
                    ->where('idservicioCliente', $plan['service_id'])
                    ->lockForUpdate()
                    ->first();
                $source = DB::table('cuentasporcobrar')
                    ->where('idcuentasPorCobrar', $plan['source_cxc_id'])
                    ->lockForUpdate()
                    ->first();

                if (
                    !$service
                    || strtolower(trim((string) $service->estado)) !== 'activo'
                    || empty($service->fechaInicio)
                    || empty($service->fecheVencimiento)
                    || !$source
                    || !in_array(
                        Str::upper(Str::ascii(trim((string) $source->estado))),
                        ['3', 'CANCELADO'],
                        true
                    )
                ) {
                    return ['status' => 'skipped'];
                }
                $service->servicio_periodo = $service->almacen_idalmacen
                    ? DB::table('almacen')
                        ->where('idalmacen', $service->almacen_idalmacen)
                        ->value('periodo')
                    : null;

                $sourcePeriod = $this->periodFromDescription((string) ($source->descripcion ?? ''));
                $sourceEnd = $source->fechaCancelacion ?? ($sourcePeriod[1] ?? null);
                if (
                    !$sourceEnd
                    || !Carbon::parse($sourceEnd)->betweenIncluded($referenceStart, $referenceEnd)
                    || Carbon::parse($service->fecheVencimiento)->format('Y-m')
                        !== $referenceStart->format('Y-m')
                    || !$this->cxcContainsServiceId($source, (int) $service->idservicioCliente)
                ) {
                    return ['status' => 'skipped'];
                }

                $currentScheduledIds = $this->scheduledDeactivationHistories()
                    ->pluck('servicioCliente_idservicioCliente')
                    ->map(fn($id): int => (int) $id)
                    ->all();
                if (in_array((int) $service->idservicioCliente, $currentScheduledIds, true)) {
                    return ['status' => 'skipped'];
                }

                $nextEnd = $this->nextPeriodEndForService($source, $service);
                $serviceEnd = Carbon::parse($service->fecheVencimiento)->toDateString();
                $existing = $this->findExistingNextPeriodForService(
                    $source,
                    (int) $service->idservicioCliente,
                    $nextEnd,
                    $serviceEnd
                );
                if ($existing !== null) {
                    return ['status' => 'exists', 'id' => $existing];
                }

                $periodStartOverride = $serviceEnd === Carbon::parse($sourceEnd)->toDateString()
                    ? null
                    : $serviceEnd;
                $createdId = $this->renovarServicioVinculado(
                    $source,
                    0,
                    Carbon::parse($sourceEnd),
                    [(int) $service->idservicioCliente],
                    (int) ($source->tipoCobro_idtipoCobros ?? 0),
                    $periodStartOverride
                );
                return $createdId === null
                    ? ['status' => 'skipped']
                    : ['status' => 'created', 'id' => $createdId];
            });

            $candidateIndex = collect($summary['candidates'])->search(
                fn(array $candidate): bool => $candidate['service_id'] === $plan['service_id']
                    && $candidate['source_cxc_id'] === $plan['source_cxc_id']
            );
            if ($createdId['status'] === 'created') {
                $summary['created']++;
                $summary['created_cxc_ids'][] = $createdId['id'];
                if ($candidateIndex !== false) {
                    $summary['candidates'][$candidateIndex]['status'] = 'created';
                    $summary['candidates'][$candidateIndex]['created_cxc_id'] = $createdId['id'];
                }
            } elseif ($createdId['status'] === 'exists') {
                $summary['existing']++;
                if ($candidateIndex !== false) {
                    $summary['candidates'][$candidateIndex]['status'] = 'exists';
                    $summary['candidates'][$candidateIndex]['existing_cxc_id'] = $createdId['id'];
                }
            } else {
                $summary['skipped']++;
                if ($candidateIndex !== false) {
                    $summary['candidates'][$candidateIndex]['status'] = 'skipped';
                }
            }
        }

        return $summary;
    }

    private function cxcContainsServiceId(object $cxc, int $serviceId): bool
    {
        if ($this->descriptionContainsServiceId((string) ($cxc->descripcion ?? ''), $serviceId)) {
            return true;
        }

        return Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)
            && DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                ->where('servicioCliente_idservicioCliente', $serviceId)
                ->exists();
    }

    private function nextPeriodEndForService(object $source, object $service): string
    {
        $sourcePeriod = $this->periodFromDescription((string) ($source->descripcion ?? ''));
        $sourceEnd = $source->fechaCancelacion ?? ($sourcePeriod[1] ?? $service->fecheVencimiento);
        $start = Carbon::parse($service->fecheVencimiento ?? $sourceEnd);
        $tipoCobroId = $this->tipoCobroIdDesdeServicio([
            'servicio_periodo' => $service->servicio_periodo ?? null,
        ]) ?: (int) ($service->tipoCobro_idtipoCobros ?? 0);
        $tipoCobro = $tipoCobroId > 0
            ? DB::table('tipocobro')->where('idtipoCobros', $tipoCobroId)->first()
            : null;
        $months = $this->monthsForService($service->servicio_periodo ?? null, $tipoCobro);

        if ($months !== null) {
            $end = ServicePeriod::addToDate($start, $months);
            if ($months === 1) {
                if ($this->isMonthlyPeriodEnd($start)) {
                    $end = $start->copy()->addMonthNoOverflow()->endOfMonth();
                } else {
                    $proration = $this->monthlyProrationForNextPeriod(
                        $source,
                        $service,
                        $start->toDateString(),
                        (float) ($service->monto ?? 0),
                        $tipoCobro
                    );
                    if ($proration !== null) {
                        $end = Carbon::parse($proration['fecha_fin']);
                    }
                }
            }

            return $end->toDateString();
        }

        if (strtoupper(trim((string) ($tipoCobro->recurrencia ?? ''))) === 'M' && (int) ($tipoCobro->tiempo ?? 0) > 0) {
            return $start->copy()->addMonthsNoOverflow((int) $tipoCobro->tiempo)->toDateString();
        }
        if (strtoupper(trim((string) ($tipoCobro->recurrencia ?? ''))) === 'D' && (int) ($tipoCobro->tiempo ?? 0) > 0) {
            return $start->copy()->addDays((int) $tipoCobro->tiempo)->toDateString();
        }

        return ServicePeriod::addToDate($start, 1)->toDateString();
    }

    private function findExistingNextPeriodForService(
        object $source,
        int $serviceId,
        string $nextEnd,
        string $nextStart
    ): ?int {
        $nextStart = Carbon::parse($nextStart)->toDateString();
        $nextStartFormatted = Carbon::parse($nextStart)->format('d/m/Y');
        $nextEndFormatted = Carbon::parse($nextEnd)->format('d/m/Y');
        $nextMonthStart = Carbon::parse($nextEnd)->startOfMonth()->toDateString();
        $nextMonthEnd = Carbon::parse($nextEnd)->endOfMonth()->toDateString();
        $successorPrefix = 'REN-CXC-' . $source->idcuentasPorCobrar . ' P ';
        $candidates = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $source->cliente_idcliente)
            ->where('moneda_idmoneda', $source->moneda_idmoneda)
            ->where('descripcion', 'not like', 'CCXC:%')
            ->where(function ($query) use (
                $nextMonthStart,
                $nextMonthEnd,
                $nextStartFormatted,
                $nextEndFormatted,
                $successorPrefix
            ): void {
                $query->whereBetween('fechaCancelacion', [$nextMonthStart, $nextMonthEnd])
                    ->orWhere('descripcion', 'like', '%' . $nextStartFormatted . '%')
                    ->orWhere('descripcion', 'like', '%' . $nextEndFormatted . '%')
                    ->orWhere('descripcion', 'like', $successorPrefix . '%');
            })
            ->orderByDesc('idcuentasPorCobrar')
            ->get();

        foreach ($candidates as $candidate) {
            if (
                (int) $candidate->idcuentasPorCobrar === (int) $source->idcuentasPorCobrar
                || !$this->cxcContainsServiceId($candidate, $serviceId)
            ) {
                continue;
            }

            $period = $this->periodFromDescription((string) ($candidate->descripcion ?? ''));
            $candidateEnd = $candidate->fechaCancelacion ?? ($period[1] ?? null);
            $startsAtNextPeriod = isset($period[0]) && $period[0] === $nextStart;
            $endsInNextMonth = $candidateEnd !== null
                && Carbon::parse($candidateEnd)->format('Y-m') === Carbon::parse($nextEnd)->format('Y-m');
            $isSuccessorOfSource = str_starts_with(
                (string) ($candidate->descripcion ?? ''),
                $successorPrefix
            );
            if ($startsAtNextPeriod || $endsInNextMonth || $isSuccessorOfSource) {
                return (int) $candidate->idcuentasPorCobrar;
            }
        }

        return null;
    }

    public function generarPeriodosAutomaticos(
        ?Carbon $hoy = null,
        bool $verificarVencidos = true,
        ?int $clienteId = null
    ): int
    {
        $hoy ??= Carbon::today();
        $generados = 0;
        if ($verificarVencidos) {
            $this->verificarYActualizarVencidos($hoy, $clienteId);
        }
        $serviciosQuery = DB::table('serviciocliente as sc')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
            ->whereRaw('LOWER(COALESCE(sc.estado, "")) = ?', ['activo'])
            ->whereNotNull('sc.fechaInicio')
            ->whereNotNull('sc.fecheVencimiento')
            ->select('sc.*', 'a.periodo as servicio_periodo');
        if ($clienteId !== null) {
            $serviciosQuery->where('sc.cliente_idcliente', $clienteId);
        }
        $scheduledServiceIds = $this->scheduledDeactivationHistories()
            ->pluck('servicioCliente_idservicioCliente')
            ->map(fn($id): int => (int) $id)
            ->all();
        if ($scheduledServiceIds !== []) {
            $serviciosQuery->whereNotIn('sc.idservicioCliente', $scheduledServiceIds);
        }
        $servicios = $serviciosQuery->get()->groupBy('cliente_idcliente');

        foreach ($servicios as $clientServices) {
            foreach ($clientServices->groupBy(fn($service) => implode('|', [
                (string) ($service->moneda_idmoneda ?? ''),
                Carbon::parse($service->fechaInicio)->format('Y-m-d'),
                Carbon::parse($service->fecheVencimiento)->format('Y-m-d'),
                trim((string) ($service->servicio_periodo ?? '')),
            ])) as $serviceGroup) {
                $ids = $serviceGroup->pluck('idservicioCliente')->all();
                $first = $serviceGroup->first();
                $originalRange = Carbon::parse($first->fechaInicio)->format('d/m/Y') . ' a ' . Carbon::parse($first->fecheVencimiento)->format('d/m/Y');
                $latest = DB::table('cuentasporcobrar')
                    ->where('cliente_idcliente', $first->cliente_idcliente)
                    ->where('moneda_idmoneda', $first->moneda_idmoneda)
                    ->where('descripcion', 'not like', 'CCXC:%')
                    ->where(function ($query) use ($ids, $originalRange) {
                        $query->where('descripcion', 'like', '%' . $originalRange . '%');
                        foreach ($ids as $id) {
                            $query->orWhere('descripcion', 'like', '%SC-' . $id . '%');
                        }
                    })
                    ->orderByRaw('CASE WHEN descripcion LIKE ? THEN 0 ELSE 1 END', ['%' . $originalRange . '%'])
                    ->orderByDesc('idcuentasPorCobrar')
                    ->get()
                    ->first(function ($charge) use ($first, $ids, $hoy): bool {
                        $period = $this->periodFromDescription((string) ($charge->descripcion ?? ''));
                        $periodEnd = $charge->fechaCancelacion ?? ($period[1] ?? null);
                        if (
                            !$periodEnd
                            || Carbon::parse($periodEnd)->format('Y-m') !== $hoy->format('Y-m')
                            || !self::shouldGenerateNextPeriod((string) ($charge->estado ?? ''), $periodEnd, $hoy)
                        ) {
                            return false;
                        }

                        $hasMatchingService = preg_match('/SC-([0-9,]+)/', (string) ($charge->descripcion ?? ''), $matches) === 1
                            ? array_intersect($ids, array_map('intval', explode(',', $matches[1]))) !== []
                            : true;

                        return $hasMatchingService
                            && Carbon::parse($periodEnd)->toDateString()
                                === Carbon::parse($first->fecheVencimiento)->toDateString();
                    });

                if (!$latest) {
                    continue;
                }

                $period = $this->periodFromDescription((string) ($latest->descripcion ?? ''));
                $periodEnd = $latest->fechaCancelacion ?? ($period[1] ?? $first->fecheVencimiento);
                if (!self::shouldGenerateNextPeriod((string) ($latest->estado ?? ''), $periodEnd, $hoy)) {
                    continue;
                }

                $nextId = $this->renovarServicioVinculado(
                    $latest,
                    0,
                    Carbon::parse($periodEnd),
                    $ids,
                    (int) ($latest->tipoCobro_idtipoCobros ?? 0)
                );
                if ($nextId && $nextId !== (int) $latest->idcuentasPorCobrar) {
                    $generados++;
                }
            }
        }

        return $generados;
    }

    public function revertirPagoCancelado(
        int|string $idCxc,
        string $usuario,
        string $motivo,
        ?int $expectedServiceId = null
    ): array
    {
        return DB::transaction(function () use ($idCxc, $usuario, $motivo, $expectedServiceId): array {
            $cxc = DB::table('cuentasporcobrar')
                ->where('idcuentasPorCobrar', $idCxc)
                ->lockForUpdate()
                ->first();

            if (!$cxc) {
                throw new \RuntimeException('Cuenta por cobrar no encontrada.');
            }

            if (!in_array((string) $cxc->estado, ['3', 'CANCELADO', 'Cancelado Detracción', 'Pendiente Autodetracción', 'Pendiente Autoretención', 'Pendiente a Detracción', 'Pendiente a Retención'], true)) {
                throw new \RuntimeException('Solo se pueden revertir cuentas canceladas.');
            }

            $cancelledAt = DB::table('detallecxc')
                ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                ->where('estado', '1')
                ->whereNotNull('fechaPago')
                ->max('fechaPago');
            $hasCreditNoteApplications = Schema::hasTable('nota_credito_aplicacion');
            $noteCancelledAt = $hasCreditNoteApplications
                ? DB::table('nota_credito_aplicacion')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                    ->where('estado', '1')
                    ->max('fechaAplicacion')
                : null;
            $cancelledAt = max(array_filter([$cancelledAt, $noteCancelledAt]) ?: [null]);
            if (!$cancelledAt) {
                throw new \RuntimeException('No se encontró una fecha de pago activa para revertir.');
            }
            $cancelledAt = Carbon::parse($cancelledAt);
            if (Carbon::now()->startOfDay()->gt($cancelledAt->copy()->addDays(35)->startOfDay())) {
                throw new \RuntimeException('El plazo de reversión de 7 días ya venció.');
            }

            $paymentDetails = DB::table('detallecxc as dc')
                ->join('bancos as b', 'b.idbancos', '=', 'dc.bancos_idbancos')
                ->where('dc.cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                ->whereNotNull('dc.fechaPago')
                ->where('dc.estado', '1')
                ->where(function ($query): void {
                    $query->whereIn('b.tipoMov', ['I', 'T', 'C'])
                        ->orWhere(function ($autodetraccionQuery): void {
                            $autodetraccionQuery
                                ->where('b.tipoMov', 'S')
                                ->where('b.informacion', 'like', 'Autodetracción%');
                        });
                })
                ->where('b.informacion', 'not like', '[ANULADO]%')
                ->select(['dc.iddetalleCXC', 'dc.formaPago_idformaPago', 'dc.moneda_idmoneda', 'b.idbancos', 'b.monto', 'b.entidadBancaria_identidadBancaria'])
                ->get();

            $noteApplications = $hasCreditNoteApplications
                ? DB::table('nota_credito_aplicacion')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                    ->where('estado', '1')
                    ->get()
                : collect();

            if ($paymentDetails->isEmpty() && $noteApplications->isEmpty()) {
                throw new \RuntimeException('No se encontró un pago activo para revertir.');
            }

            $period = $this->periodFromDescription((string) ($cxc->descripcion ?? ''));
            $periodEnd = $cxc->fechaCancelacion ?? ($period[1] ?? null);
            $currentServiceIds = $this->serviceIdsForReversal($cxc);
            if (
                $expectedServiceId !== null
                && $currentServiceIds !== [$expectedServiceId]
            ) {
                throw new \RuntimeException('Este pago no corresponde únicamente al vehículo seleccionado; no se puede anular como pago individual.');
            }
            $successorRegistrationDatesCleared = $this->clearSuccessorRegistrationDates(
                $cxc,
                $periodEnd,
                $currentServiceIds
            );

            $reason = trim($motivo) !== '' ? trim($motivo) : 'Reversión de pago dentro del plazo permitido';
            foreach ($paymentDetails as $detail) {
                $hasOtherActiveCxcReferences = DB::table('detallecxc')
                    ->where('bancos_idbancos', $detail->idbancos)
                    ->where('estado', '1')
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', '<>', $idCxc)
                    ->exists();
                if (!$hasOtherActiveCxcReferences) {
                    DB::table('bancos')->where('idbancos', $detail->idbancos)->update([
                        'informacion' => mb_substr('[ANULADO] ' . $reason . ' | ' . (string) DB::table('bancos')->where('idbancos', $detail->idbancos)->value('informacion'), 0, 100),
                    ]);
                }

                DB::table('detallecxc')->where('iddetalleCXC', $detail->iddetalleCXC)->update([
                    'estado' => '0',
                ]);

            }
            if ($noteApplications->isNotEmpty()) {
                DB::table('nota_credito_aplicacion')
                    ->whereIn('idnotaCreditoAplicacion', $noteApplications->pluck('idnotaCreditoAplicacion'))
                    ->update(['estado' => '0']);
                foreach ($noteApplications->pluck('nota_credito_idnotacredito')->unique() as $noteId) {
                    $noteAmount = (float) DB::table('nota_credito')->where('idnotacredito', $noteId)->value('monto');
                    $noteUsed = (float) DB::table('nota_credito_aplicacion')
                        ->where('nota_credito_idnotacredito', $noteId)
                        ->where('estado', '1')
                        ->sum('monto');
                    if ($noteAmount > $noteUsed + 0.01) {
                        DB::table('nota_credito')
                            ->where('idnotacredito', $noteId)
                            ->where('estado', 'A')
                            ->update(['estado' => 'E']);
                    }
                }
            }

            $creditDetails = DB::table('detallecxc as dc')
                ->join('bancos as b', 'b.idbancos', '=', 'dc.bancos_idbancos')
                ->where('dc.cuentasPorCobrar_idcuentasPorCobrar', $idCxc)
                ->where('b.tipoMov', 'A')
                ->where('b.informacion', 'not like', '[ANULADO]%')
                ->select(['dc.iddetalleCXC', 'dc.formaPago_idformaPago', 'dc.moneda_idmoneda', 'b.idbancos', 'b.monto', 'b.entidadBancaria_identidadBancaria'])
                ->get();

            foreach ($creditDetails as $credit) {
                DB::table('bancos')->where('idbancos', $credit->idbancos)->update([
                    'informacion' => mb_substr('[ANULADO] ' . $reason . ' | ' . (string) DB::table('bancos')->where('idbancos', $credit->idbancos)->value('informacion'), 0, 100),
                ]);

                DB::table('detallecxc')->where('iddetalleCXC', $credit->iddetalleCXC)->update([
                    'estado' => '0',
                ]);

            }

            $restoredState = $periodEnd && Carbon::parse($periodEnd)->startOfDay()->lt(Carbon::today()) ? '4' : '1';
            DB::table('cuentasporcobrar')->where('idcuentasPorCobrar', $idCxc)->update([
                'montoActual' => $cxc->montoOriginal,
                'estado' => $restoredState,
                'docReferencia' => null,
                'docfactura' => null,
            ]);

            $serviceQuery = DB::table('serviciocliente')
                ->where('cliente_idcliente', $cxc->cliente_idcliente);
            if ($currentServiceIds !== []) {
                $serviceQuery->whereIn('idservicioCliente', $currentServiceIds);
            }
            if ($cxc->docReferencia !== null && trim((string) $cxc->docReferencia) !== '') {
                $serviceQuery->where('docReferencia', $cxc->docReferencia);
            } else {
                $serviceQuery->whereNull('docReferencia');
            }
            $serviceQuery->update(['docReferencia' => null]);

            return [
                'idcuentasPorCobrar' => $idCxc,
                'estado' => $restoredState,
                'montoActual' => (float) $cxc->montoOriginal,
                'cxcSiguientesEliminados' => [],
                'cxcSiguientesFechaRegistroLimpiada' => $successorRegistrationDatesCleared,
            ];
        });
    }

    public function revertirPagoCanceladoGrupo(array $cxcIds, string $usuario, string $motivo): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cxcIds))));
        if ($ids === []) {
            throw new \RuntimeException('Debe seleccionar al menos una cuenta por cobrar para revertir.');
        }

        return DB::transaction(function () use ($ids, $usuario, $motivo): array {
            $cxcs = DB::table('cuentasporcobrar')
                ->whereIn('idcuentasPorCobrar', $ids)
                ->lockForUpdate()
                ->get(['idcuentasPorCobrar', 'cliente_idcliente', 'moneda_idmoneda']);
            if ($cxcs->count() !== count($ids)) {
                throw new \RuntimeException('Una de las cuentas por cobrar del grupo ya no existe.');
            }
            if (
                $cxcs->pluck('cliente_idcliente')->map(fn ($id): string => (string) $id)->unique()->count() !== 1
                || $cxcs->pluck('moneda_idmoneda')->map(fn ($id): int => (int) $id)->unique()->count() !== 1
            ) {
                throw new \RuntimeException('Las cuentas del grupo deben pertenecer al mismo cliente y moneda.');
            }

            $results = [];
            foreach ($ids as $id) {
                $results[] = $this->revertirPagoCancelado($id, $usuario, $motivo);
            }

            return [
                'results' => $results,
                'count' => count($results),
                'estado' => collect($results)->contains(fn (array $result): bool => $result['estado'] === '1')
                    ? '1'
                    : '4',
            ];
        });
    }

    private function serviceIdsForReversal(object $cxc): array
    {
        preg_match('/SC-([0-9,]+)/', (string) ($cxc->descripcion ?? ''), $matches);
        $serviceIds = isset($matches[1])
            ? array_values(array_filter(array_map('intval', explode(',', $matches[1]))))
            : [];

        if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            $serviceIds = array_merge(
                $serviceIds,
                DB::table(self::CXC_SERVICE_LINK_TABLE)
                    ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxc->idcuentasPorCobrar)
                    ->pluck('servicioCliente_idservicioCliente')
                    ->map(fn($id): int => (int) $id)
                    ->all()
            );
        }

        return array_values(array_unique(array_filter($serviceIds)));
    }

    private function clearSuccessorRegistrationDates(object $cxc, ?string $periodEnd, array $currentServiceIds): array
    {
        $successorPrefix = 'REN-CXC-' . $cxc->idcuentasPorCobrar . ' P ';
        $candidates = DB::table('cuentasporcobrar')
            ->where('cliente_idcliente', $cxc->cliente_idcliente)
            ->where('moneda_idmoneda', $cxc->moneda_idmoneda)
            ->where('idcuentasPorCobrar', '!=', $cxc->idcuentasPorCobrar)
            ->orderBy('idcuentasPorCobrar')
            ->lockForUpdate()
            ->get([
                'idcuentasPorCobrar',
                'descripcion',
                'fechaCancelacion',
                'fechaRegistro',
            ]);

        if ($candidates->isEmpty()) {
            return [];
        }

        $candidateIds = $candidates->pluck('idcuentasPorCobrar')->all();
        $serviceIdsBySuccessor = [];
        foreach ($candidates as $candidate) {
            preg_match('/SC-([0-9,]+)/', (string) ($candidate->descripcion ?? ''), $matches);
            $serviceIdsBySuccessor[(int) $candidate->idcuentasPorCobrar] = isset($matches[1])
                ? array_values(array_filter(array_map('intval', explode(',', $matches[1]))))
                : [];
        }

        if (Schema::hasTable(self::CXC_SERVICE_LINK_TABLE)) {
            $linkedServices = DB::table(self::CXC_SERVICE_LINK_TABLE)
                ->whereIn('cuentasPorCobrar_idcuentasPorCobrar', $candidateIds)
                ->get(['cuentasPorCobrar_idcuentasPorCobrar', 'servicioCliente_idservicioCliente']);
            foreach ($linkedServices as $link) {
                $serviceIdsBySuccessor[(int) $link->cuentasPorCobrar_idcuentasPorCobrar][] =
                    (int) $link->servicioCliente_idservicioCliente;
            }
        }

        $periodEndDate = $periodEnd ? Carbon::parse($periodEnd)->toDateString() : null;
        $successors = $candidates->filter(function ($candidate) use (
            $successorPrefix,
            $periodEndDate,
            $currentServiceIds,
            $serviceIdsBySuccessor
        ): bool {
            if (str_starts_with((string) ($candidate->descripcion ?? ''), $successorPrefix)) {
                return true;
            }

            if (!$periodEndDate || $currentServiceIds === []) {
                return false;
            }

            $candidatePeriod = $this->periodFromDescription((string) ($candidate->descripcion ?? ''));
            $candidateServiceIds = $serviceIdsBySuccessor[(int) $candidate->idcuentasPorCobrar] ?? [];

            return ($candidatePeriod[0] ?? null) === $periodEndDate
                && array_intersect($currentServiceIds, $candidateServiceIds) !== [];
        })->values();

        if ($successors->isEmpty()) {
            return [];
        }

        $successorIds = $successors
            ->filter(fn($successor): bool => $successor->fechaRegistro !== null)
            ->pluck('idcuentasPorCobrar')
            ->map(fn($id): int => (int) $id)
            ->all();
        if ($successorIds === []) {
            return [];
        }

        DB::table('cuentasporcobrar')
            ->whereIn('idcuentasPorCobrar', $successorIds)
            ->update(['fechaRegistro' => null]);

        return $successorIds;
    }

    private function periodFromDescription(string $description): array
    {
        if (preg_match('/(\d{2}\/\d{2}\/\d{4})\s+a\s+(\d{2}\/\d{2}\/\d{4})/', $description, $matches)) {
            return [
                Carbon::createFromFormat('d/m/Y', $matches[1])->format('Y-m-d'),
                Carbon::createFromFormat('d/m/Y', $matches[2])->format('Y-m-d'),
            ];
        }

        return [];
    }

    private function descriptionWithUpdatedServicePeriod(string $description, string $newRange, int $serviceId): string
    {
        $serviceMarker = 'SC-' . $serviceId;
        if (preg_match('/\d{2}\/\d{2}\/\d{4}\s+a\s+\d{2}\/\d{2}\/\d{4}/', $description, $matches) !== 1) {
            return 'CXC ' . $newRange . ' ' . $serviceMarker;
        }

        $range = $matches[0];
        $rangePosition = mb_strpos($description, $range, 0, 'UTF-8');
        $prefix = mb_substr($description, 0, $rangePosition, 'UTF-8');
        $suffix = mb_substr($description, $rangePosition + mb_strlen($range, 'UTF-8'), null, 'UTF-8');
        if (preg_match('/(^|[^A-Za-z0-9])' . preg_quote($serviceMarker, '/') . '([^0-9]|$)/', $description) !== 1) {
            $suffix .= ' ' . $serviceMarker;
        }

        $maxPrefixLength = max(0, 50 - mb_strlen($newRange, 'UTF-8') - mb_strlen($suffix, 'UTF-8'));
        return mb_substr($prefix, 0, $maxPrefixLength, 'UTF-8') . $newRange . $suffix;
    }

    private function estadoSegunFechaCorte(?string $fechaFinPeriodo): string
    {
        if (!$fechaFinPeriodo) {
            return '1';
        }

        return Carbon::parse($fechaFinPeriodo)->startOfDay()->lt(Carbon::today()) ? '4' : '1';
    }

    private function serviceDevice(int $serviceId): ?string
    {
        return DB::table('detalle_serviciodispositivo')
            ->where('servicioCliente_idservicioCliente', $serviceId)
            ->orderByDesc('iddetalle_serviciodispositivo')
            ->value('dispositivoCliente_iddispositivoCliente');
    }

    private function servicePhone(int $serviceId): ?string
    {
        $deviceId = $this->serviceDevice($serviceId);
        if (!$deviceId) {
            return null;
        }

        return DB::table('detnumerosdispositivo')
            ->where('dispositivoCliente_iddispositivoCliente', $deviceId)
            ->orderByDesc('fechaAsignacion')
            ->orderByDesc('iddetNumerosDispositivo')
            ->value('numeroTelefonico_numeroTelefonico');
    }

    private function clienteTienePeriodoVencido(string $clienteId): bool
    {
        return DB::table('serviciocliente')
            ->where('cliente_idcliente', $clienteId)
            ->where('estado', 'activo')
            ->whereNotNull('fecheVencimiento')
            ->whereDate('fecheVencimiento', '<', Carbon::today())
            ->exists();
    }

    public function tipoCobroIdDesdeServicio(array $dataServicio): int
    {
        $periodo = $dataServicio['periodo'] ?? $dataServicio['servicio_periodo'] ?? null;

        if ($periodo === null && !empty($dataServicio['almacen_idalmacen'])) {
            $periodo = DB::table('almacen')
                ->where('idalmacen', $dataServicio['almacen_idalmacen'])
                ->value('periodo');
        }

        $meses = ServicePeriod::months($periodo);
        if ($meses === null) {
            return 0;
        }

        return (int) (DB::table('tipocobro')
            ->whereRaw('UPPER(TRIM(recurrencia)) = ?', ['M'])
            ->where('tiempo', $meses)
            ->value('idtipoCobros') ?? 0);
    }

}
