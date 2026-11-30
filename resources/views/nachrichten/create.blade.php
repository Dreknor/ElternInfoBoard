@extends('layouts.app')

{{--
    „Neue Mitteilung“ – neue Standardansicht (Mockup „Neue Mitteilung – Entwurf 3“).
    Sendet dieselben Felder wie die klassische Ansicht (nachrichten/create_classic.blade.php).
    Wer möchte, wechselt über „Klassische Ansicht“ dauerhaft zurück (UserPostEditorController).
--}}

@php
    $canRelease = auth()->user()->can('release posts');
    $canUrgent = auth()->user()->can('send urgent message');
    $canPolls = auth()->user()->can('create polls');
    $reactDefault = old('reactable', config('app.enable_reactions') ? 1 : 0);
    $rmOld = (string) old('rueckmeldung', '0');

    $rmMain = [
        '0' => ['Keine Rückmeldung', 'Nur informieren.', null],
        'abfrage' => ['Abfrage', 'Eigene Fragen mit Antwortoptionen.', 'Abfrage einrichten'],
        'terminliste' => ['Terminliste', 'Eltern buchen Termine aus einer bestehenden Terminliste.', 'Terminliste einrichten'],
    ];
    // Text-Rückmeldungen speichert RueckmeldungenController::store() nur mit „manage rueckmeldungen“
    if (auth()->user()->can('manage rueckmeldungen')) {
        $rmMain['email'] = ['Text (E-Mail)', 'Freie Antwort, kommt per E-Mail an.', 'Text-Rückmeldung einrichten'];
    }
    if ($canPolls) {
        $rmMain['poll'] = ['Umfrage (anonym)', 'Abstimmung, Sie sehen nur das Ergebnis.', 'Umfrage einrichten'];
    }
    $rmMore = [
        'commentable' => 'Diskussion',
        'bild' => 'Öffentliches Bild',
        'bild_commentable' => 'Öffentliches Bild (kommentierbar)',
    ];
    $step2Labels = collect($rmMain)->filter(fn ($r) => $r[2] !== null)->map(fn ($r) => $r[2]);
    $rmNames = collect($rmMain)->map(fn ($r) => $r[0])->merge($rmMore);
@endphp

@section('content')
<script>
        window.postEditor ??= function (config) {
            return {
                config: config,
                init() {
                    this.$nextTick(() => this.sync());
                },
                values(name) {
                    return Array.from(this.$el.querySelectorAll('[name="' + name + '"]'))
                        .filter(el => !el.disabled && (!['checkbox', 'radio'].includes(el.type) || el.checked))
                        .map(el => el.value);
                },
                last(name, fallback = '') {
                    const all = this.values(name);
                    return all.length ? all[all.length - 1] : fallback;
                },
                // Zustand
                rm: '0', receipt: false, scope: 'family', deadline: '', released: '0', zielgruppe: 'eltern',
                confidential: false, urgent: false, react: true, groupNames: [], personNames: [], persons: 0,
                get studentOnly() { return this.zielgruppe === config.studentOnlyValue; },
                get step2() { return this.studentOnly ? '' : (config.step2[this.rm] || ''); },
                get rmName() { return this.studentOnly ? 'keine (nur Schüler)' : (config.rmNames[this.rm] || 'Keine Rückmeldung'); },
                get recipientNames() { return this.groupNames.concat(this.personNames); },
                get recipientShort() {
                    const all = this.recipientNames;
                    if (!all.length) return 'noch niemand ausgewählt';
                    return all.slice(0, 3).join(', ') + (all.length > 3 ? ' und ' + (all.length - 3) + ' weitere' : '');
                },
                get audienceLabel() { return config.audienceLabels[this.zielgruppe] || 'Eltern'; },
                get visibleFrom() {
                    if (!config.canRelease) return 'nach Freigabe (Personen mit Freigaberecht)';
                    return this.released === '1' ? 'sofort' : 'wenn Sie ihn freigeben';
                },
                get deadlineLabel() {
                    if (!this.deadline) return 'Archivdatum';
                    const m = this.deadline.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})/);
                    return m ? m[3] + '.' + m[2] + '. ' + m[4] + ' Uhr' : this.deadline;
                },
                get urgentActive() { return config.canUrgent && this.urgent && !this.studentOnly; },
                get urgentWaitsForRelease() { return !(config.canRelease && this.released === '1'); },
                get mailSummary() {
                    if (this.studentOnly) return 'keine (nur Schüler)';
                    if (!this.urgentActive) return 'keine Sofort-Mail, nur die üblichen Benachrichtigungen';
                    const when = [];
                    if (this.step2) when.push('nach Schritt 2');
                    if (this.urgentWaitsForRelease) when.push('nach Freigabe');
                    return 'dringend an ' + this.persons + ' Personen' + (when.length ? ', ' + when.join(' und ') : ', sofort beim Speichern');
                },
                get submitLabel() {
                    if (this.urgentActive) return this.step2 ? 'Dringend vormerken und weiter' : (this.urgentWaitsForRelease ? 'Dringend vormerken' : 'Dringend versenden');
                    return this.step2 ? 'Speichern und weiter' : 'Speichern';
                },
                sync() {
                    const form = this.$el;
                    this.rm = this.last('rueckmeldung', '0');
                    this.receipt = this.last('read_receipt', '0') === '1';
                    this.scope = this.last('read_receipt_scope', 'family');
                    this.deadline = this.last('read_receipt_deadline', '');
                    this.released = this.last('released', '0');
                    this.zielgruppe = this.last('zielgruppe', 'eltern');
                    this.confidential = this.last('confidential', '0') === '1';
                    this.urgent = this.last('urgent', '0') === '1';
                    this.react = this.last('reactable', '0') === '1';

                    const groupIds = this.values('gruppen[]');
                    this.groupNames = Array.from(form.querySelectorAll('input[name="gruppen[]"]:checked'))
                        .map(el => (el.closest('label')?.innerText || '').trim()).filter(Boolean);
                    const personInputs = Array.from(form.querySelectorAll('input[name="personen[]"]'));
                    this.personNames = personInputs.map(el => (el.parentElement?.querySelector('span[x-text]')?.innerText || '').trim()).filter(Boolean);

                    const ids = new Set(personInputs.map(el => String(el.value)));
                    groupIds.forEach(id => (config.groupMembers[id] || []).forEach(u => ids.add(String(u))));
                    this.persons = ids.size;

                },
            };
        };
</script>
<div class="pe"
     x-data="postEditor({
              canRelease: @js($canRelease),
              canUrgent: @js($canUrgent),
              studentOnlyValue: @js(\App\Support\StudentAccounts::ZIELGRUPPE_SCHUELER),
              audienceLabels: @js(\App\Support\AudienceField::LABELS),
              step2: @js($step2Labels),
              rmNames: @js($rmNames),
              groupMembers: @js($groupMembers ?? (object) []),
          })"
>
    <div class="pe-head">
        <div>
            <p class="pe-muted pe-small">Nachrichten › Neue Mitteilung</p>
            <h1 class="pe-title">Neue Mitteilung verfassen</h1>
        </div>
        <div class="pe-head-right">
            <ol class="pe-steps" aria-label="Ablauf" x-show="step2" x-cloak>
                <li class="pe-step pe-step-on"><span class="pe-step-dot">1</span>Mitteilung</li>
                <li class="pe-step-line" aria-hidden="true"></li>
                <li class="pe-step"><span class="pe-step-dot pe-step-dot-next">2</span><span x-text="step2"></span></li>
            </ol>
            <form action="{{ url('einstellungen/beitragsansicht') }}" method="post" class="pe-switch">
                @csrf
                @method('PUT')
                <input type="hidden" name="post_editor" value="{{ \App\Support\PostEditorPreference::CLASSIC }}">
                <button type="submit" class="pe-link">Zur klassischen Ansicht</button>
            </form>
        </div>
    </div>

    @if ($errors->any())
        <div class="pe-alert pe-alert-danger" role="alert">
            <ul class="pe-list">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif


    <form action="{{ url('/posts') }}" method="post" enctype="multipart/form-data" id="nachrichtenForm" class="pe-layout"
          @change="sync()" @input.debounce.200ms="sync()" @click="$nextTick(() => sync())">
        @csrf

        <div class="pe-main">

            {{-- Inhalt --}}
            <section class="pe-card" aria-labelledby="pe-inhalt">
                <h2 id="pe-inhalt" class="pe-h2">Inhalt</h2>
                <div class="pe-row">
                    <label class="pe-field pe-grow">
                        <span class="pe-label">Überschrift</span>
                        <input type="text" name="header" value="{{ old('header') }}" maxlength="120" required class="pe-input" placeholder="z. B. Theaterbesuch am 18. Dezember">
                    </label>
                    <label class="pe-field pe-narrow">
                        <span class="pe-label">Typ</span>
                        <select name="type" class="pe-input">
                            @foreach(['info' => 'Info', 'pflicht' => 'Aufgabe – Pflicht', 'wahl' => 'Aufgabe – Wahl', 'image' => 'Bild'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('type', 'info') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="pe-field">
                    <label for="news" class="pe-label">Nachrichtentext</label>
                    <textarea name="news" id="news">{{ old('news') }}</textarea>
                    <p class="pe-hint">Steht ein Datum in Überschrift oder Text, schlägt das Board nach dem Speichern vor, einen Termin anzulegen.</p>
                </div>
                <div class="pe-field">
                    <span class="pe-label">Dateien anfügen</span>
                    <div class="pe-row pe-row-end">
                        <label class="pe-field pe-narrow">
                            <span class="pe-small pe-muted">Datei-Typ</span>
                            <select name="collection" class="pe-input">
                                <option value="files" @selected(old('collection', 'files') === 'files')>Dateien</option>
                                <option value="images" @selected(old('collection') === 'images')>Bilder</option>
                                <option value="header" @selected(old('collection') === 'header')>Header-Bild</option>
                            </select>
                        </label>
                        <label class="pe-drop pe-grow">
                            <i class="fas fa-upload" aria-hidden="true"></i>
                            <span>Dateien auswählen</span>
                            <input type="file" name="files[]" multiple class="pe-file">
                        </label>
                    </div>
                </div>
            </section>

            {{-- Empfänger: unveränderte Auswahl aus der klassischen Ansicht --}}
            <section class="pe-card" aria-label="Empfänger">
                @include('include.formGroups', ['withPersons' => true])
                @include('student.partials.audience-field', ['value' => null])
                @if($canRelease)
                    <div class="pe-sep">
                        <input type="hidden" name="confidential" value="0">
                        <label class="pe-check">
                            <input type="checkbox" name="confidential" value="1" @checked(old('confidential'))>
                            <span><strong>Vertraulich – nur für die gewählten Empfänger.</strong>
                                <span class="pe-muted">Mitarbeiter mit „alle Beiträge sehen“ sehen ihn nicht. Wird nicht an WordPress übertragen und ist kein externes Angebot.</span></span>
                        </label>
                    </div>
                @endif
            </section>

            {{-- Rückmeldung --}}
            <section class="pe-card" aria-labelledby="pe-rm">
                <div>
                    <h2 id="pe-rm" class="pe-h2">Rückmeldung</h2>
                    <p class="pe-muted">Hier wählen Sie nur die Art. Fragen, Termine oder Antworten richten Sie nach dem Speichern in Schritt 2 ein.</p>
                </div>
                <p class="pe-note" x-show="studentOnly" x-cloak>Bei „nur Schüler“ gibt es keine Rückmeldung – Rückmeldungen kommen von Eltern.</p>
                <div x-show="!studentOnly" role="radiogroup" aria-labelledby="pe-rm" class="pe-stack">
                    <div class="pe-grid">
                        @foreach($rmMain as $value => [$title, $desc, $step2])
                            <label class="pe-choice">
                                <input type="radio" name="rueckmeldung" value="{{ $value }}" @checked($rmOld === (string) $value) :disabled="studentOnly">
                                <span class="pe-choice-body">
                                    <span class="pe-choice-title">{{ $title }}</span>
                                    <span class="pe-small pe-muted">{{ $desc }}</span>
                                    <span class="pe-tag">{{ $step2 ? 'weiter in Schritt 2' : 'Voreinstellung' }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    <div class="pe-row pe-row-center">
                        <span class="pe-small pe-muted">Weitere, sofort fertig:</span>
                        @foreach($rmMore as $value => $title)
                            <label class="pe-pill">
                                <input type="radio" name="rueckmeldung" value="{{ $value }}" @checked($rmOld === $value) :disabled="studentOnly">
                                <span>{{ $title }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="pe-hint" x-show="['commentable', 'bild', 'bild_commentable'].includes(rm)" x-cloak>Wird sofort angelegt und endet automatisch am Archivdatum.</p>
                </div>
            </section>

            {{-- Lesebestätigung --}}
            <section class="pe-card" aria-labelledby="pe-lb">
                <div class="pe-row pe-row-between">
                    <div>
                        <h2 id="pe-lb" class="pe-h2">Lesebestätigung anfordern</h2>
                        <p class="pe-muted" x-show="studentOnly" x-cloak>Bei „nur Schüler“ nicht verfügbar.</p>
                        <p class="pe-muted" x-show="!studentOnly">
                            @if($remindReadReceipts)
                                Wer noch nicht bestätigt hat, wird vor Ablauf der Frist automatisch erinnert – sobald der Beitrag freigegeben ist.
                            @else
                                Offene Bestätigungen sehen Sie in der Übersicht des Beitrags.
                            @endif
                        </p>
                    </div>
                    <input type="hidden" name="read_receipt" value="0">
                    <label class="pe-switch-toggle" x-show="!studentOnly">
                        <input type="checkbox" name="read_receipt" value="1" role="switch" aria-labelledby="pe-lb" @checked(old('read_receipt')) :disabled="studentOnly">
                        <span class="pe-switch-track" aria-hidden="true"></span>
                    </label>
                </div>
                <div class="pe-stack" x-show="receipt && !studentOnly" x-cloak>
                    <fieldset class="pe-fieldset">
                        <legend class="pe-label">Lesebestätigung gilt je</legend>
                        <div class="pe-grid pe-grid-3">
                            @foreach(['family' => ['Familie', 'Ein Familienmitglied bestätigt.'], 'person' => ['Person', 'Jede Person bestätigt selbst.'], 'child' => ['Kind', 'Je Kind eine Bezugsperson – auch getrennt lebende Eltern.']] as $value => [$title, $desc])
                                <label class="pe-choice pe-choice-small">
                                    <input type="radio" name="read_receipt_scope" value="{{ $value }}" @checked(old('read_receipt_scope', 'family') === $value)>
                                    <span class="pe-choice-body">
                                        <span class="pe-choice-title">{{ $title }}</span>
                                        <span class="pe-small pe-muted">{{ $desc }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <label class="pe-field pe-narrow">
                        <span class="pe-label">Frist für Lesebestätigung (optional)</span>
                        <input type="datetime-local" name="read_receipt_deadline" value="{{ old('read_receipt_deadline') }}" class="pe-input">
                        <span class="pe-hint">Leer lassen, um das Archivierungsdatum zu verwenden.</span>
                    </label>
                </div>
            </section>

            {{-- Veröffentlichung --}}
            <section class="pe-card" aria-labelledby="pe-ver">
                <h2 id="pe-ver" class="pe-h2">Veröffentlichung</h2>
                <div class="pe-row">
                    <div class="pe-field pe-grow">
                        <span class="pe-label" id="pe-pub">Mitteilung veröffentlichen?</span>
                        @if($canRelease)
                            <div class="pe-row" role="radiogroup" aria-labelledby="pe-pub">
                                <label class="pe-pill pe-pill-lg">
                                    <input type="radio" name="released" value="0" @checked(old('released', '0') == '0')>
                                    <span>später veröffentlichen</span>
                                </label>
                                <label class="pe-pill pe-pill-lg">
                                    <input type="radio" name="released" value="1" @checked(old('released') == '1')>
                                    <span>Ja, sofort</span>
                                </label>
                            </div>
                            <p class="pe-hint" x-text="released === '1' ? 'Der Beitrag ist nach dem Speichern sofort sichtbar und die Empfänger werden benachrichtigt.' : 'Der Beitrag wird gespeichert; Sie geben ihn später selbst frei.'"></p>
                        @else
                            <input type="hidden" name="released" value="0">
                            <div class="pe-locked"><i class="fas fa-lock" aria-hidden="true"></i> durch Leitung veröffentlichen</div>
                            <p class="pe-hint">Alle mit Freigaberecht (z. B. die Schulleitung) werden benachrichtigt und geben den Beitrag frei.</p>
                        @endif
                    </div>
                    <label class="pe-field pe-narrow">
                        <span class="pe-label">Archiv ab</span>
                        <input type="date" name="archiv_ab" class="pe-input" value="{{ old('archiv_ab', \Carbon\Carbon::now()->addWeek()->toDateString()) }}">
                    </label>
                </div>
                <details class="pe-details">
                    <summary class="pe-summary">Darstellung und Weitergabe
                        <span class="pe-muted pe-summary-hint" x-text="[studentOnly ? '' : (react ? 'Reaktionen an' : 'Reaktionen aus')].filter(Boolean).join(' · ')"></span>
                    </summary>
                    <div class="pe-grid pe-grid-tight">
                        <div x-show="!studentOnly">
                            <input type="hidden" name="reactable" value="0">
                            <label class="pe-check"><input type="checkbox" name="reactable" value="1" @checked($reactDefault)> Reaktionen erlauben</label>
                        </div>
                        <div>
                            <input type="hidden" name="no_header" value="0">
                            <label class="pe-check"><input type="checkbox" name="no_header" value="1" @checked(old('no_header'))> Überschrift und Infos ausblenden</label>
                        </div>
                        @if($wp_push)
                            <div x-show="!studentOnly && !confidential">
                                <input type="hidden" name="wp_push" value="0">
                                <label class="pe-check"><input type="checkbox" name="wp_push" value="1" @checked(old('wp_push'))> Auf der Homepage veröffentlichen</label>
                            </div>
                        @endif
                        @if($external == 1)
                            <div x-show="!studentOnly && !confidential">
                                <input type="hidden" name="external" value="0">
                                <label class="pe-check"><input type="checkbox" name="external" value="1" @checked(old('external'))> Externes Angebot</label>
                            </div>
                        @endif
                    </div>
                </details>
            </section>

            {{-- Dringende Nachricht --}}
            @if($canUrgent)
                <section class="pe-card pe-urgent" :class="urgentActive ? 'pe-urgent-on' : ''" aria-labelledby="pe-urg">
                    <div class="pe-row pe-row-between">
                        <div class="pe-row pe-row-start">
                            <i class="fas fa-exclamation-triangle pe-urgent-icon" aria-hidden="true"></i>
                            <div>
                                <h2 id="pe-urg" class="pe-h2 pe-urgent-text">Dringende Nachricht</h2>
                                <p class="pe-urgent-sub" x-show="studentOnly" x-cloak>Bei „nur Schüler“ nicht verfügbar – Schülerkonten erhalten keine E-Mail.</p>
                                <p class="pe-urgent-sub" x-show="!studentOnly">Verschickt eine E-Mail an alle Empfänger. Nur für echte Notfälle.</p>
                            </div>
                        </div>
                        <label class="pe-switch-toggle pe-switch-danger" x-show="!studentOnly">
                            <input type="checkbox" name="urgent" value="1" role="switch" aria-labelledby="pe-urg" :disabled="studentOnly">
                            <span class="pe-switch-track" aria-hidden="true"></span>
                        </label>
                    </div>
                    <div class="pe-stack pe-urgent-body" x-show="urgentActive" x-cloak>
                        <p class="pe-urgent-count">E-Mail an <span x-text="persons"></span> Personen.</p>
                        <ul class="pe-urgent-list">
                            <li>Empfänger: <span x-text="recipientNames.length ? recipientNames.join(', ') : 'noch niemand ausgewählt'"></span>.</li>
                            <li x-show="!urgentWaitsForRelease && !step2">Die E-Mail geht beim Speichern sofort raus.</li>
                            <li x-show="urgentWaitsForRelease"><strong>Die E-Mail geht erst raus, wenn der Beitrag freigegeben ist.</strong> So finden Eltern ihn sofort im Board.</li>
                            <li x-show="step2"><strong>Die E-Mail geht erst raus, wenn Sie Schritt 2 abgeschlossen haben.</strong> So ist die Rückmeldung schon da, wenn Eltern klicken.</li>
                            <li>Sie erhalten eine Versandliste per E-Mail.</li>
                        </ul>
                        <label class="pe-field pe-narrow">
                            <span class="pe-label pe-urgent-text">Passwort zur Bestätigung</span>
                            <input type="password" name="password" autocomplete="new-password" class="pe-input pe-input-danger" :required="urgentActive" :disabled="!urgentActive">
                            <span class="pe-hint pe-urgent-sub">Ist das Passwort falsch, wird nichts gespeichert und nichts versendet.</span>
                        </label>
                    </div>
                </section>
            @endif
        </div>

        {{-- Zusammenfassung --}}
        <aside class="pe-side" aria-label="Zusammenfassung">
            <div class="pe-card pe-sticky">
                <h2 class="pe-h3">Zusammenfassung</h2>
                <dl class="pe-dl">
                    <dt>Empfänger</dt><dd x-text="recipientShort + (persons && @js($canUrgent) ? ' (' + persons + ' Personen)' : '')"></dd>
                    <dt>Sichtbar für</dt><dd x-text="audienceLabel + (confidential ? ', vertraulich' : '')"></dd>
                    <dt>Rückmeldung</dt><dd x-text="rmName + (step2 ? ' – in Schritt 2' : '')"></dd>
                    <dt>Lesebest.</dt><dd x-text="receipt && !studentOnly ? 'je ' + ({family: 'Familie', person: 'Person', child: 'Kind'})[scope] + ', bis ' + deadlineLabel : 'keine'"></dd>
                    <dt>Sichtbar ab</dt><dd x-text="visibleFrom"></dd>
                    <dt>E-Mail</dt><dd :class="urgentActive ? 'pe-urgent-text' : ''" x-text="mailSummary"></dd>
                </dl>
                <p class="pe-note pe-note-info" x-show="step2" x-cloak>Nach dem Speichern geht es weiter zu Schritt 2: <span x-text="step2"></span>.</p>
                <button type="submit" class="pe-submit" :class="urgentActive ? 'pe-submit-danger' : ''" id="submitBtn" x-text="submitLabel">Speichern</button>
            </div>
        </aside>
    </form>
</div>
@endsection

@push('css')
<style>
    .pe { max-width: 1200px; margin: 0 auto; display: flex; flex-direction: column; gap: 1.25rem; color: var(--color-text-primary); }
    .pe [x-cloak] { display: none !important; }
    .pe-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 1rem; }
    .pe-head-right { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; }
    .pe-title { margin: 0; font-size: 1.6rem; font-weight: 700; }
    .pe-muted { color: var(--color-text-secondary); margin: 0; }
    .pe-small { font-size: .82rem; }
    .pe-hint { margin: 0; font-size: .82rem; color: var(--color-text-secondary); }
    .pe-link { background: none; border: 0; padding: .5rem .25rem; color: var(--color-primary); font-weight: 600; cursor: pointer; text-decoration: underline; min-height: 44px; }
    .pe-steps { display: flex; align-items: center; gap: .5rem; margin: 0; padding: 0; list-style: none; font-size: .9rem; }
    .pe-step { display: flex; align-items: center; gap: .5rem; }
    .pe-step-on { font-weight: 600; color: var(--color-primary); }
    .pe-step-dot { width: 26px; height: 26px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-size: .8rem; background: var(--color-primary); color: #fff; }
    .pe-step-dot-next { background: transparent; color: var(--color-primary); border: 2px solid var(--color-primary); }
    .pe-step-line { width: 28px; height: 2px; background: var(--color-card-border); }
    .pe-layout { display: flex; flex-wrap: wrap; gap: 1.25rem; align-items: flex-start; }
    .pe-main { flex: 999 1 600px; min-width: 0; display: flex; flex-direction: column; gap: 1rem; }
    .pe-side { flex: 1 1 300px; min-width: 0; }
    .pe-sticky { position: sticky; top: 1rem; }
    .pe-card { background: var(--color-card-bg, #fff); border: 1px solid var(--color-card-border); border-radius: 14px; padding: 1.35rem; display: flex; flex-direction: column; gap: 1rem; }
    .pe-h2 { margin: 0; font-size: 1.05rem; font-weight: 600; }
    .pe-h3 { margin: 0; font-size: .95rem; font-weight: 600; }
    .pe-row { display: flex; flex-wrap: wrap; gap: .75rem 1rem; }
    .pe-row-end { align-items: flex-end; }
    .pe-row-center { align-items: center; }
    .pe-row-start { align-items: flex-start; flex-wrap: nowrap; }
    .pe-row-between { align-items: center; justify-content: space-between; flex-wrap: nowrap; }
    .pe-stack { display: flex; flex-direction: column; gap: .9rem; }
    .pe-field { display: flex; flex-direction: column; gap: .35rem; }
    .pe-grow { flex: 999 1 300px; }
    .pe-narrow { flex: 1 1 200px; max-width: 340px; }
    .pe-label { font-size: .9rem; font-weight: 600; }
    .pe-input { min-height: 44px; border: 1px solid var(--color-input-border, var(--color-card-border)); background: var(--color-input-bg, #fff); color: var(--color-text-primary); border-radius: 10px; padding: 0 .75rem; font-size: .95rem; width: 100%; box-sizing: border-box; }
    .pe-drop { display: flex; align-items: center; justify-content: center; gap: .5rem; min-height: 64px; border: 1.5px dashed var(--color-card-border); border-radius: 10px; cursor: pointer; color: var(--color-text-secondary); position: relative; padding: .5rem 1rem; }
    .pe-file { font-size: .85rem; max-width: 100%; }
    .pe-sep { border-top: 1px solid var(--color-card-border); padding-top: .9rem; }
    .pe-check { display: flex; align-items: flex-start; gap: .6rem; font-size: .9rem; line-height: 1.45; min-height: 44px; padding-top: .6rem; cursor: pointer; }
    .pe-check input { width: 18px; height: 18px; margin-top: 2px; flex: none; }
    .pe-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: .6rem; }
    .pe-grid-3 { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
    .pe-grid-tight { gap: 0 1.25rem; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); background: var(--color-surface-subtle, rgba(0,0,0,.03)); border-radius: 10px; padding: .5rem 1rem; }
    .pe-choice { position: relative; display: flex; cursor: pointer; }
    .pe-choice input { position: absolute; top: 16px; left: 14px; width: 16px; height: 16px; }
    .pe-choice-body { display: flex; flex-direction: column; gap: .35rem; width: 100%; min-height: 112px; padding: .85rem .85rem .85rem 2.4rem; border: 1px solid var(--color-card-border); border-radius: 12px; }
    .pe-choice-small .pe-choice-body { min-height: 0; }
    .pe-choice input:checked + .pe-choice-body { border: 2px solid var(--color-primary); padding: calc(.85rem - 1px) calc(.85rem - 1px) calc(.85rem - 1px) calc(2.4rem - 1px); background: var(--color-primary-light, rgba(0,0,0,.02)); }
    .pe-choice input:focus-visible + .pe-choice-body, .pe-pill input:focus-visible + span { outline: 2px solid var(--color-primary); outline-offset: 2px; }
    .pe-choice-title { font-weight: 600; font-size: .92rem; }
    .pe-tag { margin-top: auto; font-size: .75rem; font-weight: 600; color: var(--color-primary); }
    .pe-pill { display: inline-flex; cursor: pointer; }
    .pe-pill input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pe-pill span { display: inline-flex; align-items: center; min-height: 40px; padding: 0 .85rem; border: 1px solid var(--color-card-border); border-radius: 10px; font-size: .9rem; }
    .pe-pill-lg span { min-height: 44px; }
    .pe-pill input:checked + span { border: 2px solid var(--color-primary); padding: 0 calc(.85rem - 1px); font-weight: 600; }
    .pe-note { margin: 0; font-size: .9rem; padding: .75rem .9rem; border-radius: 10px; background: var(--color-surface-subtle, rgba(0,0,0,.04)); }
    .pe-note-info { color: var(--color-text-primary); border: 1px solid var(--color-card-border); }
    .pe-fieldset { border: 0; margin: 0; padding: 0; }
    .pe-locked { display: flex; align-items: center; gap: .6rem; min-height: 44px; padding: 0 .9rem; border: 1px solid var(--color-card-border); border-radius: 10px; font-size: .9rem; }
    .pe-details { border-top: 1px solid var(--color-card-border); padding-top: .75rem; }
    .pe-summary { cursor: pointer; font-weight: 600; color: var(--color-primary); min-height: 40px; display: flex; align-items: center; gap: .5rem; }
    .pe-summary-hint { font-weight: 400; }
    .pe-switch-toggle { position: relative; display: inline-flex; flex: none; cursor: pointer; }
    .pe-switch-toggle input { position: absolute; opacity: 0; inset: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; z-index: 1; }
    .pe-switch-track { width: 52px; height: 30px; border-radius: 999px; background: #8a95a2; position: relative; transition: background .15s; }
    .pe-switch-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 24px; height: 24px; border-radius: 999px; background: #fff; box-shadow: 0 1px 2px rgba(0,0,0,.2); transition: left .15s; }
    .pe-switch-toggle input:checked + .pe-switch-track { background: var(--color-primary); }
    .pe-switch-danger input:checked + .pe-switch-track { background: #b42318; }
    .pe-switch-toggle input:checked + .pe-switch-track::after { left: 25px; }
    .pe-switch-toggle input:focus-visible + .pe-switch-track { outline: 2px solid var(--color-primary); outline-offset: 2px; }
    .pe-urgent { border-color: #ecc9c4; }
    .pe-urgent-on { background: #fdf1ef; border: 2px solid #d4544a; }
    .pe-urgent-icon { color: #b42318; font-size: 1.2rem; margin-top: .2rem; }
    .pe-urgent-text { color: #7a1a12; }
    .pe-urgent-sub { color: #5c2a24; margin: 0; font-size: .9rem; }
    .pe-urgent-body { border-top: 1px solid #f1c4bf; padding-top: .9rem; }
    .pe-urgent-count { margin: 0; font-weight: 600; color: #7a1a12; }
    .pe-urgent-list { margin: 0; padding-left: 1.2rem; display: flex; flex-direction: column; gap: .35rem; font-size: .9rem; color: #5c2a24; }
    .pe-input-danger { border: 1.5px solid #d4544a; background: #fff; color: #1c2430; }
    .pe-dl { margin: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: .6rem .9rem; font-size: .9rem; }
    .pe-dl dt { color: var(--color-text-secondary); }
    .pe-dl dd { margin: 0; font-weight: 500; }
    .pe-submit { min-height: 48px; border: 0; border-radius: 10px; color: #fff; font-size: .95rem; font-weight: 600; cursor: pointer; background: var(--color-primary); }
    .pe-submit-danger { background: #b42318; }
    .pe-alert { border-radius: 10px; padding: .75rem 1rem; }
    .pe-alert-danger { background: #fdf1ef; border: 1px solid #d4544a; color: #7a1a12; }
    .pe-list { margin: 0; padding-left: 1.2rem; }
    @media (prefers-color-scheme: dark) {
        :root:not([data-theme="light"]) .pe-urgent-on { background: rgba(180, 35, 24, .12); }
        :root:not([data-theme="light"]) .pe-urgent-text, :root:not([data-theme="light"]) .pe-urgent-sub, :root:not([data-theme="light"]) .pe-urgent-count, :root:not([data-theme="light"]) .pe-urgent-list { color: #f4b4ac; }
    }
</style>
@endpush

@push('js')
    <script src="{{asset('js/plugins/tinymce/jquery.tinymce.min.js')}}"></script>
    <script src="{{asset('js/plugins/tinymce/tinymce.min.js')}}"></script>
    <script src="{{asset('js/plugins/tinymce/langs/de.js')}}"></script>
    <script>
        tinymce.init({
            selector: 'textarea#news',
            lang: 'de',
            height: 380,
            menubar: true,
            plugins: [
                'advlist autolink lists link charmap',
                'searchreplace visualblocks code',
                'insertdatetime table paste code wordcount',
                'contextmenu media textcolor',
            ],
            link_class_list: [
                {title: 'None', value: ''},
                {title: 'Button groß', value: 'btn btn-primary btn-block'},
                {title: 'Button normal', value: 'btn btn-primary'}
            ],
            link_list: [
                {title: 'Listen', value: '{{url('listen')}}'},
                {title: 'Downloads', value: '{{url('files')}}'}
            ],
            toolbar: 'undo redo | formatselect | bold italic | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | removeformat | link | media',
            contextmenu: " link image inserttable | cell row column deletetable",
            @if(auth()->user()->can('use scriptTag'))
            extended_valid_elements : "script[src|async|defer|type|charset]",
            @endif
            setup: function (editor) {
                // TinyMCE schreibt beim Absenden in das Textfeld zurück
                editor.on('change', function () { editor.save(); });
            },
        });

        document.getElementById('nachrichtenForm').addEventListener('submit', function () {
            if (window.tinymce) { tinymce.triggerSave(); }
        });
    </script>
@endpush
