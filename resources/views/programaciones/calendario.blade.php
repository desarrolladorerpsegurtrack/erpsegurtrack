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
                    <button type="button" disabled title="Disponible cuando se conecten los datos de programaciones"
                        class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-not-allowed opacity-70 bg-primary border-primary text-white">
                        <i data-lucide="copy-plus" class="mr-3 h-4 w-4 stroke-[1.3]"></i>
                        Nueva programación
                    </button>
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
                        <div class="flex flex-col items-center justify-center py-10 text-center">
                            <i data-lucide="calendar-x-2" class="h-10 w-10 stroke-[1.2] text-slate-300"></i>
                            <p class="mt-4 font-medium text-slate-700">Sin programaciones</p>
                            <p class="mt-1 text-sm leading-relaxed text-slate-500">
                                Las programaciones aparecerán aquí cuando se conecten sus datos.
                            </p>
                        </div>
                    </div>
                </aside>

                <section class="flex w-full flex-col gap-y-7" aria-label="Calendario de programaciones">
                    <div class="box box--stacked flex flex-col p-5">
                        <div class="full-calendar">
                            <div data-programaciones-calendar></div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/programaciones-calendario.js')
@endpush
