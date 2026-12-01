{{--
    Formular für Umfragen (anlegen und bearbeiten): Titel, Beschreibung, Ende, anonym/namentlich
    und eine oder mehrere Fragen mit je eigenen Antworten und Höchstzahl.
    Parameter: $action, $method ('post'|'put'), $poll (oder null), $submitLabel.
    Hat schon jemand abgestimmt, sind Fragen, Antworten und „anonym/namentlich“ gesperrt.
--}}
@php
    $poll = $poll ?? null;
    $locked = $poll !== null && $poll->votes()->exists();
    $initialQuestions = old('questions')
        ?? ($poll?->questions()->with('options')->get()->map(fn ($q) => [
            'question' => $q->question,
            'max_number' => $q->max_number,
            'options' => $q->options->pluck('option')->all(),
        ])->all())
        ?: [['question' => '', 'max_number' => 1, 'options' => ['', '']]];
    $anonymous = (bool) old('anonymous', $poll?->anonymous ?? true);
    $defaultEnds = $poll?->ends?->format('Y-m-d') ?? ($nachricht ?? $post ?? null)?->archiv_ab?->format('Y-m-d');
@endphp

<form action="{{ $action }}" method="post" class="form form-horizontal"
      x-data="{
          questions: @js(array_values($initialQuestions)),
          addQuestion() { this.questions.push({ question: '', max_number: 1, options: ['', ''] }); },
          removeQuestion(i) { if (this.questions.length > 1) this.questions.splice(i, 1); },
          addOption(q) { q.options.push(''); },
          removeOption(q, j) { if (q.options.length > 2) q.options.splice(j, 1); },
      }">
    @csrf
    @if($method === 'put')
        @method('put')
    @endif

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <div class="form-group">
                <label for="poll_name">Titel</label>
                <input type="text" id="poll_name" class="form-control border-input" name="poll_name" maxlength="240"
                       value="{{ old('poll_name', $poll?->poll_name) }}" required>
            </div>
        </div>
        <div class="col-12">
            <div class="form-group">
                <label for="poll_description">Beschreibung <span class="text-muted">(optional)</span></label>
                <input type="text" id="poll_description" class="form-control border-input" name="description"
                       value="{{ old('description', $poll?->description) }}">
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="form-group">
                <label for="poll_ends">Abstimmen bis</label>
                <input type="date" id="poll_ends" class="form-control border-input" name="ends"
                       value="{{ old('ends', $defaultEnds) }}" required>
            </div>
        </div>
        <div class="col-12 col-md-8">
            <fieldset class="form-group" @disabled($locked)>
                <legend class="col-form-label pt-0" style="font-size: 1rem;">Wer sieht, wer was gewählt hat?</legend>
                <div style="display: flex; flex-direction: column; gap: .25rem;">
                    <label style="display: flex; align-items: flex-start; gap: .5rem; margin-bottom: .25rem;">
                        <input type="radio" name="anonymous" value="1" @checked($anonymous) class="mt-1">
                        <span><strong>Anonym</strong> – niemand, auch nicht Sie. Gespeichert wird nur, wie oft jede Antwort gewählt wurde.</span>
                    </label>
                    <label style="display: flex; align-items: flex-start; gap: .5rem;">
                        <input type="radio" name="anonymous" value="0" @checked(! $anonymous) class="mt-1">
                        <span><strong>Namentlich</strong> – Sie sehen, wer was gewählt hat. Eltern sehen das vor dem Abstimmen.</span>
                    </label>
                </div>
            </fieldset>
        </div>
    </div>

    @if($locked)
        <div class="alert alert-info">
            Es wurde bereits abgestimmt. Titel, Beschreibung und Ende lassen sich noch ändern, Fragen und Antworten nicht mehr.
        </div>
    @endif

    <fieldset @disabled($locked)>
        <legend style="font-size: 1.05rem; font-weight: 600;">Fragen</legend>
        <template x-for="(q, i) in questions" :key="i">
            <div class="card mb-3" style="border-color: var(--color-card-border);">
                <div class="card-body">
                    <div style="display: flex; flex-wrap: wrap; align-items: flex-end; gap: .5rem; margin-bottom: .5rem;">
                        <label class="mb-0" style="flex: 1 1 16rem; min-width: 0;">
                            <span class="d-block font-weight-bold" x-text="'Frage ' + (i + 1)"></span>
                            <input type="text" class="form-control" maxlength="240" required
                                   :name="'questions[' + i + '][question]'" x-model="q.question">
                        </label>
                        <label class="mb-0" style="flex: 0 1 12rem;">
                            <span class="d-block">Höchstens … Antworten</span>
                            <input type="number" min="1" class="form-control" required
                                   :max="q.options.length" :name="'questions[' + i + '][max_number]'" x-model.number="q.max_number">
                        </label>
                        <button type="button" class="btn btn-outline-danger" x-show="questions.length > 1"
                                @click="removeQuestion(i)" :aria-label="'Frage ' + (i + 1) + ' entfernen'">
                            <i class="fas fa-trash" aria-hidden="true"></i>
                        </button>
                    </div>
                    <ul class="list-group">
                        <template x-for="(o, j) in q.options" :key="j">
                            <li class="list-group-item" style="display: flex; gap: .5rem; align-items: center;">
                                <input type="text" class="form-control" maxlength="240"
                                       :required="j < 2"
                                       :aria-label="'Frage ' + (i + 1) + ', Antwort ' + (j + 1)"
                                       :name="'questions[' + i + '][options][]'" x-model="q.options[j]">
                                <button type="button" class="btn btn-sm btn-outline-secondary" x-show="q.options.length > 2"
                                        @click="removeOption(q, j)" :aria-label="'Antwort ' + (j + 1) + ' entfernen'">
                                    <i class="fas fa-times" aria-hidden="true"></i>
                                </button>
                            </li>
                        </template>
                        <li class="list-group-item">
                            <button type="button" class="btn btn-link p-0" @click="addOption(q)">
                                <i class="fa fa-plus-circle" aria-hidden="true"></i> weitere Antwort
                            </button>
                        </li>
                    </ul>
                    <small class="form-text text-muted">Eltern müssen jede Frage beantworten – mit mindestens einer und höchstens der angegebenen Zahl an Antworten.</small>
                </div>
            </div>
        </template>
        <button type="button" class="btn btn-outline-primary mb-3" @click="addQuestion()">
            <i class="fa fa-plus" aria-hidden="true"></i> weitere Frage
        </button>
    </fieldset>

    <button type="submit" class="btn btn-primary btn-block">{{ $submitLabel }}</button>
</form>
