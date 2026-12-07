<tr class="[&_td]:last:border-b-0">
    @foreach($columns as $columnIndex => $column)
        @php
            $operationCode = mb_strtoupper(trim((string) (data_get($row, 'tipo_operacion') ?? '')));
            $operationCellStyles = match ($operationCode) {
                'NP' => 'background-color: #ede9fe !important; color: #6d28d9;',
                'CT' => 'background-color: #dbeafe !important; color: #1d4ed8;',
                default => '',
            };
        @endphp
        <td title="{{ data_get($row, $column['key']) ?? '-' }}" class="px-1 border-b dark:border-darkmode-300 border-dashed py-4 @if(in_array(($column['key'] ?? ''), ['estado', 'tipo_operacion'], true)) text-center align-middle @endif" style="max-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; @if(($column['key'] ?? '') === 'etapa_pendiente') background-color: #fed7aa !important; @elseif(($column['key'] ?? '') === 'etapa_realizada') background-color: #bfdbfe !important; @elseif(($column['key'] ?? '') === 'tipo_operacion') {{ $operationCellStyles }} @endif">
            @switch($column['type'] ?? 'text')
                @case('text')
                    @if(($column['key'] ?? '') === 'etapa_realizada')
                        <span class="block w-full truncate whitespace-nowrap font-bold">
                            {{ data_get($row, $column['key']) ?? '-' }}
                        </span>
                        @if(!empty($row->etapa_realizada_usuario))
                            <span class="block w-full truncate whitespace-nowrap text-[11px] font-medium text-slate-500">
                                Último en atender: {{ $row->etapa_realizada_usuario }}
                            </span>
                        @endif
                    @elseif(($column['key'] ?? '') === 'vista_actual')
                        <span class="block w-full truncate whitespace-nowrap font-bold">
                            {{ data_get($row, $column['key']) ?? '-' }}
                        </span>
                    @elseif(($column['key'] ?? '') === 'tipo_operacion')
                        @php
                            $operationCode = mb_strtoupper(trim((string) (data_get($row, $column['key']) ?? '')));
                        @endphp
                        <span class="block w-full text-base font-bold leading-none">
                            {{ $operationCode !== '' ? $operationCode : '-' }}
                        </span>
                    @else
                        <span class="block w-full truncate whitespace-nowrap {{ in_array(($column['key'] ?? ''), ['etapa_pendiente', 'tipo_operacion'], true) ? 'font-bold' : 'font-medium' }}">
                            @if($column['key'] === 'idticket' && data_get($row, $column['key']))
                                # {{ data_get($row, $column['key']) }}
                            @else
                                {{ data_get($row, $column['key']) ?? '-' }}
                            @endif
                        </span>
                    @endif
                @break
                @case('date')
                    @php
                        $rawDate = data_get($row, $column['key']);
                        $formattedDate = '-';
                        if (!empty($rawDate) && $rawDate !== '0000-00-00 00:00:00') {
                             try {
                                $carbonDate = \Illuminate\Support\Carbon::parse($rawDate);
                                $monthNames = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sep.', 'oct.', 'nov.', 'dic.'];
                                $formattedDate = sprintf(
                                    '%s %s %s, %s',
                                    $carbonDate->format('d'),
                                    $monthNames[(int) $carbonDate->format('m') - 1],
                                    $carbonDate->format('Y'),
                                    $carbonDate->format('H:i')
                                );
                            } catch (\Throwable $e) {
                                $formattedDate = (string) $rawDate;
                            }
                        }
                    @endphp
                    <span class="block w-full truncate whitespace-nowrap font-medium">{{ $formattedDate }}</span>
                @break
                @case('truncated_modal')
                    @php
                        $value = data_get($row, $column['key']) ?? '-';
                        $maxLength = $column['maxLength'] ?? 40;
                        $isLong = mb_strlen((string) $value) > $maxLength;
                        $summary = $isLong ? mb_substr((string) $value, 0, $maxLength) . '...' : (string) $value;
                    @endphp
                    @if($value === '-')
                        <span class="font-medium text-slate-700">-</span>
                    @else
                        <button type="button"
                            class="font-medium text-slate-700 text-left transition duration-150 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-primary focus:ring-opacity-50"
                            data-open-audit-action-detail
                            data-audit-action-full="{{ e($value) }}"
                            title="{{ $value }}">
                            <span class="block max-w-[20rem] truncate">
                                {{ $summary }}
                            </span>
                        </button>
                    @endif
                @break
                @case('estado')
                    @php
                        $estadoValue = data_get($row, $column['key']) ?? '';
                        $estadoLabel = trim((string) $estadoValue) !== '' ? trim((string) $estadoValue) : 'Sin estado';
                        $estadoNormalized = mb_strtolower($estadoLabel);
                        $estadoColores = match($estadoNormalized) {
                            'activo' => ['bg' => '#dbeafe', 'text' => '#1d4ed8'],
                            'en proceso' => ['bg' => '#ffedd5', 'text' => '#9a3412'],
                            'resuelto' => ['bg' => '#dcfce7', 'text' => '#15803d'],
                            'anulado' => ['bg' => '#fee2e2', 'text' => '#b91c1c'],
                            default       => ['bg' => '#f9fafb', 'text' => '#6b7280'],
                        };
                    @endphp
                    <button
                        type="button"
                        class="ticket-flow-status-trigger flex w-full flex-col items-center gap-1 focus:outline-none focus:ring-2 focus:ring-red-300"
                        data-ticket-flow-status-trigger
                        data-ticket-flow-status-url="{{ route('modules.tickets.flow-status', ['ticketId' => $row->idticket]) }}"
                        data-ticket-id="{{ $row->idticket }}"
                        aria-haspopup="dialog"
                        aria-expanded="false"
                        aria-label="Ver etapas de la gestión {{ $row->idticket }}">
                        <span class="inline-flex items-center whitespace-nowrap rounded-md border px-2 py-1 text-xs font-semibold" style="background-color: {{ $estadoColores['bg'] }}; color: {{ $estadoColores['text'] }};">
                            {{ $estadoLabel }}
                        </span>
                        @if(!empty($row->estado_fase_texto))
                            <span class="whitespace-nowrap text-xs font-bold text-slate-500">{{ $row->estado_fase_texto }}</span>
                        @endif
                    </button>
                @break
                @case('custom')
                    {!! data_get($row, $column['key']) ?? '-' !!}
                @break
                @case('user_profile')
                    @php
                        $photo = data_get($row, $column['photo_key'] ?? 'foto');
                        $subtitleKey = $column['subtitle_key'] ?? null;
                        $subtitle = $subtitleKey ? data_get($row, $subtitleKey) : null;
                        $name = data_get($row, $column['key']) ?? 'Usuario';
                        $nameParts = preg_split('/\s+/', trim((string) $name));
                        $initials = '';
                        foreach ($nameParts as $part) {
                            if ($part === '') {
                                continue;
                            }
                            $initials .= mb_substr(mb_strtoupper($part), 0, 1);
                            if (mb_strlen($initials) >= 2) {
                                break;
                            }
                        }
                        $initials = $initials ?: 'US';
                    @endphp
                    <div class="flex items-center">
                        <div class="w-10 h-10 flex-none overflow-hidden rounded-full bg-slate-100 text-slate-700 shadow-[0px_0px_0px_2px_#fff,_1px_1px_5px_rgba(0,0,0,0.12)] dark:bg-slate-700 dark:text-slate-200">
                            @if($photo)
                                <img alt="Perfil" class="h-full w-full object-cover" src="{{ asset('storage/' . $photo) }}">
                            @else
                                <span class="flex h-full w-full items-center justify-center text-sm font-semibold">{{ $initials }}</span>
                            @endif
                        </div>
                        <div class="ml-4">
                            <span class="font-medium whitespace-nowrap text-slate-800 dark:text-slate-100">{{ $name }}</span>
                            @if($subtitle)
                                <div class="text-slate-500 text-sm whitespace-nowrap mt-0.5">{{ $subtitle }}</div>
                            @endif
                        </div>
                    </div>
                @break
            @endswitch
        </td>
        @if(($showActionsColumn ?? true) && ($actionsColumnAfterFirst ?? false) && $loop->first)
            @include('ticket.partials.actions-cell')
        @endif
    @endforeach

    @if(($showActionsColumn ?? true) && !($actionsColumnAfterFirst ?? false))
        @include('ticket.partials.actions-cell')
    @endif
</tr>
