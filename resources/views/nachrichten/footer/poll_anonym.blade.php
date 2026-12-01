@if(!is_null($nachricht->poll))
    @php
        $poll = $nachricht->poll;
        $pollService = app(\App\Services\PollService::class);
        \App\Services\PollService::ensureQuestions($poll);
        $pollQuestions = $poll->questions()->with('options')->get();
        $pollVotes = $poll->votes()->count();
        $pollHasVoted = auth()->check() && $poll->hasVoted(auth()->id());
        $pollShowResults = ($pollHasVoted || $poll->hasEnded() || (int) $poll->author_id === auth()->id()) && $pollVotes > 0;
        $pollNames = $pollService->canSeeNames($poll, auth()->user()) ? $pollService->namesByOption($poll) : collect();
    @endphp
    <div class="border-t border-gray-200 bg-gradient-to-br from-blue-50 to-indigo-50">
        <div class="bg-white rounded-lg shadow-sm overflow-hidden m-4">
            <div class="bg-gradient-to-r from-blue-600 to-indigo-600 px-4 py-4 md:px-6">
                <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-2 mb-3">
                    <h5 class="text-lg md:text-xl font-bold text-white mb-0">
                        <i class="fas fa-poll mr-2" aria-hidden="true"></i>
                        {{ $poll->poll_name }}
                    </h5>
                    <div class="flex flex-wrap gap-2">
                        <span class="inline-flex items-center px-3 py-1.5 bg-white/20 rounded-lg text-white text-sm font-medium">
                            <i class="fas {{ $poll->anonymous ? 'fa-user-secret' : 'fa-user' }} mr-2" aria-hidden="true"></i>
                            {{ $poll->anonymous ? 'anonym' : 'namentlich' }}
                        </span>
                        <span class="inline-flex items-center px-3 py-1.5 bg-white/20 rounded-lg text-white text-sm font-medium">
                            <i class="far fa-clock mr-2" aria-hidden="true"></i>
                            @if(! $poll->hasEnded())
                                Endet am {{ $poll->ends->format('d.m.Y') }}
                            @else
                                Endete am {{ $poll->ends->format('d.m.Y') }}
                            @endif
                        </span>
                    </div>
                </div>

                @if($poll->description)
                    <p class="text-blue-100 text-sm md:text-base mb-0">{{ $poll->description }}</p>
                @endif
            </div>

            <div class="p-4 md:p-6">
                @if($pollShowResults)
                    <div class="space-y-6">
                        @foreach($pollQuestions as $question)
                            @php $questionTotal = $question->options->sum('votes_count'); @endphp
                            <div class="space-y-3">
                                @if($pollQuestions->count() > 1 || $question->question !== $poll->poll_name)
                                    <h6 class="font-semibold text-gray-900 mb-0">{{ $question->question }}</h6>
                                @endif
                                @foreach($question->options as $option)
                                    @php
                                        $percentage = $questionTotal > 0 ? round(($option->votes_count / $questionTotal) * 100) : 0;
                                    @endphp
                                    <div class="bg-gray-50 rounded-lg p-3 md:p-4">
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-2 mb-2">
                                            <div class="flex-1 font-semibold text-gray-800 text-sm md:text-base">{{ $option->option }}</div>
                                            <div class="inline-flex items-center gap-2 text-sm font-bold text-blue-700">
                                                <span class="text-lg">{{ $percentage }}%</span>
                                                <span class="text-gray-600 text-xs">({{ $option->votes_count }} / {{ $questionTotal }})</span>
                                            </div>
                                        </div>
                                        <div class="relative w-full bg-gray-200 rounded-full h-3 overflow-hidden" role="img" aria-label="{{ $percentage }} Prozent">
                                            <div class="absolute top-0 left-0 h-full bg-gradient-to-r from-blue-500 to-indigo-600 rounded-full" style="width: {{ $percentage }}%"></div>
                                        </div>
                                        @if($pollNames->has($option->id))
                                            <p class="text-xs text-gray-700 mt-2 mb-0">
                                                <i class="fas fa-user mr-1" aria-hidden="true"></i>{{ $pollNames->get($option->id)->implode(', ') }}
                                            </p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                        <p class="text-xs text-gray-600 mb-0">{{ $pollVotes }} {{ $pollVotes === 1 ? 'Person hat' : 'Personen haben' }} abgestimmt.</p>
                    </div>
                @elseif($pollHasVoted)
                    <p class="text-sm text-gray-700 mb-0">Sie haben abgestimmt. Ergebnisse folgen, sobald Stimmen vorliegen.</p>
                @elseif($poll->hasEnded())
                    <p class="text-sm text-gray-700 mb-0">Die Umfrage ist beendet.</p>
                @else
                    <form action="{{ url('poll/'.$nachricht->id.'/vote') }}" method="post"
                          x-data="{
                              max: @js($pollQuestions->mapWithKeys(fn ($q) => [$q->id => (int) $q->max_number])),
                              chosen: {},
                              count(id) { return (this.chosen[id] || []).length; },
                              toggle(id, optionId, checked, single) {
                                  let list = single ? [] : (this.chosen[id] || []).filter(o => o !== optionId);
                                  if (checked) list.push(optionId);
                                  this.chosen = { ...this.chosen, [id]: list };
                              },
                              get complete() { return Object.keys(this.max).every(id => this.count(id) > 0); },
                          }">
                        @csrf
                        <div class="space-y-6">
                            @foreach($pollQuestions as $question)
                                @php $single = (int) $question->max_number === 1; @endphp
                                <fieldset class="space-y-3">
                                    @if($pollQuestions->count() > 1 || $question->question !== $poll->poll_name)
                                        <legend class="font-semibold text-gray-900 mb-2">{{ $question->question }}</legend>
                                    @else
                                        <legend class="sr-only">{{ $question->question }}</legend>
                                    @endif
                                    @foreach($question->options as $option)
                                        <label class="flex items-start gap-3 bg-gray-50 rounded-lg p-3 md:p-4 border-2 border-transparent hover:border-blue-300 cursor-pointer">
                                            <input type="{{ $single ? 'radio' : 'checkbox' }}"
                                                   name="answers[{{ $question->id }}][]"
                                                   value="{{ $option->id }}"
                                                   @change="toggle({{ $question->id }}, {{ $option->id }}, $event.target.checked, {{ $single ? 'true' : 'false' }})"
                                                   @unless($single)
                                                       :disabled="!$el.checked && count({{ $question->id }}) >= max[{{ $question->id }}]"
                                                   @endunless
                                                   class="w-4 h-4 mt-1 text-blue-600 {{ $single ? '' : 'rounded' }}">
                                            <span class="flex-1 text-gray-800 font-medium text-sm md:text-base">{{ $option->option }}</span>
                                        </label>
                                    @endforeach
                                    @unless($single)
                                        <p class="text-sm text-blue-800 mb-0">Sie können bis zu <strong>{{ $question->max_number }}</strong> Antworten wählen.</p>
                                    @endunless
                                </fieldset>
                            @endforeach
                        </div>

                        <button type="submit" :disabled="!complete"
                                class="mt-4 w-full inline-flex items-center justify-center px-6 py-3 bg-gradient-to-r from-blue-600 to-indigo-600 text-white font-bold rounded-lg shadow disabled:opacity-50 disabled:cursor-not-allowed">
                            <i class="fas fa-check-circle mr-2" aria-hidden="true"></i>
                            Abstimmen
                        </button>
                        <p class="text-xs text-gray-600 mt-2 mb-0" x-show="!complete">Bitte beantworten Sie {{ $pollQuestions->count() > 1 ? 'jede Frage' : 'die Frage' }}.</p>
                    </form>
                @endif
            </div>

            <div class="bg-gray-50 border-t border-gray-200 px-4 py-3 md:px-6">
                <div class="flex items-start gap-2 text-gray-700 text-xs md:text-sm">
                    <i class="fas fa-shield-alt text-blue-600 mt-0.5 flex-shrink-0" aria-hidden="true"></i>
                    <p class="mb-0">
                        @if($poll->anonymous)
                            <strong>Anonym:</strong> Gespeichert wird nur, dass Sie abgestimmt haben, und wie oft jede Antwort gewählt wurde – nicht, wer was gewählt hat. Deshalb lässt sich die Stimme nach dem Absenden nicht ändern.
                        @else
                            <strong>Namentlich:</strong> Die Person, die die Umfrage erstellt hat, sieht, wer was gewählt hat. Die Stimme lässt sich nach dem Absenden nicht ändern.
                        @endif
                    </p>
                </div>
            </div>
        </div>
    </div>
@endif
