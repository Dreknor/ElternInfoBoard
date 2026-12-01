@extends('layouts.app')

@section('content')
    <div class="card">
        <div class="card-header">
            <h6 class="card-title">Umfrage einrichten</h6>
        </div>
        <div class="card-body">
            @include('nachrichten.partials.poll_form', [
                'action' => url('/poll/'.$nachricht->id.'/create'),
                'method' => 'post',
                'poll' => null,
                'submitLabel' => 'Umfrage erstellen',
            ])
        </div>
    </div>
@endsection
