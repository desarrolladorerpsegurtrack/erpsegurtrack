@php
    $confirmationStatus = $confirmationStatus ?? 'pending';
    $confirmationStatusPresentation = [
        'confirmed' => [
            'label' => 'Confirmado',
            'style' => 'background-color:#047857;border-color:#065f46;color:#ffffff;',
            'icon' => 'confirmed',
        ],
        'pending' => [
            'label' => 'Pendiente de confirmar',
            'style' => 'background-color:#a16207;border-color:#854d0e;color:#ffffff;',
            'icon' => 'pending',
        ],
        'returned' => [
            'label' => 'Devuelto',
            'style' => 'background-color:#b91c1c;border-color:#991b1b;color:#ffffff;',
            'icon' => 'returned',
        ],
        'excluded' => [
            'label' => 'Excluido',
            'style' => 'background-color:#475569;border-color:#334155;color:#ffffff;',
            'icon' => 'excluded',
        ],
    ][$confirmationStatus] ?? [
        'label' => 'Pendiente de confirmar',
        'style' => 'background-color:#a16207;border-color:#854d0e;color:#ffffff;',
        'icon' => 'pending',
    ];
@endphp
@if(!in_array($confirmationStatus, ['confirmed', 'pending'], true) || !empty($showRowConfirmationStatus))
    <span role="img"
        aria-label="{{ $confirmationStatusPresentation['label'] }}"
        title="{{ $confirmationStatusPresentation['label'] }}"
        style="display:inline-flex;width:18px;height:18px;flex:0 0 18px;align-items:center;justify-content:center;vertical-align:middle;border:1px solid;border-radius:9999px;{{ $confirmationStatusPresentation['style'] }}">
        <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:11px;height:11px;">
            @if($confirmationStatusPresentation['icon'] === 'confirmed')
                <path d="m4 10 4 4 8-8" />
            @elseif($confirmationStatusPresentation['icon'] === 'pending')
                <circle cx="10" cy="10" r="7" />
                <path d="M10 6v4l2.5 1.5" />
            @elseif($confirmationStatusPresentation['icon'] === 'returned')
                <path d="M8 5 3 10l5 5" />
                <path d="M3 10h8a4 4 0 1 1 0 8" />
            @else
                <path d="M5 10h10" />
            @endif
        </svg>
    </span>
@endif
