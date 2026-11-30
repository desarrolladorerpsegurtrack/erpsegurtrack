<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TipoCambioService
{
    private const TABLE = 'tipodecambio';
    private const WRITE_LOCK = 'tipodecambio:write';

    public function list(?string $fechaInicio = null, ?string $fechaFin = null, ?string $search = null): Collection
    {
        $query = DB::table(self::TABLE)
            ->select([
                'idtipodecambio',
                'valor',
                'fecha_actualizacion',
                'fecha',
                'estado',
                'tiporegistro',
                'usuario',
            ])
            ->orderByDesc('fecha')
            ->orderByDesc('fecha_actualizacion')
            ->orderByDesc('idtipodecambio');

        if ($fechaInicio !== null) {
            $query->whereDate('fecha', '>=', $fechaInicio);
        }

        if ($fechaFin !== null) {
            $query->whereDate('fecha', '<=', $fechaFin);
        }

        if ($search !== null && $search !== '') {
            $searchDate = null;
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $search) === 1) {
                try {
                    $parsedDate = Carbon::createFromFormat('d/m/Y', $search);
                    if ($parsedDate !== false && $parsedDate->format('d/m/Y') === $search) {
                        $searchDate = $parsedDate->toDateString();
                    }
                } catch (\InvalidArgumentException) {
                    $searchDate = null;
                }
            }

            $query->where(function ($builder) use ($search, $searchDate) {
                $builder->where('usuario', 'like', '%' . $search . '%')
                    ->orWhere('fecha', 'like', '%' . $search . '%')
                    ->orWhere('fecha_actualizacion', 'like', '%' . $search . '%')
                    ->orWhere('tiporegistro', 'like', '%' . $search . '%');

                if (is_numeric($search)) {
                    $builder->orWhere('valor', 'like', '%' . $search . '%');
                }

                if ($searchDate !== null) {
                    $builder->orWhereDate('fecha', $searchDate);
                }
            });
        }

        return $query->get();
    }

    public function hasRecordForDate(string $date): bool
    {
        return DB::table(self::TABLE)->whereDate('fecha', $date)->exists();
    }

    public function activeRateForToday(): ?string
    {
        $rate = DB::table(self::TABLE)
            ->whereDate('fecha', today()->toDateString())
            ->where('estado', '1')
            ->orderByDesc('fecha_actualizacion')
            ->orderByDesc('idtipodecambio')
            ->value('valor');

        return $rate === null ? null : (string) $rate;
    }

    public function createManual(string $date, string $value, string $username): object
    {
        return $this->withWriteLock(function () use ($date, $value, $username): object {
            return DB::transaction(function () use ($date, $value, $username): object {
                if (DB::table(self::TABLE)->whereDate('fecha', $date)->first()) {
                    throw ValidationException::withMessages([
                        'fecha' => 'Ya existe un tipo de cambio para esa fecha. Edita el registro existente.',
                    ]);
                }

                $isToday = $date === today()->toDateString();
                if ($isToday) {
                    DB::table(self::TABLE)->update(['estado' => '0']);
                }

                $id = DB::table(self::TABLE)->insertGetId([
                    'valor' => $value,
                    'fecha_actualizacion' => now()->format('Y-m-d H:i:s'),
                    'fecha' => $date,
                    'estado' => $isToday ? '1' : '0',
                    'tiporegistro' => 'M',
                    'usuario' => $username,
                ]);

                return DB::table(self::TABLE)->where('idtipodecambio', $id)->first();
            });
        });
    }

    public function updateManual(int $id, string $value, string $username): object
    {
        return $this->withWriteLock(function () use ($id, $value, $username): object {
            return DB::transaction(function () use ($id, $value, $username): object {
                $record = DB::table(self::TABLE)
                    ->where('idtipodecambio', $id)
                    ->lockForUpdate()
                    ->first();

                if ($record === null) {
                    throw new NotFoundHttpException('No se encontró el tipo de cambio solicitado.');
                }

                $isToday = (string) $record->fecha === today()->toDateString();
                if ($isToday) {
                    DB::table(self::TABLE)->update(['estado' => '0']);
                }

                DB::table(self::TABLE)
                    ->where('idtipodecambio', $id)
                    ->update([
                        'valor' => $value,
                        'fecha_actualizacion' => now()->format('Y-m-d H:i:s'),
                        'estado' => $isToday ? '1' : '0',
                        'tiporegistro' => 'M',
                        'usuario' => $username,
                    ]);

                return DB::table(self::TABLE)->where('idtipodecambio', $id)->first();
            });
        });
    }

    public function updateFromApi(): string
    {
        $todayRecord = DB::table(self::TABLE)->whereDate('fecha', today()->toDateString())->first();
        if ($todayRecord !== null && mb_strtoupper(trim((string) $todayRecord->tiporegistro)) === 'M') {
            return 'manual';
        }

        $quote = $this->fetchQuote();

        return $this->withWriteLock(function () use ($quote): string {
            return DB::transaction(function () use ($quote): string {
                $record = DB::table(self::TABLE)
                    ->whereDate('fecha', $quote['date'])
                    ->lockForUpdate()
                    ->first();

                if ($record !== null && mb_strtoupper(trim((string) $record->tiporegistro)) === 'M') {
                    return 'manual';
                }

                $isToday = $quote['date'] === today()->toDateString();
                if ($isToday) {
                    DB::table(self::TABLE)->update(['estado' => '0']);
                }

                $values = [
                    'valor' => $quote['value'],
                    'fecha_actualizacion' => $quote['updated_at'],
                    'estado' => $isToday ? '1' : '0',
                    'tiporegistro' => 'A',
                    'usuario' => 'sistema',
                ];

                if ($record !== null) {
                    DB::table(self::TABLE)
                        ->where('idtipodecambio', $record->idtipodecambio)
                        ->update($values);

                    return 'updated';
                }

                DB::table(self::TABLE)->insert($values + ['fecha' => $quote['date']]);

                return 'created';
            });
        });
    }

    public function syncTodayFromApi(): string
    {
        return $this->withWriteLock(function (): string {
            $today = today()->toDateString();
            if (DB::table(self::TABLE)->whereDate('fecha', $today)->exists()) {
                return 'exists';
            }

            $quote = $this->fetchQuote();
            if ($quote['date'] !== $today) {
                throw new RuntimeException(
                    'La fecha recibida del servicio no corresponde a hoy. No se guardó el tipo de cambio.'
                );
            }

            return DB::transaction(function () use ($quote, $today): string {
                if (DB::table(self::TABLE)->whereDate('fecha', $today)->exists()) {
                    return 'exists';
                }

                DB::table(self::TABLE)->update(['estado' => '0']);
                DB::table(self::TABLE)->insert([
                    'valor' => $quote['value'],
                    'fecha_actualizacion' => $quote['updated_at'],
                    'fecha' => $today,
                    'estado' => '1',
                    'tiporegistro' => 'A',
                    'usuario' => 'sistema',
                ]);

                return 'created';
            });
        });
    }

    private function fetchQuote(): array
    {
        $token = trim((string) config('services.segurtrack_tipo_cambio.token', ''));
        if ($token === '') {
            throw new RuntimeException('Falta configurar SEGURTRACK_API_TOKEN para consultar el tipo de cambio.');
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->get((string) config('services.segurtrack_tipo_cambio.url'), ['token' => $token]);
        } catch (ConnectionException) {
            throw new RuntimeException('No fue posible conectar con el servicio de tipo de cambio.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('El servicio de tipo de cambio respondió con HTTP ' . $response->status() . '.');
        }

        $payload = $response->json();
        if (
            ! \is_array($payload)
            || ! isset($payload['fecha'], $payload['tipoCambio'])
            || ! \is_string($payload['fecha'])
            || ! is_numeric($payload['tipoCambio'])
        ) {
            throw new RuntimeException('La respuesta del servicio de tipo de cambio tiene un formato inválido.');
        }

        $timestamp = trim($payload['fecha']);
        try {
            $updatedAt = Carbon::createFromFormat('Y-m-d H:i:s', $timestamp);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('La fecha recibida del servicio de tipo de cambio es inválida.');
        }

        if ($updatedAt === false || $updatedAt->format('Y-m-d H:i:s') !== $timestamp) {
            throw new RuntimeException('La fecha recibida del servicio de tipo de cambio es inválida.');
        }

        $value = (float) $payload['tipoCambio'];
        if ($value <= 0 || $value > 999.99) {
            throw new RuntimeException('El valor recibido del servicio de tipo de cambio está fuera del rango permitido.');
        }

        return [
            'date' => $updatedAt->toDateString(),
            'updated_at' => $updatedAt->format('Y-m-d H:i:s'),
            'value' => number_format($value, 2, '.', ''),
        ];
    }

    private function withWriteLock(Closure $callback): mixed
    {
        $lock = Cache::lock(self::WRITE_LOCK, 60);
        if (! $lock->get()) {
            throw new RuntimeException('Hay otra actualización de tipo de cambio en curso. Intenta nuevamente.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
