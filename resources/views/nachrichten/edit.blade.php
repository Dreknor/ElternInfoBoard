@extends('layouts.app')

@section('content')
    <div class="card" style="border-color: var(--color-widget-primary-border);">
        <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
            <h6 class="card-title mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                <i class="fas fa-edit"></i>
                Mitteilung bearbeiten
            </h6>
        </div>
        <div class="card-body">
            <form action="{{url("/posts/$post->id")}}" method="post" class="form form-horizontal"  enctype="multipart/form-data">
                @csrf
                @method('put')
                <div class="row">
                    <div class="col-12 col-sm-12">
                        <div class="form-group">
                            <label>Überschrift</label>
                            <input type="text" class="form-control border-input" placeholder="Überschrift" name="header" value="{{old('header',$post->header)}}"  maxlength="120" required>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-2 col-sm-12">
                        <div class="form-group">
                            <label>Typ</label>
                            <select class="custom-select" name="type">
                                <option value="info" @if($post->type == "info") selected @endif>Info</option>
                                <option value="pflicht" @if($post->type == "pflicht") selected @endif>Aufgabe - Pflicht</option>
                                <option value="wahl" @if($post->type == "wahl") selected @endif>Aufgabe - Wahl</option>
                                <option value="image" @if($post->type == "image") selected @endif>Bilder</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-auto col-sm-6">
                        <div class="form-group">
                            <label>Archiv ab</label>
                            <input type="date" class="form-control border-input date-input" name="archiv_ab" value="{{$post->archiv_ab?->format('Y-m-d')}}" >
                        </div>
                    </div>
                    @if($external == 1)
                        <div class="col-md-auto col-sm-12">
                            <div class="form-group">
                                <label>externes Angebot</label>
                                <select class="custom-select" name="external">
                                    <option value="0" @if($post->external == false) selected @endif>nein</option>
                                    <option value="1" @if($post->external == true) selected @endif>ja</option>
                                </select>
                            </div>
                        </div>
                    @endif
                    @if($wp_push)
                        <div class="col-md-auto col-sm-12">
                            <div class="form-group">
                                <label>Homepage veröffentlichen?</label>
                                <select class="custom-select" name="wp_push">
                                    <option value="0" @if($post->published_wp_id == NULL) selected @else disabled @endif>nein</option>
                                    <option value="1"  @if($post->published_wp_id != NULL) selected @endif>ja</option>
                                </select>
                            </div>
                        </div>
                    @endif
                    <div class="col-md-auto col-sm-12">
                        <div class="form-group">
                            <label>zuletzt bearbeitet:</label>
                            <input type="datetime" class="form-control border-input date-input" name="updated_at" value="{{\Carbon\Carbon::now()->toDateTimeString()}}" >
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-12">
                        <div class="form-group">
                            <label>Infos und Überschrift ausblenden</label>
                            <select class="custom-select" name="no_header">
                                <option value="0" @if(!$post->no_header) selected @endif>Header anzeigen</option>
                                <option value="1" @if($post->no_header) selected @endif>Header ausblenden</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6">
                        <div class="form-group">
                            <div class="">
                                <label>Autor</label>
                                <select class="custom-select" name="author" id="selectAuthor">
                                    <option value="{{$post->author}}" selected>{{$post->autor->name}}</option>
                                    <option value="{{auth()->user()->id}}">{{auth()->user()->name}}</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-12">
                        <div class="form-group">
                            <label>Nachrichtentext</label>
                            <textarea class="form-control border-input" name="news">
                                {{ $post->news }}
                            </textarea>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class=" col-12 col-sm-6">
                        <div class="row">
                            <div class="col-12">
                                <div class="form-group">
                                    <label>Mitteilung veröffentlichen?</label>
                                    <select class="custom-select" name="released">
                                        <option value="1" @cannot('release posts') disabled
                                                @else @if($post->released ==1) selected @endif @endcannot>Ja
                                        </option>
                                        @cannot('release posts')
                                            <option value="0" selected>durch Leitung veröffentlichen</option>
                                        @else
                                            <option value="0" @if($post->released ==0) selected @endif>später
                                                veröffentlichen
                                            </option>
                                        @endcannot
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-group">
                                <label>Lesebestätigung anfordern?</label>
                                <select class="custom-select" name="read_receipt" id="read_receiptSelect">
                                    <option value="0" >keine Lesebestätigung</option>
                                    <option value="1" @if($post->read_receipt ==1) selected @endif>Lesebestätigung anfordern</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-12" id="read_receipt_deadline_group" @if($post->read_receipt != 1) style="display: none;" @endif>
                            <div class="form-group">
                                <label>Lesebestätigung gilt je</label>
                                <select class="custom-select" name="read_receipt_scope">
                                    <option value="family" @if(old('read_receipt_scope', $post->read_receipt_scope ?? 'family') === 'family') selected @endif>Familie – ein Familienmitglied bestätigt</option>
                                    <option value="person" @if(old('read_receipt_scope', $post->read_receipt_scope ?? 'family') === 'person') selected @endif>Person – jede Person bestätigt selbst</option>
                                    <option value="child" @if(old('read_receipt_scope', $post->read_receipt_scope ?? 'family') === 'child') selected @endif>Kind – je Kind eine Bezugsperson (auch getrennt lebende Eltern)</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Frist für Lesebestätigung (optional)</label>
                                <input type="datetime-local" class="form-control" name="read_receipt_deadline" id="read_receipt_deadline"
                                       value="{{ $post->read_receipt_deadline ? $post->read_receipt_deadline->format('Y-m-d\TH:i') : '' }}">
                                <small class="form-text text-muted">Leer lassen, um das Archivierungsdatum zu verwenden</small>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-12">
                                <div class="form-group">
                                    <label>Reaktionen erlauben</label>
                                    <select class="custom-select" name="reactable">
                                        <option value="1" @if($post->reactable == 1) selected @endif>Ja</option>
                                        <option value="0" @if($post->reactable == 0) selected @endif>nein</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            @can('release posts')
                            <div class="col-12">
                                <div class="form-group">
                                    <label>Vertraulich</label>
                                    <select class="custom-select" name="confidential">
                                        <option value="0" @if(!$post->confidential) selected @endif>nein</option>
                                        <option value="1" @if($post->confidential) selected @endif>Ja – nur für die gewählten Empfänger</option>
                                    </select>
                                    <small class="form-text text-muted">Nur Sie und die gewählten Empfänger (Gruppen und Personen) sehen den Beitrag. Mitarbeiter mit „alle Beiträge sehen“ sehen ihn nicht. Wird nicht an WordPress übertragen und ist kein externes Angebot.</small>
                                </div>
                            </div>
                            @endcan
                        </div>
                        <div class="row">
                            <div class="col-12">
                                @include('include.formGroups', ['withPersons' => true])
                                @include('student.partials.audience-field', ['value' => $post->zielgruppe])
                            </div>
                        </div>
                    </div>

                    <div class=" col-12  col-sm-6">
                        @can('send urgent message')

                            <div class="row">
                                <div class="col-12">
                                    <div class="card border border-danger">

                                        <div class="card-body">
                                            @if(!is_null($post->send))
                                                <div class="alert alert-warning w-100">
                                                    Nachricht wurde am {{$post->send->format('d.m.Y H:i')}} versandt.
                                                </div>
                                            @endif
                                            <div class="row">
                                                <div class="col-12">
                                                    <div class="form-group">
                                                        <label>Dringende Nachricht (wird sofort veröffentlicht und per E-Mail versendet)</label>
                                                        <select class="custom-select" name="urgent">
                                                            <option value="1">Ja</option>
                                                            <option value="" selected>nein</option>
                                                        </select>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col-12">
                                                    <div class="form-group">
                                                        <label for="password">Passwort zur Bestätigung</label>
                                                        <input type="password" class="form-control border-input" name="password" autocomplete="new-password">
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                            </div>

                        @endcan
                        <div class="row">
                            @if(count($post->getMedia('header'))>0)
                                <div class="col-12">
                                    <div class="card">
                                        <div class="card-header border-bottom" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                            <p class="mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                                <i class="fas fa-image"></i>
                                                <b>vorhandene Titelbilder (nur das erste wird angezeigt)</b>
                                            </p>
                                        </div>
                                        <div class="card-body">
                                            <ul class="list-group list-group-flush">
                                                @foreach($post->getMedia('header') as $media)
                                                    <li class="list-group-item  list-group-item-action ">
                                                        <a href="{{url('/image/'.$media->id)}}" target="_blank" class="mx-auto ">
                                                            <i class="fas fa-file-download"></i>
                                                            {{$media->name}}
                                                        </a>
                                                        <div class="pull-right btn btn-sm btn-danger fileDelete" data-id="{{$media->id}}">
                                                            <i class="fas fa-times"></i>
                                                        </div>

                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            @endif
                            @if(count($post->getMedia('images'))>0)
                                <div class="col-12">
                                    <div class="card">
                                        <div class="card-header border-bottom" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                            <p class="mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                                <i class="fas fa-images"></i>
                                                <b>vorhandene Bilder</b>
                                            </p>
                                        </div>
                                        <div class="card-body">
                                            <ul class="list-group list-group-flush">
                                                @foreach($post->getMedia('images') as $media)
                                                    <li class="list-group-item  list-group-item-action ">
                                                        <a href="{{url('/image/'.$media->id)}}" target="_blank" class="mx-auto ">
                                                            <i class="fas fa-file-download"></i>
                                                            {{$media->name}}
                                                        </a>
                                                        <div class="pull-right">
                                                            <a href="{{url('posts/'.$media->id.'/changeCollection/files')}}"
                                                               class="btn btn-sm btn-outline-warning"
                                                               title="Als Download anzeigen">
                                                                <i class="fa-regular fa-image"></i><i
                                                                    class="fa-duotone fa-arrows-rotate"
                                                                    style="--fa-secondary-color: #888d96;"></i><i
                                                                    class="fa-regular fa-file"></i> Als Download
                                                                anzeigen
                                                            </a>
                                                        </div>
                                                            <div class="pull-right btn btn-sm btn-danger fileDelete" data-id="{{$media->id}}">
                                                                <i class="fas fa-times"></i>
                                                            </div>

                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            @endif
                                @if(count($post->getMedia('files'))>0)
                                    <div class="col-12">
                                        <div class="card">
                                            <div class="card-header border-bottom" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                                <p class="mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                                    <i class="fas fa-file-alt"></i>
                                                    <b>vorhandene Dateien</b>
                                                </p>
                                            </div>
                                            <div class="card-body">
                                                <ul class="list-group list-group-flush">
                                                    @foreach($post->getMedia('files') as $media)
                                                        <li class="list-group-item  list-group-item-action ">
                                                            <a href="{{url('/image/'.$media->id)}}" target="_blank"
                                                               class="mx-auto ">
                                                                <i class="fas fa-file-download"></i>
                                                                {{$media->name}}
                                                            </a>
                                                            <div class="pull-right">
                                                                <a href="{{url('posts/'.$media->id.'/changeCollection/images')}}"
                                                                   class="btn btn-sm btn-outline-warning"
                                                                   title="Als Bild anzeigen">
                                                                    <i class="fa-regular fa-file"></i><i
                                                                        class="fa-duotone fa-arrows-rotate"
                                                                        style="--fa-secondary-color: #888d96;"></i> <i
                                                                        class="fa-regular fa-image"></i>Als Bild
                                                                    anzeigen
                                                                </a>
                                                            </div>
                                                            <div class="pull-right btn btn-sm btn-danger fileDelete"
                                                                 data-id="{{$media->id}}">
                                                                <i class="fas fa-times"></i>
                                                            </div>

                                                        </li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            <div class="col-12">
                                <div class="form-group">
                                    <div class="">
                                        <label>Datei-Typ</label>
                                        <select class="custom-select" name="collection" id="selectType">
                                            <option value="header">Header-Bild</option>
                                            <option value="images">Bilder</option>
                                            <option value="files" selected>Dateien</option>
                                        </select>
                                        <input type="file"  name="files[]" id="customFile" multiple>
                                    </div>

                                </div>
                            </div>
                        </div>

                    </div>
                </div>

                <div class="row">

                    @if($post->author == auth()->user()->id)
                        <div class="col-l-10 col-md-8 col-sm-6">
                            <button type="submit" class="btn btn-primary btn-block">
                                Änderungen speichern
                            </button>
                        </div>
                        <div class="col-l-2 col-md-4 col-sm-6">
                            <button type="button" id="nachrichtLoeschen" class="btn btn-danger btn-block" data-id="{{$post->id}}">
                                Nachricht löschen
                            </button>
                        </div>
                    @else
                        <div class="col-l-12 col-md-12 col-sm-12">
                            <button type="submit" class="btn btn-primary btn-block">
                                Änderungen speichern
                            </button>
                        </div>
                    @endif
                </div>
            </form>

        </div>
    </div>

    <div class="card" style="border-color: var(--color-widget-primary-border);">
        <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
            <h6 style="color: var(--color-widget-header-text);" class="mb-0 flex items-center gap-2">
                <i class="fas fa-reply-all"></i>
                Rückmeldungen
            </h6>
        </div>
        <div class="card-body">
            @if(is_null($post->poll) and is_null($post->rueckmeldung))
                <div class="row" id="createButtons">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-body">
                                <div class="row">
                                    <div class="col">
                                        <a href="{{url("rueckmeldung/create/$post->id/abfrage")}}" id="AbfrageButton"
                                           class="btn btn-block btn-outline-primary text-secondary">
                                            Abfrage erstellen
                                        </a>
                                    </div>
                                    <div class="col">
                                        <a id="rueckmeldungButton"
                                           class="btn btn-block btn-outline-primary text-secondary">
                                            E-Mail - Rückmeldung erstellen
                                        </a>
                                    </div>
                                </div>
                                <div class="row mt-2">
                                    <div class="col">
                                        <a href="{{url("rueckmeldungen/$post->id/createDiskussion")}}"
                                           id="CommentsButton"
                                           class="btn btn-block btn-outline-primary">
                                            Diskussion
                                        </a>
                                    </div>
                                    <div class="col">
                                        <a href="{{url("rueckmeldungen/$post->id/createImageUpload")}}"
                                           id="bilderButton" class="btn btn-block btn-outline-primary">
                                            Bilder-Upload ermöglichen
                                        </a>
                                    </div>
                                </div>
                                <div class="row mt-2">
                                    <div class="col">
                                        <a href="{{url("rueckmeldung/create/$post->id/terminliste")}}"
                                           id="terminlisteButton"
                                           class="btn btn-block btn-outline-primary text-secondary">
                                            Terminliste erstellen
                                        </a>
                                    </div>
                                    @if(auth()->user()->can('create polls'))
                                    <div class="col">
                                        <a href="{{url("rueckmeldung/create/$post->id/poll")}}"
                                           id="pollButton"
                                           class="btn btn-block btn-outline-primary text-secondary">
                                            Umfrage (anonym) erstellen
                                        </a>
                                    </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            @else
                @if(!is_null($post->poll) )
                    @if($post->poll->author_id == auth()->id() or auth()->user()->can('edit posts'))
                        @include('nachrichten.editPoll')
                    @else
                        <div class="card">
                            <div class="card-header">
                                <h6>
                                    {{$post->poll->poll_name}}
                                </h6>
                            </div>
                            <div class="card-body">
                                <p>
                                    Nur die Autorin bzw. der Autor der Umfrage kann sie ändern.
                                </p>
                            </div>
                        </div>
                    @endif
                @endif
                @if(!is_null($post->rueckmeldung))
                    @switch($post->rueckmeldung->type)
                        @case('email')
                            <div class="card" id="rueckmeldungCard" style="border-color: var(--color-widget-primary-border);">
                                <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                    <h6 class="card-title mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                        <i class="fas fa-reply"></i>
                                        Rückmeldung
                                    </h6>
                                </div>
                                <div class="card-body">
                                    <div class="card-body">
                                        <form action="{{url("/rueckmeldung/$post->id/create")}}" method="post"
                                              class="form form-horizontal">
                                            @csrf
                                            @method('put')
                                            <div class="row">
                                                <div class="col-md-4">
                                                    <div class="form-group">
                                                        <label>Empfänger</label>
                                                        <input type="email" class="form-control border-input"
                                                               name="empfaenger"
                                                               value="{{old('empfaenger')? old('empfaenger') : $rueckmeldung->empfaenger}}"
                                                               required>
                                                    </div>
                                                </div>

                                                <div class="col-md-4">
                                                    <div class="form-group">
                                                        <label>Ende</label>
                                                        <input type="date" class="form-control border-input" name="ende"
                                                               value="{{$rueckmeldung->ende?->format('Y-m-d')}}"
                                                               required>
                                                    </div>
                                                </div>

                                                <div class="col-md-4">
                                                    <div class="form-group">
                                                        <label>Rückmeldung verpflichtend?</label>
                                                        <select class="custom-select" name="pflicht">
                                                            <option value="0">Nein</option>
                                                            <option value="1"
                                                                    @if($rueckmeldung and $rueckmeldung->pflicht ==1) selected @endif>
                                                                Ja
                                                            </option>
                                                        </select>
                                                        @include('nachrichten.partials.rueckmeldung_scope_select', ['scope' => $rueckmeldung?->exists ? ($rueckmeldung->scope ?? 'family') : 'child'])
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col-md-12">
                                                    <div class="form-group">
                                                        <label>Rückmeldung</label>
                                                        <textarea class="form-control border-input" name="text">
                                {{$rueckmeldung?->text}}
                            </textarea>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col">
                                                    <button type="submit" class="btn btn-primary btn-block">
                                                        Rückmeldung erstellen
                                                    </button>
                                                </div>
                                                @if(!is_null($post->rueckmeldung) && count($post->userRueckmeldung) === 0)
                                                    <div class="col">
                                                        <div class="btn btn-danger btn-block" id="rueckmeldungLoeschen"
                                                             data-id="{{$rueckmeldung->id}}">
                                                            Rückmeldung löschen
                                                        </div>
                                                    </div>
                                                @endif
                                            </div>
                                        </form>

                                    </div>
                                </div>
                            </div>
                            @break
                        @case('bild')
                            <div class="card" id="rueckmeldungCard" style="border-color: var(--color-widget-primary-border);">
                                <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                    <h6 class="mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                        <i class="fas fa-image"></i>
                                        Bilder-Upload entfernen?
                                    </h6>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-6">
                                            @if( $post->rueckmeldung->commentable)
                                                <a href="{{url("rueckmeldungen/".$post->rueckmeldung->id."/commentable")}}"
                                                   class="btn btn-warning btn-block">
                                                    Kommentare abschalten
                                                </a>
                                            @else
                                                <a href="{{url("rueckmeldungen/".$post->rueckmeldung->id."/commentable")}}"
                                                   class="btn btn-primary btn-block">
                                                    Kommentare erlauben
                                                </a>
                                            @endif
                                        </div>
                                        <div class="col-6">
                                            <div class="btn btn-danger btn-block" id="rueckmeldungLoeschen"
                                                 data-id="{{$rueckmeldung->id}}">
                                                Bilder-Upload endgültig löschen
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>
                            @break
                        @case('commentable')
                            <div class="card" id="rueckmeldungCard" style="border-color: var(--color-widget-primary-border);">
                                <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                    <h6 class="mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                        <i class="fas fa-comments"></i>
                                        Diskussion entfernen?
                                    </h6>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-6">
                                            @if( $post->rueckmeldung->commentable)
                                                <a href="{{url("rueckmeldungen/".$post->rueckmeldung->id."/commentable")}}"
                                                   class="btn btn-warning btn-block">
                                                    Kommentare abschalten
                                                </a>
                                            @else
                                                <a href="{{url("rueckmeldungen/".$post->rueckmeldung->id."/commentable")}}"
                                                   class="btn btn-primary btn-block">
                                                    Kommentare erlauben
                                                </a>
                                            @endif
                                        </div>
                                    </div>

                                </div>
                            </div>
                                @break
                            @case('abfrage')
                                <div class="card">
                                    <div class="card-body">
                                        <div class="row border-bottom">
                                            <div class="col-6">
                                                Ersteller:
                                            </div>
                                            <div class="col-6">
                                                {{$post->rueckmeldung->empfaenger}}
                                            </div>
                                        </div>
                                        <div class="row border-bottom">
                                            <div class="col-6">
                                                Bis:
                                            </div>
                                            <div class="col-6">
                                                {{$post->rueckmeldung->ende->format('d.m.Y')}}
                                            </div>
                                        </div>
                                        <div class="row border-bottom">
                                            <div class="col-6">
                                                Verpflichtend:
                                            </div>
                                            <div class="col-6">
                                                {{($post->rueckmeldung->pflicht == 1)? 'ja' : 'nein'}}
                                            </div>
                                        </div>
                                        <div class="row border-bottom">
                                            <div class="col-6">
                                                mehrere:
                                            </div>
                                            <div class="col-6">
                                                {{($post->rueckmeldung->multiple == 1)? 'ja' : 'nein'}}
                                            </div>
                                        </div>
                                    </div>
                                    @if($post->userRueckmeldung->count()>0)
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-6">
                                                    <div class="alert alert-info">
                                                        Abfragen können nicht mehr bearbeitet werden, wenn erste
                                                        Rückmeldungen
                                                        abgegen wurden
                                                    </div>
                                                </div>
                                                <div class="col-6">
                                                    <div class="row">
                                                        <div class="col-6">
                                                            <form
                                                                action="{{url('rueckmeldung/'.$rueckmeldung->id.'/update/date')}}"
                                                                class="form-horizontal" id="updateDateForm"
                                                                method="post">
                                                                @csrf
                                                                @method('put')
                                                                <label class="label w-100">
                                                                    Zeitraum verlängern
                                                                    <input type="date" class="form-control" name="date"
                                                                           min="{{\Carbon\Carbon::tomorrow()->format('Y-m-d')}}"
                                                                           value="{{\Carbon\Carbon::today()->addWeek()->format('Y-m-d')}}">
                                                                </label>
                                                            </form>
                                                        </div>
                                                        <div class="col-6">
                                                            <button form="updateDateForm" type="submit"
                                                                    class="btn btn-success">
                                                                verlängern
                                                            </button>
                                                        </div>
                                                    </div>

                                                </div>
                                            </div>
                                            <form action="{{url('rueckmeldung/'.$rueckmeldung->id.'/update/settings')}}"
                                                  method="post" class="mt-3 pt-3 border-top">
                                                @csrf
                                                @method('put')
                                                <div class="row">
                                                    <div class="col-md-6">
                                                        @include('nachrichten.partials.rueckmeldung_scope_select', ['scope' => $post->rueckmeldung->scope ?? 'family'])
                                                    </div>
                                                    <div class="col-md-3">
                                                        <div class="form-group">
                                                            <label>Rückmeldung verpflichtend?</label>
                                                            <select class="custom-select" name="pflicht">
                                                                <option value="0" @selected(!$post->rueckmeldung->pflicht)>Nein</option>
                                                                <option value="1" @selected($post->rueckmeldung->pflicht)>Ja</option>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-3 d-flex align-items-end">
                                                        <div class="form-group w-100">
                                                            <button type="submit" class="btn btn-primary btn-block">
                                                                Einstellungen speichern
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                                <small class="form-text text-muted">
                                                    Diese Einstellungen können auch nach ersten Rückmeldungen geändert werden.
                                                    Wird „pro Kind“ aufgehoben, gelten bereits abgegebene Antworten für die
                                                    jeweilige Familie bzw. Person.
                                                </small>
                                            </form>
                                            @else
                                                <div class="card-body text-warning">
                                                    <a href="{{url('rueckmeldung/'.$post->rueckmeldung->id.'/editAbfrage')}}"
                                                       class="btn btn-info btn-block">
                                                        Abfrage bearbeiten
                                                    </a>
                                                </div>
                                                <div class="card-body text-danger">
                                                    <form method="post" class="form-inline"
                                                          action="{{url('rueckmeldungen/'.$post->id)}}">
                                                        @csrf
                                                        @method('delete')

                                                        <button type="submit" class="btn btn-danger btn-block">
                                                            Abfrage löschen
                                                        </button>
                                                    </form>
                                                </div>
                                            @endif

                                        </div>
                                        @break
                            @case('terminliste')
                                <div class="card" style="border-color: var(--color-widget-primary-border);">
                                    <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                                        <h6 class="card-title mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                                            <i class="fas fa-calendar-check"></i>
                                            Terminlisten-Rückmeldung bearbeiten
                                        </h6>
                                    </div>
                                    <div class="card-body">
                                        <form action="{{url("/rueckmeldung/$post->id/update/terminliste")}}" method="post" class="form form-horizontal">
                                            @csrf
                                            @method('put')

                                            <div class="row">
                                                <div class="col-md-12">
                                                    <div class="form-group">
                                                        <label class="font-weight-bold">Terminliste:</label>
                                                        <p>
                                                            <a href="{{url('listen/'.$post->rueckmeldung->liste_id)}}" target="_blank" class="text-primary">
                                                                <i class="fas fa-external-link-alt mr-1"></i>
                                                                {{$post->rueckmeldung->liste->listenname}}
                                                            </a>
                                                        </p>
                                                        <small class="text-muted">Die verknüpfte Liste kann nicht geändert werden.</small>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="row">
                                                <div class="col-md-6">
                                                    <div class="form-group">
                                                        <label class="font-weight-bold">Startdatum (Anzeige) <span class="text-danger">*</span></label>
                                                        <input type="date"
                                                               class="form-control"
                                                               name="terminliste_start_date"
                                                               id="terminliste_start_date_edit"
                                                               value="{{old('terminliste_start_date', $post->rueckmeldung->terminliste_start_date?->format('Y-m-d'))}}"
                                                               required>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="form-group">
                                                        <label class="font-weight-bold">Enddatum (Anzeige) <span class="text-danger">*</span></label>
                                                        <input type="date"
                                                               class="form-control"
                                                               name="terminliste_end_date"
                                                               id="terminliste_end_date_edit"
                                                               value="{{old('terminliste_end_date', $post->rueckmeldung->terminliste_end_date?->format('Y-m-d'))}}"
                                                               required>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="row">
                                                <div class="col-md-6">
                                                    <div class="form-group">
                                                        <label class="font-weight-bold">Buchungsfrist <span class="text-danger">*</span></label>
                                                        <input type="date"
                                                               class="form-control"
                                                               name="ende"
                                                               value="{{old('ende', $post->rueckmeldung->ende?->format('Y-m-d'))}}"
                                                               required>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="form-group">
                                                        <label class="font-weight-bold">Rückmeldung verpflichtend?</label>
                                                        <select class="custom-select" name="pflicht">
                                                            <option value="0" @if($post->rueckmeldung->pflicht == 0) selected @endif>Nein</option>
                                                            <option value="1" @if($post->rueckmeldung->pflicht == 1) selected @endif>Ja</option>
                                                        </select>
                                                    </div>
                                                </div>
                                            </div>

                                            @php
                                                $termine = $post->rueckmeldung->liste->termine()
                                                    ->whereBetween('termin', [
                                                        $post->rueckmeldung->terminliste_start_date->copy()->startOfDay(),
                                                        $post->rueckmeldung->terminliste_end_date->copy()->endOfDay()
                                                    ])
                                                    ->get();
                                                $gebuchteTermine = $termine->whereNotNull('reserviert_fuer');
                                                $freieTermine = $termine->whereNull('reserviert_fuer');
                                            @endphp

                                            <!-- Statistik -->
                                            <div class="row mt-3 mb-3">
                                                <div class="col-md-4">
                                                    <div class="card bg-light mb-0">
                                                        <div class="card-body text-center py-2">
                                                            <h5 class="mb-0">{{$termine->count()}}</h5>
                                                            <small class="text-muted">Termine gesamt</small>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="card bg-success text-white mb-0">
                                                        <div class="card-body text-center py-2">
                                                            <h5 class="mb-0">{{$gebuchteTermine->count()}}</h5>
                                                            <small>Gebucht</small>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="card bg-info text-white mb-0">
                                                        <div class="card-body text-center py-2">
                                                            <h5 class="mb-0">{{$freieTermine->count()}}</h5>
                                                            <small>Noch frei</small>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div class="alert alert-info">
                                                <i class="fas fa-info-circle mr-2"></i>
                                                <strong>Hinweis:</strong> Sie können den Zeitraum und die Buchungsfrist anpassen. Die verknüpfte Liste und deren Mehrfachbuchungs-Einstellung können nicht geändert werden.
                                            </div>

                                            <div class="row">
                                                <div class="col-md-6">
                                                    <button type="submit" class="btn btn-primary btn-block">
                                                        <i class="fas fa-save mr-2"></i>
                                                        Änderungen speichern
                                                    </button>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="btn btn-danger btn-block" id="rueckmeldungLoeschen"
                                                         data-id="{{$rueckmeldung->id}}">
                                                        <i class="fas fa-trash-alt mr-2"></i>
                                                        Terminlisten-Rückmeldung löschen
                                                    </div>
                                                </div>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                                @break
                            @endswitch
                            @if($post->rueckmeldung->type !== 'commentable')
                                @include('nachrichten.partials.rueckmeldung_beenden')
                            @endif
                                    @endif
                                    @endif

                                </div>
        </div>


    @if(is_null($post->rueckmeldung))
        <div class="row d-none" id="createForm">
            <div class="col-12">
                <div class="card" id="rueckmeldungCard" style="border-color: var(--color-widget-primary-border);">
                    <div class="card-header" style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border);">
                        <h6 class="card-title mb-0 flex items-center gap-2" style="color: var(--color-widget-header-text);">
                            <i class="fas fa-reply"></i>
                            Rückmeldung
                        </h6>
                    </div>
                    <div class="card-body">
                        <div class="card-body">
                            <form action="{{url("/rueckmeldung/$post->id/create")}}" method="post" class="form form-horizontal">
                                @csrf
                                @method('put')
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Empfänger</label>
                                            <input type="email" class="form-control border-input" name="empfaenger" value="{{old('empfaenger')}}" required >
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Ende</label>
                                            <input type="date" class="form-control border-input" name="ende" value="{{old('ende')}}" required >
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Rückmeldung verpflichtend?</label>
                                            <select class="custom-select" name="pflicht">
                                                <option value="0" selected>Nein</option>
                                                <option value="1">Ja</option>
                                            </select>
                                            @include('nachrichten.partials.rueckmeldung_scope_select', ['scope' => 'child'])
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-12">
                                        <div class="form-group">
                                            <label>Rückmeldung</label>
                                            <textarea class="form-control border-input" name="text">
                                            {{old('text')}}
                                        </textarea>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col">
                                        <button type="submit" class="btn btn-primary btn-block">
                                            Rückmeldung erstellen
                                        </button>
                                    </div>
                                </div>
                            </form>

                        </div>
                    </div>
                </div>
            </div>

        </div>
    @endif

@endsection

@push('css')

    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/css/fileinput.min.css" media="all" rel="stylesheet" type="text/css" />

@endpush

@push('js')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/js/plugins/piexif.min.js" type="text/javascript"></script>

    <script src="{{asset('js/plugins/tinymce/jquery.tinymce.min.js')}}"></script>
    <script src="{{asset('js/plugins/tinymce/tinymce.min.js')}}"></script>
    <script src="{{asset('js/plugins/tinymce/langs/de.js')}}"></script>
    <script>tinymce.init({
            selector: 'textarea',
            lang:'de',
            height: 500,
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
            contextmenu: " link image inserttable | cell row column deletetable | pageembed",
            @if(auth()->user()->can('use scriptTag'))
            extended_valid_elements : ["script[src|async|defer|type|charset]",
                "iframe[frameborder|src|width|height|name|align|id|class|style]"],
            @endif

        });</script>



    <!-- piexif.min.js is needed for auto orienting image files OR when restoring exif data in resized images and when you
        wish to resize images before upload. This must be loaded before fileinput.min.js -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/js/plugins/piexif.min.js" type="text/javascript"></script>
    <!-- sortable.min.js is only needed if you wish to sort / rearrange files in initial preview.
        This must be loaded before fileinput.min.js -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/js/plugins/sortable.min.js" type="text/javascript"></script>
    <!-- purify.min.js is only needed if you wish to purify HTML content in your preview for
        HTML files. This must be loaded before fileinput.min.js -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/js/plugins/purify.min.js" type="text/javascript"></script>
    <!-- popper.min.js below is needed if you use bootstrap 4.x (for popover and tooltips). You can also use the bootstrap js
       3.3.x versions without popper.min.js. -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/popper.js/1.14.7/umd/popper.min.js"></script>


    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/js/fileinput.min.js"></script>
    <!-- following theme script is needed to use the Font Awesome 5.x theme (`fas`) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-fileinput/5.0.1/themes/fas/theme.min.js"></script>

    <script>
        // initialize with defaults

        $("#customFile").fileinput({
            'showUpload':false,
            'previewFileType':'any',
            maxFileSize: @if(auth()->user()->can('upload great files')) {{config('media-library.max_file_size')}} @else 3000 @endif ,
            'theme': "fas",
        });
    </script>

    <script>
        // Terminlisten-Datumsfelder synchronisieren
        const startDateEdit = document.getElementById('terminliste_start_date_edit');
        const endDateEdit = document.getElementById('terminliste_end_date_edit');

        if (startDateEdit && endDateEdit) {
            startDateEdit.addEventListener('change', function() {
                if (!endDateEdit.value || endDateEdit.value < startDateEdit.value) {
                    endDateEdit.value = startDateEdit.value;
                }
                endDateEdit.min = startDateEdit.value;
            });
        }
    </script>


        <script src="{{asset('js/plugins/sweetalert2.all.min.js')}}"></script>

        <script>
            $('.fileDelete').on('click', function () {
                var fileId = $(this).data('id');
                var button = $(this);

                swal.fire({
                    title: "Datei wirklich entfernen?",
                    type: "warning",
                    showCancelButton: true,
                    cancelButtonText: "Datei behalten",
                    confirmButtonText: "Datei entfernen!",
                    confirmButtonColor: "danger"
                }).then((confirmed) => {
                    if (confirmed.value) {
                        $.ajax({
                            url: '{{url("/file/")}}'+'/'+fileId,
                            type: 'DELETE',
                            data: {
                                "_token": "{{csrf_token()}}",
                            },
                            success: function(result) {
                                $(button).parent('li').fadeOut();
                            }
                        });
                    }
                });
            });

        </script>

    <script>
        $('#rueckmeldungLoeschen').on('click', function () {
            var rueckmeldungId = $(this).data('id');
            var button = $(this);

            swal.fire({
                title: "Rückmeldung wirklich entfernen?",
                type: "warning",
                showCancelButton: true,
                cancelButtonText: "Abbrechen",
                confirmButtonText: "Rückmeldung entfernen!",
                confirmButtonColor: "danger"
            }).then((confirmed) => {
                if (confirmed.value) {
                    $.ajax({
                        url: '{{url("/rueckmeldung/")}}'+'/'+rueckmeldungId,
                        type: 'DELETE',
                        data: {
                            "_token": "{{csrf_token()}}",
                        },
                        success: function(result) {
                            $('#rueckmeldungCard').fadeOut();
                            $('#rueckmeldungBeendenCard').fadeOut();
                        },
                        error: function(xhr) {
                            swal.fire({
                                title: "Löschen nicht möglich",
                                text: (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : "Die Rückmeldung konnte nicht gelöscht werden.",
                                type: "error"
                            });
                        }
                    });
                }
            });
        });

    </script>

    <script>
        $('.rueckmeldung-beenden-form').on('submit', function (event) {
            event.preventDefault();
            var form = this;

            swal.fire({
                title: $(form).data('confirm-title'),
                text: $(form).data('confirm-text'),
                type: "warning",
                showCancelButton: true,
                cancelButtonText: "Abbrechen",
                confirmButtonText: $(form).data('confirm-button')
            }).then((confirmed) => {
                if (confirmed.value) {
                    form.submit();
                }
            });
        });
    </script>

    <script>
        $('#nachrichtLoeschen').on('click', function () {
            var nachrichtId = $(this).data('id');
            var button = $(this);

            swal.fire({
                title: "Nachricht wirklich löschen?",
                type: "warning",
                showCancelButton: true,
                cancelButtonText: "Abbrechen",
                confirmButtonText: "Nachricht entgültig löschen!",
                confirmButtonColor: "danger"
            }).then((confirmed) => {
                if (confirmed.value) {
                    $.ajax({
                        url: '{{url("/posts/")}}'+'/'+nachrichtId,
                        type: 'DELETE',
                        data: {
                            "_token": "{{csrf_token()}}",
                        },
                        success: function(result) {
                            location.replace("{{url('home')}}");
                        }
                    });
                }
            });
        });

    </script>

    <!-- Edit Date for Safari-User-->
    <script>
        $('.date-input').on('change', function (event) {
            event.target.value = event.target.value.substr(0, 19);
        })
    </script>

    <script>
        // Show/hide read receipt deadline field
        $('#read_receiptSelect').on('change', function() {
            if ($(this).val() == '1') {
                $('#read_receipt_deadline_group').show();
            } else {
                $('#read_receipt_deadline_group').hide();
            }
        });
    </script>

    <script>
        $('#rueckmeldungButton').on('click', function () {
                $('#createButtons').addClass('d-none');
                $('#createForm').removeClass('d-none');
        })
    </script>
@endpush
