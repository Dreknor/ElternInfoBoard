@extends('layouts.app')
@section('title') - Alle Termine @endsection

@section('content')
<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2 class="text-2xl font-bold" style="color: var(--color-text-primary);">
                    <i class="far fa-calendar-alt" style="color: var(--color-widget-success-from);"></i> Alle Termine
                </h2>
                <div>
                    <a href="{{ url('/') }}" class="btn btn-outline-primary">
                        <i class="fas fa-arrow-left"></i> Zurück zum Dashboard
                    </a>
                    @can('edit termin')
                        <a href="{{ url('/termine/create') }}" class="btn btn-success">
                            <i class="fas fa-plus"></i> Neuer Termin
                        </a>
                    @endcan
                </div>
            </div>
        </div>
    </div>

    @if(($hiddenCount ?? 0) > 0 || ($showHidden ?? false))
        <div class="row mb-3">
            <div class="col-12 d-flex align-items-center justify-content-between">
                <span style="color: var(--color-text-secondary);">
                    <i class="far fa-eye-slash"></i>
                    {{ $hiddenCount == 1 ? '1 Termin ausgeblendet' : $hiddenCount.' Termine ausgeblendet' }}
                </span>
                @if($showHidden)
                    <a href="{{ url('/termine') }}" class="btn btn-sm btn-outline-secondary">Ausgeblendete verbergen</a>
                @else
                    <a href="{{ url('/termine?ausgeblendet=1') }}" class="btn btn-sm btn-outline-secondary">Ausgeblendete anzeigen</a>
                @endif
            </div>
        </div>
    @endif

    @if($termine && count($termine) > 0)
        <div class="row">
            <div class="col-12">
                <x-list-filter scope="termine"
                               target="#termine-liste"
                               :options="$filterOptions"
                               :kinds="['mehrtaegig' => 'Mehrtägig', 'reinigung' => 'Mein Reinigungsdienst']"
                               kinds-label="Art"
                               :periods="true"
                               personal-label="Persönlich (ohne Gruppe)"
                               singular="Termin"
                               plural="Termine"
                               search-placeholder="Termine durchsuchen …" />
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <div class="rounded-lg shadow-lg overflow-hidden" id="termine-liste" style="background-color: var(--color-card-bg)">
                <div class="p-4">
                    @if($termine && count($termine) > 0)
                        @php
                            $terminsByMonth = $termine->groupBy(function($termin) {
                                return $termin->start->format('Y-m');
                            });
                        @endphp

                        @foreach($terminsByMonth as $month => $monthTermine)
                            <div class="mb-4" data-filter-section>
                                <h4 class="text-lg font-bold mb-3 pb-2" style="color: var(--color-text-primary); border-bottom: 1px solid var(--color-card-border);">
                                    <i class="far fa-calendar"></i>
                                    {{ \Carbon\Carbon::parse($month.'-01')->locale('de')->isoFormat('MMMM YYYY') }}
                                </h4>
                                <div class="space-y-3">
                                    @foreach($monthTermine as $termin)
                                        @php
                                            $isMultiDay = $termin->ende && $termin->start->format('Y-m-d') != $termin->ende->format('Y-m-d');
                                            $isHidden = $termin->exists && in_array($termin->id, $hiddenIds ?? []);
                                        @endphp
                                        <div {{ \App\Support\ListFilter::terminAttributes($termin) }}
                                             class="p-4 rounded-lg hover:shadow-md transition-all duration-200 @if($isHidden) termin-hidden @endif"
                                             style="border: 1px solid {{ $isMultiDay ? 'var(--color-widget-warning-from)' : 'var(--color-card-border)' }};
                                                    background: {{ $isMultiDay ? 'var(--color-widget-body-bg)' : 'var(--color-card-bg)' }};">
                                            <div class="row">
                                                <div class="col-md-2 text-center mb-3 mb-md-0">
                                                    <div class="d-inline-block" style="min-width: 80px;">
                                                        <div class="text-white rounded-t px-3 py-1"
                                                             style="background: {{ $isMultiDay ? 'var(--color-widget-warning-from)' : 'var(--color-widget-success-from)' }};">
                                                            <small class="font-bold">{{ $termin->start->format('M') }}</small>
                                                        </div>
                                                        <div class="rounded-b px-3 py-2"
                                                             style="background: var(--color-card-bg); border: 1px solid var(--color-card-border);">
                                                            <span class="text-3xl font-bold" style="color: var(--color-text-primary);">{{ $termin->start->format('d') }}</span>
                                                        </div>
                                                        <small class="d-block mt-1" style="color: var(--color-text-secondary);">
                                                            {{ $termin->start->locale('de')->isoFormat('dddd') }}
                                                        </small>
                                                    </div>
                                                    @if($isMultiDay)
                                                    -
                                                    <div class="d-inline-block" style="min-width: 80px;">
                                                        <div class="text-white rounded-t px-3 py-1" style="background: var(--color-widget-warning-from);">
                                                            <small class="font-bold">{{ $termin->ende->format('M') }}</small>
                                                        </div>
                                                        <div class="rounded-b px-3 py-2"
                                                             style="background: var(--color-card-bg); border: 1px solid var(--color-card-border);">
                                                            <span class="text-3xl font-bold" style="color: var(--color-text-primary);">{{ $termin->ende->format('d') }}</span>
                                                        </div>
                                                        <small class="d-block mt-1" style="color: var(--color-text-secondary);">
                                                            {{ $termin->ende->locale('de')->isoFormat('dddd') }}
                                                        </small>
                                                    </div>
                                                    @endif
                                                </div>
                                                <div class="col-md-10">
                                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                                        <h5 class="font-bold mb-0" style="color: var(--color-text-primary);">
                                                            {{ $termin->terminname }}
                                                            @if($isMultiDay)
                                                                <span class="badge badge-warning ml-2" title="Mehrtägiger Termin">
                                                                    <i class="fas fa-calendar-week"></i> Mehrtägig
                                                                </span>
                                                            @endif
                                                            @if($termin->sourceUrl)
                                                                <span class="badge badge-warning ml-2" title="Ihr Reinigungsdienst"><i class="fas fa-broom"></i> Ihr Einsatz</span>
                                                            @endif
                                                            @if(auth()->user()->can('view all') && ($termin->public ?? false))
                                                                <span class="badge badge-success ml-2" title="Dieser Termin ist öffentlich">Öffentlich</span>
                                                            @endif
                                                        </h5>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <!-- Calendar Links -->
                                                            <a href="{{$termin->link(auth()->user()?->calendar_prefix)->ics()}}"
                                                               class="btn btn-sm btn-outline-secondary"
                                                               title="ICS-Download für Apple und Windows">
                                                                <img src="{{asset('img/ics-icon.png')}}" style="width: 16px; height: 16px;" alt="ICS">
                                                            </a>
                                                            <a href="{{$termin->link(auth()->user()?->calendar_prefix)->google()}}"
                                                               class="btn btn-sm btn-outline-secondary"
                                                               target="_blank"
                                                               title="Google-Kalender-Link">
                                                                <img src="{{asset('img/icon-google-cal.png')}}" style="width: 16px; height: 16px;" alt="Google Calendar">
                                                            </a>

                                                            @if($termin->exists && ! $termin->sourceUrl)
                                                                <form method="post" action="{{ url('/termine/'.$termin->id.'/ausblenden') }}" class="d-inline mb-0">
                                                                    @csrf
                                                                    @if($isHidden)
                                                                        @method('delete')
                                                                        <button type="submit" class="btn btn-sm btn-outline-secondary" title="Termin wieder anzeigen">
                                                                            <i class="far fa-eye"></i> <span class="d-none d-md-inline">Wieder anzeigen</span>
                                                                        </button>
                                                                    @else
                                                                        <button type="submit" class="btn btn-sm btn-outline-secondary" title="Termin ausblenden – gilt auch in der App und im Kalender-Abo">
                                                                            <i class="far fa-eye-slash"></i>
                                                                        </button>
                                                                    @endif
                                                                </form>
                                                            @endif

                                                            @if($termin->sourceUrl)
                                                                <a href="{{ $termin->sourceUrl }}" class="btn btn-sm btn-outline-primary" title="Zum Reinigungsplan">
                                                                    <i class="fas fa-broom"></i>
                                                                </a>
                                                            @else
                                                                @can('edit termin')
                                                                    <a href="{{ url('/termine/'.$termin->id.'/edit') }}" class="btn btn-sm btn-outline-primary">
                                                                        <i class="fas fa-edit"></i>
                                                                    </a>
                                                                @endcan
                                                            @endif
                                                        </div>
                                                    </div>

                                                    <div class="row mt-3">
                                                        <div class="col-md-6 mb-2">
                                                            <p class="mb-0" style="color: var(--color-text-secondary);">
                                                                @php
                                                                    $isMultiDay = $termin->ende && $termin->start->format('Y-m-d') != $termin->ende->format('Y-m-d');
                                                                    $daysDiff = $isMultiDay ? $termin->start->diffInDays($termin->ende) + 1 : 0;
                                                                @endphp

                                                                @if($isMultiDay)
                                                                    <i class="fas fa-calendar-week" style="color: var(--color-widget-primary-from);"></i>
                                                                    <strong>Zeitraum:</strong>
                                                                    {{ $termin->start->locale('de')->isoFormat('D. MMM') }}
                                                                    @if(!$termin->fullDay)
                                                                        {{ $termin->start->format('H:i') }}
                                                                    @endif
                                                                    -
                                                                    {{ $termin->ende->locale('de')->isoFormat('D. MMM') }}
                                                                    @if(!$termin->fullDay)
                                                                        {{ $termin->ende->format('H:i') }}
                                                                    @endif
                                                                    <span class="badge badge-info ml-2">{{ floor($daysDiff) }} Tage</span>
                                                                @elseif($termin->fullDay)
                                                                    <i class="far fa-calendar" style="color: var(--color-widget-primary-from);"></i>
                                                                    <strong>Ganztägig</strong>
                                                                @else
                                                                    <i class="far fa-clock" style="color: var(--color-widget-primary-from);"></i>
                                                                    <strong>Uhrzeit:</strong> {{ $termin->start->format('H:i') }} Uhr
                                                                    @if($termin->ende && $termin->start->format('Y-m-d') == $termin->ende->format('Y-m-d'))
                                                                        - {{ $termin->ende->format('H:i') }} Uhr
                                                                    @endif
                                                                @endif
                                                            </p>
                                                        </div>

                                                        @if($termin->exists && $termin->recipientUsers->isNotEmpty() && auth()->user()->can('edit termin'))
                                                            <div class="col-md-6 mb-2">
                                                                <p class="mb-0" style="color: var(--color-text-secondary);">
                                                                    <i class="fas fa-user" style="color: var(--color-widget-accent-from);"></i>
                                                                    <strong>Personen:</strong>
                                                                    @foreach($termin->recipientUsers as $person)
                                                                        <span class="badge badge-secondary">{{ $person->name }}</span>
                                                                    @endforeach
                                                                </p>
                                                            </div>
                                                        @endif

                                                        @if($termin->groups && count($termin->groups) > 0 && auth()->user()->can('edit termin'))
                                                            <div class="col-md-6 mb-2">
                                                                <p class="mb-0" style="color: var(--color-text-secondary);">
                                                                    <i class="fas fa-users" style="color: var(--color-widget-accent-from);"></i>
                                                                    <strong>Gruppen:</strong>
                                                                    @foreach($termin->groups as $group)
                                                                        <span class="badge badge-secondary">{{ $group->name }}</span>
                                                                    @endforeach
                                                                </p>
                                                            </div>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    @else
                        <div class="text-center py-5">
                            <i class="far fa-calendar-alt" style="font-size: 4rem; color: var(--color-text-muted)"></i>
                            <p class="mt-3 text-lg" style="color: var(--color-text-muted)">Keine Termine vorhanden</p>
                            @can('create termine')
                                <a href="{{ url('/termin/create') }}" class="btn btn-success mt-3">
                                    <i class="fas fa-plus"></i> Ersten Termin erstellen
                                </a>
                            @endcan
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('css')
<style>
    .termin-hidden {
        opacity: 0.55;
    }
    .space-y-3 > * + * {
        margin-top: 0.75rem;
    }
</style>
@endsection
