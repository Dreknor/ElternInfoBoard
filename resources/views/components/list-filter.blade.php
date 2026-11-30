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
])

@php
    $children = $options['children'] ?? [];
    $groups = $options['groups'] ?? [];
    $panelId = 'list-filter-panel-'.$scope;
    $groupCollapsed = count($groups) > 10;
@endphp

<div class="list-filter mb-3"
     data-list-filter
     data-scope="{{ $scope }}"
     data-user="{{ auth()->id() }}"
     data-target="{{ $target }}"
     data-singular="{{ $singular }}"
     data-plural="{{ $plural }}">
    <div class="list-filter-bar">
        <button type="button"
                class="list-filter-toggle"
                data-filter-toggle
                aria-expanded="false"
                aria-controls="{{ $panelId }}">
            <i class="fas fa-sliders-h" aria-hidden="true"></i>
            <span>Filter</span>
            <span class="list-filter-badge hidden" data-filter-badge></span>
            <i class="fas fa-chevron-down list-filter-chevron" aria-hidden="true"></i>
        </button>

        <div class="list-filter-active" data-filter-active aria-label="Aktive Filter"></div>

        <span class="list-filter-status" data-filter-status aria-live="polite"></span>
        <button type="button" class="list-filter-reset hidden" data-filter-reset>
            Zurücksetzen
        </button>
    </div>

        <div id="{{ $panelId }}" class="list-filter-panel hidden" data-filter-panel>
            @if(count($children) > 0 || count($groups) > 0 || $personalLabel)
                <div role="group" aria-label="Für wen">
                    <div class="list-filter-heading">Für wen</div>
                    <div class="list-filter-chips">
                        @foreach($children as $child)
                            <button type="button" class="list-filter-chip list-filter-chip--child"
                                    data-filter-chip="child"
                                    data-value="c{{ $child['id'] }}"
                                    data-label="{{ $child['label'] }}"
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
                                    data-label="{{ $personalLabel }}"
                                    aria-pressed="false">
                                <i class="fas fa-user" aria-hidden="true"></i>
                                {{ $personalLabel }}
                                <span class="list-filter-count" data-filter-count></span>
                            </button>
                        @endif
                    </div>

                    @if(count($groups) > 0)
                        <div class="list-filter-chips list-filter-chips--more @if($groupCollapsed) list-filter-groups--collapsed @endif" data-filter-groups-list>
                            @foreach($groups as $group)
                                <button type="button" class="list-filter-chip"
                                        data-filter-chip="group"
                                        data-value="g{{ $group['id'] }}"
                                        data-label="{{ $group['name'] }}"
                                        data-groups="{{ $group['id'] }}"
                                        aria-pressed="false">
                                    {{ $group['name'] }}
                                    <span class="list-filter-count" data-filter-count></span>
                                </button>
                            @endforeach
                        </div>
                        @if($groupCollapsed)
                            <button type="button" class="list-filter-more" data-filter-groups-more style="color: var(--color-primary);">
                                Alle {{ count($groups) }} Gruppen zeigen
                            </button>
                        @endif
                    @endif
                </div>
            @endif

            @if(count($kinds) > 0)
                <div role="group" aria-label="{{ $kindsLabel }}">
                    <div class="list-filter-heading">{{ $kindsLabel }}</div>
                    <div class="list-filter-chips">
                        @foreach($kinds as $value => $label)
                            <button type="button" class="list-filter-chip"
                                    data-filter-chip="kind"
                                    data-value="{{ $value }}"
                                    data-label="{{ $label }}"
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
                    <div class="list-filter-chips">
                        @foreach(['' => 'Alle', 'this-week' => 'Diese Woche', 'next-week' => 'Nächste Woche', 'this-month' => 'Dieser Monat', 'next-month' => 'Nächster Monat'] as $value => $label)
                            <button type="button" class="list-filter-chip"
                                    data-filter-chip="period"
                                    data-value="{{ $value }}"
                                    data-label="{{ $label }}"
                                    aria-pressed="{{ $value === '' ? 'true' : 'false' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

</div>

<div class="list-filter-empty hidden" data-filter-empty="{{ $scope }}">
    <p>Keine {{ $plural }} passen zu diesem Filter.</p>
    <button type="button" data-filter-reset-external="{{ $scope }}">Filter zurücksetzen</button>
</div>

@once
    @push('css')
        <style>
            .list-filter-bar {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: .5rem;
            }
            .list-filter-toggle {
                display: inline-flex;
                align-items: center;
                gap: .45rem;
                padding: .4rem .8rem;
                border-radius: .5rem;
                font-size: .875rem;
                font-weight: 600;
                border: 1px solid var(--color-card-border);
                background-color: var(--color-card-bg);
                color: var(--color-text-primary);
            }
            .list-filter-toggle:hover { border-color: var(--color-primary); }
            .list-filter-toggle:focus-visible,
            .list-filter-reset:focus-visible,
            .list-filter-pill:focus-visible { outline: 2px solid var(--color-primary); outline-offset: 2px; }
            .list-filter-toggle[aria-expanded="true"] { border-color: var(--color-primary); }
            .list-filter-chevron { font-size: .65rem; opacity: .6; transition: transform .15s; }
            .list-filter-toggle[aria-expanded="true"] .list-filter-chevron { transform: rotate(180deg); }
            .list-filter-active { display: contents; }
            .list-filter-pill {
                display: inline-flex;
                align-items: center;
                gap: .35rem;
                padding: .2rem .35rem .2rem .65rem;
                border-radius: 9999px;
                font-size: .8rem;
                font-weight: 500;
                background-color: color-mix(in srgb, var(--color-primary) 12%, transparent);
                color: var(--color-primary);
            }
            .list-filter-pill > i { font-size: .65rem; padding: .2rem .3rem; border-radius: 9999px; }
            .list-filter-pill:hover > i { background-color: color-mix(in srgb, var(--color-primary) 20%, transparent); }
            .list-filter-status {
                margin-left: auto;
                font-size: .8rem;
                color: var(--color-text-secondary);
            }
            .list-filter-reset {
                font-size: .8rem;
                font-weight: 600;
                color: var(--color-primary);
            }
            .list-filter-reset.hidden { display: none; }
            .list-filter-panel {
                margin-top: .5rem;
                padding: .75rem;
                border-radius: .75rem;
                border: 1px solid var(--color-card-border);
                background-color: var(--color-card-bg);
            }
            .list-filter-panel.hidden { display: none; }
            .list-filter-panel > * + * { margin-top: .75rem; }
            .list-filter-chips { display: flex; flex-wrap: wrap; gap: .375rem; }
            .list-filter-chips--more { margin-top: .375rem; }
            .list-filter-more { margin-top: .25rem; font-size: .75rem; font-weight: 500; }
            .list-filter-empty {
                margin-bottom: .75rem;
                padding: 1.5rem 1rem;
                text-align: center;
                border-radius: .75rem;
                border: 1px dashed var(--color-card-border);
                background-color: var(--color-card-bg);
            }
            .list-filter-empty.hidden { display: none; }
            .list-filter-empty p { margin: 0 0 .5rem; font-size: .875rem; font-weight: 500; color: var(--color-text-secondary); }
            .list-filter-empty button { font-size: .875rem; font-weight: 600; color: var(--color-primary); }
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
