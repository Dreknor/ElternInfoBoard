{{-- Hinweis an einer beendeten (nicht mehr benötigten) Rückmeldung --}}
<div class="flex items-start gap-3 p-3 bg-gray-100 border-l-4 border-gray-500 rounded mb-4" data-rueckmeldung-beendet>
    <i class="fas fa-ban text-gray-600 mt-1"></i>
    <div>
        <p class="text-gray-800 font-medium text-sm mb-0">
            Diese Rückmeldung wird nicht mehr benötigt.
        </p>
        @if(auth()->user()->can('manage rueckmeldungen') or auth()->user()->can('view rueckmeldungen') or auth()->id() == $nachricht->author)
            <p class="text-gray-600 text-xs mt-1 mb-0">
                Beendet am {{ $nachricht->rueckmeldung->beendet_am->format('d.m.Y H:i') }}@if($nachricht->rueckmeldung->beendetVon) von {{ $nachricht->rueckmeldung->beendetVon->name }}@endif
            </p>
        @endif
    </div>
</div>
