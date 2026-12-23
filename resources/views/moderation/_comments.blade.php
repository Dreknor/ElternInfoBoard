{{-- Moderation: gemeldete Kommentare zu Beiträgen und Elternrat-Themen (Tab "Kommentare") --}}
    @if($reports->isEmpty())
        <div class="bg-white rounded-xl shadow-md p-8 text-center">
            <i class="fas fa-check-circle text-green-400 text-5xl mb-4"></i>
            <h3 class="text-lg font-semibold text-gray-700 mb-2">Keine offenen Meldungen</h3>
            <p class="text-gray-500">Aktuell sind keine Kommentare gemeldet.</p>
        </div>
    @else
        <div class="space-y-4">
            @foreach($reports as $report)
                @php($target = $report->comment?->commentable)
                <div class="bg-white rounded-xl shadow-md overflow-hidden border border-gray-200">
                    <div class="p-5 flex flex-col md:flex-row md:items-start gap-4">
                        <div class="flex-1 min-w-0">
                            <!-- Gemeldet von -->
                            <div class="flex items-center gap-2 mb-3">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800">
                                    <i class="fas fa-flag mr-1"></i>Gemeldet
                                </span>
                                <span class="text-sm text-gray-600">
                                    von <strong>{{ $report->reporter?->name ?? 'Unbekannt' }}</strong>
                                    · {{ $report->created_at->diffForHumans() }}
                                </span>
                            </div>

                            <!-- Grund -->
                            <div class="mb-3">
                                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1">Grund:</p>
                                <p class="text-sm text-gray-800 bg-orange-50 rounded px-3 py-2">{{ $report->reason }}</p>
                            </div>

                            <!-- Gemeldeter Kommentar -->
                            @if($report->comment)
                                <div class="mb-3">
                                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1">Gemeldeter Kommentar:</p>
                                    <div class="bg-gray-50 rounded px-3 py-2 border border-gray-200">
                                        <p class="text-xs text-gray-500 mb-1">
                                            Von <strong>{{ $report->comment->creator?->name ?? 'Unbekannt' }}</strong>
                                            · {{ $report->comment->created_at?->format('d.m.Y H:i') }}
                                            @if($context = \App\Http\Controllers\CommentReportController::context($report->comment))
                                                · zu „{{ $context }}“
                                            @endif
                                        </p>
                                        <p class="text-sm text-gray-700 whitespace-pre-line">{{ Str::limit($report->comment->body, 500) }}</p>
                                    </div>
                                </div>
                            @else
                                <div class="mb-3">
                                    <p class="text-sm text-gray-400 italic">Kommentar nicht mehr vorhanden.</p>
                                </div>
                            @endif
                        </div>

                        <!-- Aktionen -->
                        <div class="flex flex-col gap-2 flex-shrink-0">
                            <form action="{{ route('comment-reports.resolve', $report) }}" method="POST">
                                @csrf
                                <button type="submit"
                                        class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-green-600 hover:bg-green-700 text-white text-sm font-medium rounded-lg transition-colors">
                                    <i class="fas fa-check"></i> Erledigt
                                </button>
                            </form>

                            @if($target instanceof \App\Model\Post)
                                <a href="{{ route('post.find', $target->id) }}"
                                   class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-blue-500 hover:bg-blue-600 text-white text-sm font-medium rounded-lg transition-colors">
                                    <i class="fas fa-eye"></i> Beitrag anzeigen
                                </a>
                            @endif

                            @if($report->comment)
                                <form action="{{ route('comment-reports.destroy-comment', $report) }}" method="POST"
                                      onsubmit="return confirm('Kommentar wirklich löschen? Alle offenen Meldungen werden als erledigt markiert.')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit"
                                            class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-lg transition-colors">
                                        <i class="fas fa-trash"></i> Kommentar löschen
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="mt-6">
            {{ $reports->links() }}
        </div>
    @endif
