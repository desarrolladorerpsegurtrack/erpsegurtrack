<?php

namespace App\Http\Controllers;

use App\Support\ResourceLock;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OperacionesController extends Controller
{
    private const RESOURCE = 'programaciones.operaciones';

    private const TABLE = 'operacion';

    private const PRIMARY_KEY = 'idoperacion';

    private const ROUTE_PREFIX = 'modules.programaciones.operaciones';

    private const INDEX_ROUTE = 'modules.programaciones.operaciones.index';

    public function index(Request $request): View
    {
        $query = DB::table(self::TABLE)
            ->leftJoin('ticket', 'ticket.idticket', '=', 'operacion.ticket_idticket')
            ->select('operacion.*', 'ticket.pedidoReferencia as ticketReferencia');

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($builder) use ($term): void {
                $builder->where('operacion.idoperacion', 'like', $term)
                    ->orWhere('operacion.ticket_idticket', 'like', $term)
                    ->orWhere('operacion.pedidoReferencia', 'like', $term)
                    ->orWhere('operacion.coordinador', 'like', $term)
                    ->orWhere('operacion.estado', 'like', $term)
                    ->orWhere('operacion.detalle', 'like', $term)
                    ->orWhere('ticket.pedidoReferencia', 'like', $term);
            });
        }

        $statsQuery = clone $query;
        $items = $query
            ->orderByDesc('operacion.idoperacion')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        return view('programaciones.operaciones', [
            'title' => 'Programaciones: Operaciones',
            'singularTitle' => 'Operación',
            'items' => $items,
            'columns' => [
                ['key' => 'idoperacion', 'label' => 'ID', 'type' => 'text'],
                ['key' => 'ticket_idticket', 'label' => 'Ticket', 'type' => 'text'],
                ['key' => 'ticketReferencia', 'label' => 'Referencia del ticket', 'type' => 'text'],
                ['key' => 'pedidoReferencia', 'label' => 'Referencia de pedido', 'type' => 'text'],
                ['key' => 'coordinador', 'label' => 'Coordinador', 'type' => 'text'],
                ['key' => 'fechaHoraInicio', 'label' => 'Inicio', 'type' => 'text'],
                ['key' => 'fechaHoraFin', 'label' => 'Fin', 'type' => 'text'],
                ['key' => 'estado', 'label' => 'Estado', 'type' => 'text'],
                ['key' => 'detalle', 'label' => 'Detalle', 'type' => 'text', 'wrap' => true],
            ],
            'stats' => [
                ['label' => 'Total de operaciones', 'value' => $statsQuery->count('operacion.idoperacion')],
            ],
            'createRoute' => route(self::ROUTE_PREFIX.'.create'),
            'editRoute' => self::ROUTE_PREFIX.'.edit',
            'showRoute' => self::ROUTE_PREFIX.'.edit',
            'destroyRoute' => self::ROUTE_PREFIX.'.destroy',
            'identifierKey' => self::PRIMARY_KEY,
            'lockResource' => self::RESOURCE,
        ]);
    }

    public function create(): View
    {
        return view('programaciones.operaciones-form', [
            'title' => 'Nueva operación',
            'moduleTitle' => 'Programaciones: Operaciones',
            'mode' => 'create',
            'formAction' => route(self::ROUTE_PREFIX.'.store'),
            'backRoute' => route(self::INDEX_ROUTE),
            'record' => null,
            'fields' => $this->fields(),
            'readOnly' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatedOperation($request);
        $id = DB::table(self::TABLE)->insertGetId($validated, self::PRIMARY_KEY);
        $this->publishResourceEvent(self::RESOURCE, (string) $id, 'created');

        return redirect()->route(self::INDEX_ROUTE)->with('success', 'Operación creada correctamente.');
    }

    public function edit(int $id): View|RedirectResponse
    {
        $record = DB::table(self::TABLE)->where(self::PRIMARY_KEY, $id)->first();
        if (! $record) {
            return redirect()->route(self::INDEX_ROUTE)->with('error', 'No se encontró la operación solicitada.');
        }

        foreach (['fechaHoraInicio', 'fechaHoraFin'] as $dateField) {
            if ($record->{$dateField} !== null) {
                $record->{$dateField} = Carbon::parse($record->{$dateField})->format('Y-m-d\TH:i');
            }
        }

        return view('programaciones.operaciones-form', [
            'title' => 'Editar operación',
            'moduleTitle' => 'Programaciones: Operaciones',
            'mode' => 'edit',
            'formAction' => route(self::ROUTE_PREFIX.'.update', $id),
            'backRoute' => route(self::INDEX_ROUTE),
            'record' => $record,
            'fields' => $this->fields(),
            'readOnly' => true,
        ] + $this->prepareLockViewData(self::RESOURCE, (string) $id));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if (! DB::table(self::TABLE)->where(self::PRIMARY_KEY, $id)->exists()) {
            return redirect()->route(self::INDEX_ROUTE)->with('error', 'No se encontró la operación solicitada.');
        }

        if ($redirect = $this->assertLockAvailable($request, self::RESOURCE, (string) $id, 'operación', self::INDEX_ROUTE)) {
            return $redirect;
        }

        DB::table(self::TABLE)->where(self::PRIMARY_KEY, $id)->update($this->validatedOperation($request));
        $this->publishResourceEvent(self::RESOURCE, (string) $id, 'updated');
        $this->releaseLockIfOwned($request, self::RESOURCE, (string) $id);

        return redirect()->route(self::INDEX_ROUTE)->with('success', 'Operación actualizada correctamente.');
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        if ($redirect = $this->assertLockAvailable($request, self::RESOURCE, (string) $id, 'operación', self::INDEX_ROUTE)) {
            return $redirect;
        }

        try {
            DB::table(self::TABLE)->where(self::PRIMARY_KEY, $id)->delete();
            $this->publishResourceEvent(self::RESOURCE, (string) $id, 'deleted');
            $this->releaseLockIfOwned($request, self::RESOURCE, (string) $id);
        } catch (QueryException) {
            return redirect()->route(self::INDEX_ROUTE)
                ->with('error', 'No se puede eliminar la operación porque tiene registros relacionados.');
        }

        return redirect()->route(self::INDEX_ROUTE)->with('success', 'Operación eliminada correctamente.');
    }

    public function lockStatus(int $id): JsonResponse
    {
        $status = ResourceLock::status(self::RESOURCE, (string) $id);

        return response()->json(['locked' => $status !== null, 'lock' => $status]);
    }

    public function acquireLock(Request $request, int $id): JsonResponse
    {
        $usuario = $request->session()->get('erp_auth.usuario', 'anonimo');
        $result = ResourceLock::acquire(self::RESOURCE, (string) $id, $usuario);

        if ($result['success']) {
            $this->publishLockEvent(self::RESOURCE, (string) $id, $usuario, 'locked', $result['lock']['expires_at']);

            return response()->json(['success' => true, 'lock' => $result['lock']]);
        }

        return response()->json([
            'success' => false,
            'message' => 'La operación ya se encuentra bloqueada por otro usuario.',
            'lock' => $result['lock'],
        ], 409);
    }

    public function releaseLock(Request $request, int $id): JsonResponse
    {
        $usuario = $request->session()->get('erp_auth.usuario', 'anonimo');
        $result = ResourceLock::release(self::RESOURCE, (string) $id, $usuario);

        if ($result['success']) {
            $this->publishLockEvent(self::RESOURCE, (string) $id, $usuario, 'released', null);

            return response()->json(['success' => true, 'lock' => $result['lock']]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No se pudo liberar el bloqueo o el bloqueo no pertenece al usuario actual.',
            'lock' => $result['lock'],
        ], 403);
    }

    private function validatedOperation(Request $request): array
    {
        $endDateRules = ['nullable', 'date'];
        if ($request->filled('fechaHoraInicio')) {
            $endDateRules[] = 'after_or_equal:fechaHoraInicio';
        }

        $validated = $request->validate([
            'ticket_idticket' => ['required', 'integer', 'min:1', 'exists:ticket,idticket'],
            'pedidoReferencia' => ['nullable', 'string', 'max:15', 'regex:'.self::SAFE_TEXT_REGEX],
            'coordinador' => ['nullable', 'string', 'max:20', 'regex:'.self::SAFE_TEXT_REGEX],
            'fechaHoraInicio' => ['nullable', 'date'],
            'fechaHoraFin' => $endDateRules,
            'estado' => ['nullable', 'string', 'size:1', 'regex:'.self::SAFE_TEXT_REGEX],
            'detalle' => ['nullable', 'string', 'max:200', 'regex:'.self::SAFE_TEXT_REGEX],
        ]);

        foreach (['fechaHoraInicio', 'fechaHoraFin'] as $dateField) {
            if (! empty($validated[$dateField])) {
                $validated[$dateField] = Carbon::parse($validated[$dateField])->format('Y-m-d H:i:s');
            }
        }

        return $validated;
    }

    private function fields(): array
    {
        return [
            [
                'name' => 'ticket_idticket',
                'type' => 'number',
                'label' => 'Ticket (ID)',
                'required' => true,
                'min' => 1,
                'helpText' => 'Ingresa el ID de un ticket existente.',
            ],
            ['name' => 'pedidoReferencia', 'type' => 'text', 'label' => 'Referencia de pedido', 'maxlength' => 15],
            ['name' => 'coordinador', 'type' => 'text', 'label' => 'Coordinador', 'maxlength' => 20],
            ['name' => 'fechaHoraInicio', 'type' => 'datetime-local', 'label' => 'Fecha y hora de inicio'],
            ['name' => 'fechaHoraFin', 'type' => 'datetime-local', 'label' => 'Fecha y hora de fin'],
            ['name' => 'estado', 'type' => 'text', 'label' => 'Estado', 'maxlength' => 1],
            ['name' => 'detalle', 'type' => 'textarea', 'label' => 'Detalle', 'maxlength' => 200],
        ];
    }
}
