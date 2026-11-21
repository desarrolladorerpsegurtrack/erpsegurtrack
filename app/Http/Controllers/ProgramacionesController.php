<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class ProgramacionesController extends Controller
{
    public function calendario(): View
    {
        return view('programaciones.calendario', [
            'title' => 'Programaciones: Calendario',
        ]);
    }
}
