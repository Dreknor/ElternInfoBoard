@extends('layouts.app')

@section('content')
    <div class="container-fluid">
        <div class="card">
            <div class="card-header border-bottom">
                Termin erstellen
            </div>
            <div class="card-body">
                <a href="{{url('/home')}}" class="btn btn-primary btn-block">Keinen Termin erstellen</a>
            </div>
            <div class="card-body">
                <form action="{{url('/termine')}}" method="post" class="form form-horizontal" id="terminForm">
                    @csrf
                    <div class="row">
                        <div class="col-l-6 col-md-12 col-sm-12">
                            <div class="card">
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-12">
                                            <div class="form-group">
                                                <label for="terminName">Terminname</label>
                                                <input type="text" id="terminName" class="form-control border-input" name="terminname" value="{{old('terminname', $termin->terminname)}}" required autofocus>
                                            </div>
                                        </div>
                                        <div class="col-l-6 col-md-6 col-sm-12">
                                            <div class="form-group">
                                                <label for="start">Start</label>
                                                <input type="datetime-local" value="{{old('start', $termin?->start?->format('Y-m-d\TH:i'))}}" id="start" class="form-control border-input date-input" name="start" required >
                                            </div>
                                        </div>
                                        <div class="col-l-6 col-md-6 col-sm-12">
                                            <div class="form-group">
                                                <label for="ende">Ende</label>
                                                <input type="datetime-local" value="{{old('ende', $termin?->ende?->format('Y-m-d\TH:i'))}}" id="ende" class="form-control border-input date-input" name="ende" required >
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-12">
                                            <div class="form-group">
                                                <label for="fullDay">Ganztägig?</label>
                                                <select name="fullDay" id="fullDay" class=custom-select>
                                                    <option value="" @selected(! old('fullDay', $termin?->fullDay))>nein</option>
                                                    <option value="1" @selected(old('fullDay', $termin?->fullDay))>ja</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    @if($settings->public_termine_enabled ?? true)
                                    <div class="row">
                                        <div class="col-12">
                                            <div class="form-group">
                                                <label for="public">öffentlich?</label>
                                                <select name="public" id="public" class=custom-select>
                                                    <option value="" selected>nein</option>
                                                    <option value="1">ja</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    @endif
                                </div>
                            </div>

                        </div>
                        <div class="col-l-6 col-md-12 col-sm-12">
                            <div class="card">
                                <div class="card-body">
                                    @include('include.formGroups', ['withPersons' => true])
                                    @include('student.partials.audience-field', ['value' => null])
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-12">
                            <div class="btn btn-primary btn-block" id="submitBtn">
                                Termin speichern
                            </div>
                        </div>
                    </div>
                </form>

            </div>
        </div>
    </div>

@endsection


@push('css')

@endpush

@push('js')

    <script>
        $('#submitBtn').on('click', function (event) {
            $("#terminForm").submit();
        })
    </script>

        <script>
            $('.date-input').on('change', function (event) {
                event.target.value = event.target.value.substr(0, 19);
            })
        </script>


@endpush
