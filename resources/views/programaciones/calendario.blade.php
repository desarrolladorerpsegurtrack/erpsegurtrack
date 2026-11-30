@extends('dashboard.overview-1')

@section('title', $title ?? 'Programaciones: Calendario')
@section('header', $title ?? 'Programaciones: Calendario')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Programaciones: Calendario' }}</span>
            </li>
        </ol>
    </nav>
@endsection

@section('content')
    <div class="grid w-full grid-cols-12 gap-x-6 gap-y-10">
        <div class="col-span-12">
            <div class="flex flex-col gap-y-3 md:h-10 md:flex-row md:items-center">
                <div class="text-base font-medium group-[.mode--light]:text-white">
                    Calendario
                </div>
                <div class="flex flex-col gap-x-3 gap-y-2 sm:flex-row md:ml-auto">
                    <a href="{{ route('modules.programaciones.operaciones.index') }}" title="Ir a Operaciones"
                        class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium bg-primary border-primary text-white hover:opacity-90">
                        <i data-lucide="copy-plus" class="mr-3 h-4 w-4 stroke-[1.3]"></i>
                        Programar
                    </a>
                </div>
            </div>

            <div class="mt-3.5 flex flex-col gap-x-6 gap-y-10 lg:flex-row">
                <aside class="w-full flex-none lg:w-[23rem]" aria-label="Próximas programaciones">
                    <div class="box box--stacked flex flex-col p-2">
                        <div role="tablist"
                            class="p-0.5 border rounded-lg w-full flex border-transparent bg-transparent">
                            <div role="tab" aria-selected="true"
                                class="flex flex-1 items-center justify-center gap-2 rounded-[0.6rem] border border-primary/[0.15] bg-primary/[0.04] py-3 font-medium text-primary shadow-sm">
                                <i data-lucide="calendar-days" class="h-4 w-4 stroke-[1.4]"></i>
                                Próximas programaciones
                            </div>
                        </div>
                    </div>
                    <div class="mt-6 box box--stacked p-5">
                        @if($upcomingEvents->isEmpty())
                        <div class="flex flex-col items-center justify-center py-10 text-center">
                            <i data-lucide="calendar-x-2" class="h-10 w-10 stroke-[1.2] text-slate-300"></i>
                            <p class="mt-4 font-medium text-slate-700">Sin programaciones</p>
                            <p class="mt-1 text-sm leading-relaxed text-slate-500">
                                Las programaciones atendidas aparecerán aquí.
                            </p>
                        </div>
                        @else
                            <ul class="flex flex-col divide-y divide-slate-200">
                                @foreach($upcomingEvents as $event)
                                    <li class="py-3 first:pt-0 last:pb-0" data-upcoming-operation="{{ $event['id'] }}">
                                        @php
                                            $eventStart = \Illuminate\Support\Carbon::parse($event['start']);
                                            $eventEnd = \Illuminate\Support\Carbon::parse($event['end']);
                                            $eventTimeRange = $eventStart->format('d/m/Y H:i').' – '.
                                                ($eventStart->isSameDay($eventEnd) ? $eventEnd->format('H:i') : $eventEnd->format('d/m/Y H:i'));
                                        @endphp
                                        <button type="button" class="programaciones-upcoming-event"
                                            data-upcoming-event="{{ $event['id'] }}">
                                            <span class="programaciones-upcoming-event__title">{{ $event['title'] }}</span>
                                            <span class="programaciones-upcoming-event__time">{{ $eventTimeRange }}</span>
                                            @if($event['extendedProps']['location'] !== '')
                                                <span class="programaciones-upcoming-event__location">{{ $event['extendedProps']['location'] }}</span>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </aside>

                <section class="flex w-full flex-col gap-y-7" aria-label="Calendario de programaciones">
                    <div class="box box--stacked flex flex-col p-5">
                        <div class="full-calendar">
                            <div data-programaciones-calendar data-events='@json($events)'></div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>

    <div class="programaciones-event-modal" data-programaciones-event-modal hidden>
        <div class="programaciones-event-modal__backdrop"></div>
        <section class="programaciones-event-modal__dialog" role="dialog" aria-modal="true"
            aria-labelledby="programaciones-event-modal-title" tabindex="-1">
            <header class="programaciones-event-modal__header">
                <div>
                    <div class="programaciones-event-modal__eyebrow">
                        <h2 id="programaciones-event-modal-title">Detalle de programación</h2>
                        <span class="programaciones-event-modal__ticket" data-event-detail-ticket></span>
                    </div>
                    <p class="programaciones-event-modal__service-title" data-event-detail-title></p>
                </div>
                <button type="button" class="programaciones-event-modal__close" data-event-modal-close
                    aria-label="Cerrar detalle">&times;</button>
            </header>
            <section class="programaciones-event-modal__schedule">
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Placa</span>
                    <strong class="programaciones-event-modal__plate" data-event-detail-plate></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item programaciones-event-modal__vehicle">
                    <span class="programaciones-event-modal__label">Vehículo</span>
                    <strong data-event-detail-vehicle></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Inicio</span>
                    <strong data-event-detail-start></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Fin</span>
                    <strong data-event-detail-end></strong>
                </div>
            </section>
            <dl class="programaciones-event-modal__details">
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Servicio</dt>
                    <dd data-event-detail-service></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Técnicos</dt>
                    <dd class="programaciones-event-modal__technicians" data-event-detail-technicians></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Equipo</dt>
                    <dd data-event-detail-equipment></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">IMEI</dt>
                    <dd data-event-detail-imei></dd>
                </div>
                <div class="programaciones-event-modal__detail is-wide">
                    <dt class="programaciones-event-modal__detail-label">Ubicación</dt>
                    <dd data-event-detail-location></dd>
                </div>
            </dl>
            <section class="programaciones-event-modal__contact">
                <h3>Contacto</h3>
                <dl>
                    <div><dt>Nombre</dt><dd data-event-detail-contact-name></dd></div>
                    <div><dt>Número</dt><dd data-event-detail-contact-phone></dd></div>
                    <div><dt>Tipo</dt><dd data-event-detail-contact-type></dd></div>
                </dl>
            </section>
            <section class="programaciones-event-modal__observation">
                <span class="programaciones-event-modal__label">Observación</span>
                <p data-event-detail-observation></p>
            </section>
            <div class="programaciones-event-modal__components" data-event-detail-components></div>
        </section>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/programaciones-calendario.js')
@endpush
