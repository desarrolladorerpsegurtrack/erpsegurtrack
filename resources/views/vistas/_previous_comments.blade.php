@if(!empty($previousViewComments))
    <section class="mt-4 mb-5 space-y-2" aria-label="Comentarios de etapas anteriores">
        @foreach($previousViewComments as $previousComment)
            @php
                $commentColors = [
                    ['border' => '#bae6fd', 'header' => '#f0f9ff', 'content' => '#f8fcff'],
                    ['border' => '#fde68a', 'header' => '#fffbeb', 'content' => '#fffdf5'],
                    ['border' => '#bbf7d0', 'header' => '#f0fdf4', 'content' => '#f8fef9'],
                    ['border' => '#ddd6fe', 'header' => '#f5f3ff', 'content' => '#faf9ff'],
                    ['border' => '#fecdd3', 'header' => '#fff1f2', 'content' => '#fff8f8'],
                ];
                $commentColor = $commentColors[$loop->index % count($commentColors)];
            @endphp
            <details class="overflow-hidden rounded-lg border shadow-sm mb-2" style="border-color: {{ $commentColor['border'] }} !important;">
                <summary class="cursor-pointer px-4 py-3 text-sm font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary" style="background-color: {{ $commentColor['header'] }} !important; color: #334155 !important;">
                    Comentario de {{ $previousComment['name'] }}
                </summary>
                <p class="whitespace-pre-line break-words border-t border-slate-200 px-4 py-3 text-sm" style="background-color: {{ $commentColor['content'] }} !important; color: #475569 !important;">{{ $previousComment['comment'] }}</p>
            </details>
        @endforeach
    </section>
@endif
