{{-- Rückmeldung beenden bzw. wieder aktivieren (Bearbeiten-Seite einer Nachricht) --}}
<div class="card mt-3" id="rueckmeldungBeendenCard" style="border-color: var(--color-widget-primary-border);">
    <div class="card-body">
        @if($post->rueckmeldung->isBeendet())
            <div class="row align-items-center">
                <div class="col-md-8">
                    <p class="mb-1 font-weight-bold">
                        <i class="fas fa-ban mr-1"></i>
                        Diese Rückmeldung ist beendet.
                    </p>
                    <p class="mb-0 text-muted small">
                        Beendet am {{ $post->rueckmeldung->beendet_am->format('d.m.Y H:i') }}@if($post->rueckmeldung->beendetVon) von {{ $post->rueckmeldung->beendetVon->name }}@endif.
                        Eltern sehen den Hinweis „Diese Rückmeldung wird nicht mehr benötigt“ und erhalten keine Erinnerungen.
                        Abgegebene Antworten bleiben erhalten.
                    </p>
                </div>
                <div class="col-md-4">
                    <form method="post" action="{{ url('rueckmeldung/'.$post->rueckmeldung->id.'/reaktivieren') }}"
                          class="rueckmeldung-beenden-form"
                          data-confirm-title="Rückmeldung wieder aktivieren?"
                          data-confirm-text="Es gilt wieder die ursprüngliche Frist ({{ $post->rueckmeldung->ende?->format('d.m.Y') }})."
                          data-confirm-button="Wieder aktivieren">
                        @csrf
                        @method('put')
                        <button type="submit" class="btn btn-primary btn-block">
                            <i class="fas fa-redo mr-1"></i>
                            Wieder aktivieren
                        </button>
                    </form>
                </div>
            </div>
        @else
            <div class="row align-items-center">
                <div class="col-md-8">
                    <p class="mb-1 font-weight-bold">Rückmeldung nicht mehr nötig?</p>
                    <p class="mb-0 text-muted small">
                        Beenden blendet das Antwortformular aus und stoppt Erinnerungen.
                        Abgegebene Antworten bleiben erhalten und können weiterhin ausgewertet werden.
                    </p>
                </div>
                <div class="col-md-4">
                    <form method="post" action="{{ url('rueckmeldung/'.$post->rueckmeldung->id.'/beenden') }}"
                          class="rueckmeldung-beenden-form"
                          data-confirm-title="Rückmeldung wirklich beenden?"
                          data-confirm-text="Eltern können nicht mehr antworten und werden nicht mehr erinnert. Abgegebene Antworten bleiben erhalten."
                          data-confirm-button="Rückmeldung beenden">
                        @csrf
                        @method('put')
                        <button type="submit" class="btn btn-warning btn-block">
                            <i class="fas fa-ban mr-1"></i>
                            Rückmeldung beenden
                        </button>
                    </form>
                </div>
            </div>
        @endif
    </div>
</div>
