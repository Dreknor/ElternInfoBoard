@extends('layouts.auth')

@section('title', 'E-Mail-Zusammenfassung abbestellen')

@section('brand')
    <div class="lg-info">
        <div class="lg-info-icon"><i class="fas fa-envelope-open-text"></i></div>
        <div>
            <strong>E-Mail-Zusammenfassung</strong>
            <span>Betrifft nur die Zusammenfassung per E-Mail. Board, App-Benachrichtigungen und dringende Nachrichten bleiben unverändert.</span>
        </div>
    </div>
@endsection

@section('content')

    @if ($done)
        <h2 class="lg-heading">Erledigt</h2>
        <div role="status" class="lg-alert lg-alert--success">
            <i class="fas fa-check-circle lg-alert-icon"></i>
            <span style="flex:1">
                @switch($outcome)
                    @case(\App\Services\Notifications\NewsDigestUnsubscribe::SWITCHED_TO_WEEKLY)
                        Sie erhalten die Zusammenfassung ab jetzt nur noch wöchentlich.
                        @break
                    @case(\App\Services\Notifications\NewsDigestUnsubscribe::DISABLED)
                    @case(\App\Services\Notifications\NewsDigestUnsubscribe::ALREADY_DISABLED)
                        Sie erhalten keine Zusammenfassung mehr per E-Mail.
                        @break
                    @default
                        Sie erhalten die Zusammenfassung bereits nur wöchentlich. Seltener ist an dieser Schule nicht vorgesehen.
                @endswitch
            </span>
        </div>
    @else
        <h2 class="lg-heading">Zusammenfassung abbestellen?</h2>
        <p class="lg-sub">
            Hallo {{ $user->name }},
            @switch($outcome)
                @case(\App\Services\Notifications\NewsDigestUnsubscribe::SWITCHED_TO_WEEKLY)
                    Sie erhalten die Zusammenfassung derzeit täglich. Möchten Sie sie stattdessen nur noch wöchentlich erhalten?
                    @break
                @case(\App\Services\Notifications\NewsDigestUnsubscribe::DISABLED)
                    möchten Sie die wöchentliche Zusammenfassung per E-Mail abbestellen? Neue Nachrichten sehen Sie weiterhin im Board und in der App.
                    @break
                @case(\App\Services\Notifications\NewsDigestUnsubscribe::ALREADY_DISABLED)
                    Sie erhalten bereits keine Zusammenfassung per E-Mail.
                    @break
                @default
                    Sie erhalten die Zusammenfassung bereits nur wöchentlich. Ganz abbestellen lässt sie sich an dieser Schule nicht, damit keine wichtigen Informationen verloren gehen.
            @endswitch
        </p>

        @if (in_array($outcome, [\App\Services\Notifications\NewsDigestUnsubscribe::SWITCHED_TO_WEEKLY, \App\Services\Notifications\NewsDigestUnsubscribe::DISABLED], true))
            <form method="POST" action="{{ request()->fullUrl() }}" class="lg-form">
                <button type="submit" class="lg-btn lg-btn--primary">
                    <i class="fas fa-check"></i>
                    {{ $outcome === \App\Services\Notifications\NewsDigestUnsubscribe::SWITCHED_TO_WEEKLY ? 'Auf wöchentlich umstellen' : 'Zusammenfassung abbestellen' }}
                </button>
            </form>
        @endif
    @endif

    <div class="lg-back">
        <a href="{{ url('/einstellungen') }}" class="lg-link">
            <i class="fas fa-sliders-h"></i>
            Alle Benachrichtigungseinstellungen (Anmeldung nötig)
        </a>
    </div>
@endsection
