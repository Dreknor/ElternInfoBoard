@props([
    'scope',                 // Kennung für das Merken der Auswahl, z. B. "nachrichten"
    'target',                // CSS-Selektor des Bereichs mit den Einträgen
    'options',               // Ergebnis von App\Support\ListFilter::options()
    'kinds' => [],           // Wert => Beschriftung
    'kindsLabel' => 'Art',
    'periods' => false,      // Zeitraum-Auswahl (Termine)
    'personalLabel' => null, // Beschriftung für Einträge ohne Gruppe
    'singular' => 'Eintrag',
    'plural' => 'Einträge',
    'searchPlaceholder' => 'Suchen …',
])

@php
    $children = $options['children'] ?? [];
    $groups = $options['groups'] ?? [];
    $panelId = 'list-filter-panel-'.$scope;
    $groupCollapsed = count($groups) > 10;
@endphp

<div class="list-filter rounded-xl shadow-md mb-3"
     data-list-filter
     data-scope="{{ $scope }}"
     data-user="{{ auth()->id() }}"
     data-target="{{ $target }}"
     data-singular="{{ $singular }}"
     data-plural="{{ $plural }}"
     style="background-color: var(--color-card-bg); border: 1px solid var(--color-card-border);">
    <div class="p-3 md:p-4">
        <div class="flex flex-wrap items-center gap-2">
            <label for="list-filter-search-{{ $scope }}" class="sr-only">{{ $searchPlaceholder }}</label>
            <div class="list-filter-search">
                <i class="fas fa-search" style="color: var(--color-text-muted);" aria-hidden="true"></i>
                <input type="search"
                       id="list-filter-search-{{ $scope }}"
                       data-filter-search
                       placeholder="{{ $searchPlaceholder }}"
                       autocomplete="off"
                       class="rounded-lg border-2 outline-none text-sm"
                       style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary);">
            </div>
            <button type="button"
                    class="list-filter-toggle md:hidden inline-flex items-center gap-2 px-3 py-2 rounded-lg text-sm font-semibold"
                    data-filter-toggle
                    aria-expanded="false"
                    aria-controls="{{ $panelId }}"
                    style="border: 1px solid var(--color-card-border); color: var(--color-text-primary); background-color: var(--color-body-bg);">
                <i class="fas fa-filter" aria-hidden="true"></i> Filter
                <span class="list-filter-badge hidden" data-filter-badge></span>
            </button>
            <button type="button"
                    class="hidden px-3 py-2 rounded-lg text-sm font-medium"
                    data-filter-reset
                    style="color: var(--color-primary);">
                <i class="fas fa-times" aria-hidden="true"></i> Zurücksetzen
            </button>
        </div>

        <div id="{{ $panelId }}" class="list-filter-panel hidden md:block mt-3 space-y-3" data-filter-panel>
            @if(count($children) > 0 || count($groups) > 0 || $personalLabel)
                <div role="group" aria-label="Für wen">
                    <div class="list-filter-heading">Für wen</div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach($children as $child)
                            <button type="button" class="list-filter-chip list-filter-chip--child"
                                    data-filter-chip="child"
                                    data-value="c{{ $child['id'] }}"
                                    data-groups="{{ implode(' ', $child['groups']) }}"
                                    aria-pressed="false"
                                    title="Alles zu {{ $child['label'] }}{{ $child['hint'] ? ' ('.$child['hint'].')' : '' }}: Klasse, Gruppen und AGs">
                                <i class="fas fa-child" aria-hidden="true"></i>
                                {{ $child['label'] }}
                                @if($child['hint'])
                                    <span class="list-filter-chip-hint">{{ $child['hint'] }}</span>
                                @endif
                                <span class="list-filter-count" data-filter-count></span>
                            </button>
                        @endforeach

                        @if($personalLabel)
                            <button type="button" class="list-filter-chip"
                                    data-filter-chip="personal"
                                    data-value="personal"
                                    aria-pressed="false">
                                <i class="fas fa-user" aria-hidden="true"></i>
                                {{ $personalLabel }}
                                <span class="list-filter-count" data-filter-count></span>
                            </button>
                        @endif
                    </div>

                    @if(count($groups) > 0)
                        <div class="flex flex-wrap gap-1.5 mt-1.5 @if($groupCollapsed) list-filter-groups--collapsed @endif" data-filter-groups-list>
                            @foreach($groups as $group)
                                <button type="button" class="list-filter-chip"
                                        data-filter-chip="group"
                                        data-value="g{{ $group['id'] }}"
                                        data-groups="{{ $group['id'] }}"
                                        aria-pressed="false">
                                    {{ $group['name'] }}
                                    <span class="list-filter-count" data-filter-count></span>
                                </button>
                            @endforeach
                        </div>
                        @if($groupCollapsed)
                            <button type="button" class="mt-1 text-xs font-medium" data-filter-groups-more style="color: var(--color-primary);">
                                Alle {{ count($groups) }} Gruppen zeigen
                            </button>
                        @endif
                    @endif
                </div>
            @endif

            @if(count($kinds) > 0)
                <div role="group" aria-label="{{ $kindsLabel }}">
                    <div class="list-filter-heading">{{ $kindsLabel }}</div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach($kinds as $value => $label)
                            <button type="button" class="list-filter-chip"
                                    data-filter-chip="kind"
                                    data-value="{{ $value }}"
                                    aria-pressed="false">
                                {{ $label }}
                                <span class="list-filter-count" data-filter-count></span>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif

            @if($periods)
                <div role="group" aria-label="Zeitraum">
                    <div class="list-filter-heading">Zeitraum</div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach(['' => 'Alle', 'this-week' => 'Diese Woche', 'next-week' => 'Nächste Woche', 'this-month' => 'Dieser Monat', 'next-month' => 'Nächster Monat'] as $value => $label)
                            <button type="button" class="list-filter-chip"
                                    data-filter-chip="period"
                                    data-value="{{ $value }}"
                                    aria-pressed="{{ $value === '' ? 'true' : 'false' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <p class="mt-2 mb-0 text-xs" data-filter-status aria-live="polite" style="color: var(--color-text-secondary);"></p>
    </div>
</div>

<div class="hidden rounded-xl p-6 mb-3 text-center" data-filter-empty="{{ $scope }}"
     style="background-color: var(--color-card-bg); border: 1px dashed var(--color-card-border);">
    <p class="text-sm font-medium mb-2" style="color: var(--color-text-secondary);">
        Keine {{ $plural }} passen zu diesem Filter.
    </p>
    <button type="button" class="text-sm font-semibold" data-filter-reset-external="{{ $scope }}" style="color: var(--color-primary);">
        Filter zurücksetzen
    </button>
</div>

@once
    @push('css')
        <style>
            .list-filter-search { position: relative; flex: 1 1 12rem; min-width: 12rem; }
            .list-filter-search > i { position: absolute; left: .75rem; top: 50%; transform: translateY(-50%); font-size: .85rem; }
            .list-filter-search > input { width: 100%; padding: .5rem .75rem .5rem 2.25rem; }
            .list-filter-heading {
                font-size: .7rem;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: .04em;
                margin-bottom: .35rem;
                color: var(--color-text-secondary);
            }
            .list-filter-chip {
                display: inline-flex;
                align-items: center;
                gap: .35rem;
                padding: .3rem .7rem;
                border-radius: 9999px;
                font-size: .8rem;
                font-weight: 500;
                line-height: 1.2;
                border: 1px solid var(--color-card-border);
                background-color: var(--color-body-bg);
                color: var(--color-text-primary);
                transition: background-color .15s, border-color .15s, color .15s;
            }
            .list-filter-chip:hover { border-color: var(--color-primary); }
            .list-filter-chip:focus-visible { outline: 2px solid var(--color-primary); outline-offset: 2px; }
            .list-filter-chip[aria-pressed="true"] {
                background-color: var(--color-primary);
                border-color: var(--color-primary);
                color: #fff;
            }
            .list-filter-chip--child { font-weight: 600; }
            .list-filter-chip-hint { opacity: .7; font-weight: 400; }
            .list-filter-chip-hint::before { content: "· "; }
            .list-filter-count {
                font-size: .7rem;
                opacity: .7;
                font-variant-numeric: tabular-nums;
            }
            .list-filter-count:not(:empty)::before { content: "("; }
            .list-filter-count:not(:empty)::after { content: ")"; }
            .list-filter-chip.is-empty:not([aria-pressed="true"]) { opacity: .5; }
            .list-filter-groups--collapsed > .list-filter-chip:nth-child(n+11):not([aria-pressed="true"]) { display: none; }
            .list-filter-badge {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-width: 1.25rem;
                height: 1.25rem;
                padding: 0 .3rem;
                border-radius: 9999px;
                font-size: .7rem;
                background-color: var(--color-primary);
                color: #fff;
            }
            .list-filter-badge.hidden { display: none; }
            [data-filter-item].is-filtered-out,
            [data-filter-section].is-filtered-out { display: none !important; }
        </style>
    @endpush
    @push('js')
        <script src="{{ asset('js/list-filter.js') }}?v={{ @filemtime(public_path('js/list-filter.js')) }}" defer></script>
    @endpush
@endonce
