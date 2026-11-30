<?php

namespace App\Http\Controllers;

use App\Services\TipoCambioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TipoCambioController extends Controller
{
    public function index(Request $request, TipoCambioService $service): JsonResponse
    {
        $validated = $request->validate([
            'fecha_inicio' => ['nullable', 'date_format:Y-m-d'],
            'fecha_fin' => ['nullable', 'date_format:Y-m-d'],
            'buscar' => ['nullable', 'string', 'max:100'],
        ]);

        if (
            ! empty($validated['fecha_inicio'])
            && ! empty($validated['fecha_fin'])
            && $validated['fecha_inicio'] > $validated['fecha_fin']
        ) {
            throw ValidationException::withMessages([
                'fecha_fin' => 'La fecha final debe ser igual o posterior a la fecha inicial.',
            ]);
        }

        return response()->json([
            'data' => $service->list(
                $validated['fecha_inicio'] ?? null,
                $validated['fecha_fin'] ?? null,
                isset($validated['buscar']) ? trim($validated['buscar']) : null
            ),
            'fecha_hoy' => today()->toDateString(),
            'existe_hoy' => $service->hasRecordForDate(today()->toDateString()),
        ]);
    }

    public function store(Request $request, TipoCambioService $service): JsonResponse
    {
        $validated = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'valor' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999.99'],
        ], [
            'fecha.before_or_equal' => 'No se puede registrar un tipo de cambio con fecha futura.',
            'valor.decimal' => 'El valor debe tener como máximo dos decimales.',
        ]);

        $username = trim((string) $request->session()->get('erp_auth.usuario', ''));
        if ($username === '') {
            abort(401, 'No se pudo identificar al usuario de la sesión.');
        }

        $record = $service->createManual($validated['fecha'], (string) $validated['valor'], $username);

        return response()->json([
            'message' => 'Tipo de cambio creado correctamente.',
            'data' => $record,
        ], 201);
    }

    public function syncToday(TipoCambioService $service): JsonResponse
    {
        $result = $service->syncTodayFromApi();

        return response()->json([
            'message' => $result === 'created'
                ? 'Se registró automáticamente el tipo de cambio de hoy.'
                : 'Ya existe un tipo de cambio para hoy.',
            'created' => $result === 'created',
        ], $result === 'created' ? 201 : 200);
    }

    public function update(Request $request, int $id, TipoCambioService $service): JsonResponse
    {
        $validated = $request->validate([
            'valor' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999.99'],
        ], [
            'valor.decimal' => 'El valor debe tener como máximo dos decimales.',
        ]);

        $username = trim((string) $request->session()->get('erp_auth.usuario', ''));
        if ($username === '') {
            abort(401, 'No se pudo identificar al usuario de la sesión.');
        }

        return response()->json([
            'message' => 'Tipo de cambio actualizado correctamente.',
            'data' => $service->updateManual($id, (string) $validated['valor'], $username),
        ]);
    }
}
