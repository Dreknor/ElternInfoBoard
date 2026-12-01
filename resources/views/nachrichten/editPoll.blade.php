<div class="card">
    <div class="card-header">
        <h6 class="card-title">Umfrage bearbeiten</h6>
    </div>
    <div class="card-body">
        @include('nachrichten.partials.poll_form', [
            'action' => url('/poll/'.$post->poll->id.'/update'),
            'method' => 'put',
            'poll' => $post->poll,
            'submitLabel' => 'Umfrage speichern',
        ])
    </div>
</div>
