<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ActualizarEstadosProgramaciones extends Command
{
    protected $signature = 'programaciones:actualizar-estados';

    protected $description = 'Pasa a En proceso las programaciones futuras cuya fecha ya llegó.';

    public function handle(): int
    {
        $updated = DB::table('detalleOperacion')
            ->where('estado', '0')
            ->whereNotNull('fechaHoraInicioProgramada')
            ->whereDate('fechaHoraInicioProgramada', '<=', Carbon::today()->toDateString())
            ->update(['estado' => '1']);

        $this->info("Programaciones actualizadas a En proceso: {$updated}.");

        return self::SUCCESS;
    }
}
