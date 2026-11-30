<?php

namespace App\Console\Commands;

use App\Services\TipoCambioService;
use Illuminate\Console\Command;

class ActualizarTipoCambio extends Command
{
    protected $signature = 'tipocambio:actualizar';

    protected $description = 'Consulta y registra el tipo de cambio automático de Segurtrack.';

    public function handle(TipoCambioService $service): int
    {
        $result = $service->updateFromApi();

        match ($result) {
            'created' => $this->info('Se creó el tipo de cambio automático del día.'),
            'updated' => $this->info('Se actualizó el tipo de cambio automático.'),
            'manual' => $this->info('El registro del día es manual; se omitió la actualización automática.'),
            default => throw new \LogicException('Resultado de actualización de tipo de cambio desconocido.'),
        };

        return self::SUCCESS;
    }
}
