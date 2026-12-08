@extends('layouts.app')
@section('title') - Gruppen @endsection

@section('content')
    <div class="container-fluid px-4 py-3 space-y-4">
        @canany(['edit groups', 'delete groups'])
            <div class="flex flex-wrap justify-end gap-2">
                <a href="{{ url('groups') }}?{{ http_build_query(array_filter(['inactive' => ! $showInactive, 'private' => $showPrivate])) }}"
                   class="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg border transition-colors"
                   style="border-color: var(--color-card-border); color: var(--color-text-secondary);">
                    <i class="fas {{ $showInactive ? 'fa-eye-slash' : 'fa-eye' }}"></i>
                    {{ $showInactive ? 'Inaktive Gruppen ausblenden' : 'Inaktive Gruppen anzeigen' }}
                </a>
                @can('delete groups')
                    <a href="{{ url('groups') }}?{{ http_build_query(array_filter(['inactive' => $showInactive, 'private' => ! $showPrivate])) }}"
                       class="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg border transition-colors"
                       style="border-color: var(--color-card-border); color: var(--color-text-secondary);">
                        <i class="fas {{ $showPrivate ? 'fa-eye-slash' : 'fa-eye' }}"></i>
                        {{ $showPrivate ? 'Private Gruppen ausblenden' : 'Private Gruppen anzeigen' }}
                    </a>
                @endcan
            </div>
        @endcanany
        @foreach($groups as $group)
            <div class="rounded-lg shadow-lg {{ !$group->active ? 'opacity-60' : '' }}" style="background-color: var(--color-card-bg); border: 1px solid var(--color-card-border)">
                <!-- Card Header -->
                <div class="px-4 py-3 border-b"
                     style="background: linear-gradient(to right, var(--color-widget-primary-from), var(--color-widget-primary-to)); border-color: var(--color-widget-primary-border)">
                    <div class="flex items-center justify-between">
                        <h5 class="text-lg font-bold flex items-center gap-2 mb-0" style="color: var(--color-widget-header-text)">
                            @if(!$group->protected)
                                <i class="fas fa-unlock-alt"></i>
                            @else
                                <i class="fas fa-lock"></i>
                            @endif

                            @canany(['edit groups', 'delete groups'])
                                @if($group->owner_id)
                                    <i class="fas fa-user-shield" style="color: var(--color-widget-accent-from)" title="Private Gruppe"></i>
                                @else
                                    <i class="fas fa-globe" style="color: var(--color-widget-accent-from)" title="Öffentliche Gruppe"></i>
                                @endif
                            @endcanany

                            {{$group->name}}
                            @if(!$group->active)
                                <span class="text-xs font-semibold px-2 py-0.5 rounded-full" style="background: rgba(0,0,0,0.25); color: var(--color-widget-header-text);">
                                    Inaktiv
                                </span>
                            @endif
                        </h5>
                        @canany(['edit groups', 'delete groups'])
                            <div x-data="{ open: false }" class="relative" @click.away="open = false">
                                <button @click="open = !open"
                                        class="inline-flex items-center justify-center p-2 rounded-lg hover:bg-white/20 transition-all duration-200"
                                        style="color: var(--color-widget-header-text)">
                                    <i class="fa fa-ellipsis-v" aria-hidden="true"></i>
                                </button>
                                <div x-show="open"
                                     x-transition:enter="transition ease-out duration-200"
                                     x-transition:enter-start="transform opacity-0 scale-95"
                                     x-transition:enter-end="transform opacity-100 scale-100"
                                     x-transition:leave="transition ease-in duration-75"
                                     x-transition:leave-start="transform opacity-100 scale-100"
                                     x-transition:leave-end="transform opacity-0 scale-95"
                                     class="absolute right-0 mt-2 w-64 max-w-[calc(100vw-2rem)] max-h-[70vh] overflow-y-auto rounded-lg shadow-xl border py-2 z-50"
                                     style="background-color: var(--color-card-bg); border-color: var(--color-card-border); display: none;">
                                    @if(auth()->user()->can('create own group') and $group->owner_id == auth()->user()->id)
                                         <a href="{{url('groups/'.$group->id.'/add')}}"
                                           class="flex items-center gap-3 px-4 py-2 text-sm transition-colors"
                                           style="color: var(--color-text-secondary)"
                                           onmouseover="this.style.backgroundColor='var(--color-surface-subtle)'"
                                           onmouseout="this.style.backgroundColor=''">
                                            <i class="fas fa-user-plus" style="color: var(--color-widget-primary-from)"></i>
                                            <span>Hinzufügen</span>
                                        </a>
                                    @endcan
                                    @can('edit groups')
                                        @if(!$group->owner_id)
                                            <form action="{{ route('groups.toggle-active', $group) }}" method="POST">
                                                @csrf
                                                <button type="submit"
                                                        class="flex items-center gap-3 px-4 py-2 text-sm w-full text-left {{ $group->active ? 'text-orange-700 hover:bg-orange-50' : 'text-green-700 hover:bg-green-50' }} transition-colors">
                                                    <i class="fas {{ $group->active ? 'fa-toggle-off text-orange-500' : 'fa-toggle-on text-green-600' }}"></i>
                                                    <span>{{ $group->active ? 'Gruppe deaktivieren' : 'Gruppe aktivieren' }}</span>
                                                </button>
                                            </form>
                                        @endif
                                        @php
                                            $messengerActive = \App\Model\Module::firstWhere('setting', 'Eltern-Nachrichten')?->options['active'] ?? false;
                                        @endphp
                                        @if($messengerActive && !$group->owner_id)
                                            <form action="{{ route('groups.toggle-chat', $group) }}" method="POST">
                                                @csrf
                                                <button type="submit"
                                                        class="flex items-center gap-3 px-4 py-2 text-sm w-full text-left {{ $group->has_chat ? 'text-orange-700 hover:bg-orange-50' : 'text-green-700 hover:bg-green-50' }} transition-colors">
                                                    <i class="fas {{ $group->has_chat ? 'fa-comment-slash text-orange-500' : 'fa-comments text-green-600' }}"></i>
                                                    <span>{{ $group->has_chat ? 'Gruppen-Chat deaktivieren' : 'Gruppen-Chat aktivieren' }}</span>
                                                </button>
                                            </form>
                                        @endif
                                    @endcan
                                    @if( auth()->user()->can('delete groups') or $group->owner_id == auth()->user()->id)
                                        <div class="border-t mt-2 pt-2 px-4" style="border-color: var(--color-card-border)">
                                            <p class="text-xs text-red-700 font-medium mb-2">
                                                Soll diese Gruppe gelöscht werden? Dies muss per Passwort bestätigt werden.
                                            </p>
                                            <form method="post"
                                                  action="{{url('groups/'.$group->id.'/delete')}}"
                                                  class="space-y-2">
                                                @csrf
                                                @method('delete')
                                                <input name="passwort" type="password"
                                                       placeholder="Passwort eingeben"
                                                       class="w-full px-3 py-2 border-2 rounded-lg transition-all duration-200 outline-none text-sm"
                                                       style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary)">
                                                <button type="submit"
                                                        class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-medium rounded-lg transition-colors duration-200">
                                                    <i class="fas fa-trash"></i>
                                                    Gruppe endgültig löschen
                                                </button>
                                            </form>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endcan
                    </div>
                    @canany(['edit groups', 'create own group'])
                        <div class="mt-2 pt-2 border-t" style="border-color: rgba(255,255,255,0.3)">
                            <p class="text-sm mb-0" style="color: rgba(255,255,255,0.85)">
                                <i class="fas fa-users mr-1"></i>
                                Es gibt {{$group->users->count()}} Benutzer
                                @if($group->has_chat)
                                    &nbsp;·&nbsp;<i class="fas fa-comments mr-1"></i>Chat aktiv
                                @endif
                            </p>
                        </div>
                    @endcan
                </div>
                <!-- Card Body -->
                <div class="p-4">
                    @can('edit groups')
                        <div class="overflow-x-auto">
                            <table class="w-full border rounded-lg overflow-hidden" style="border-color: var(--color-card-border)">
                                <thead style="background-color: var(--color-surface-subtle)">
                                    <tr>
                                        <th class="px-4 py-3 text-left text-sm font-semibold" style="color: var(--color-text-secondary)">Name</th>
                                        <th class="px-4 py-3 text-left text-sm font-semibold" style="color: var(--color-text-secondary)">E-Mail</th>
                                        <th class="px-4 py-3 text-left text-sm font-semibold" style="color: var(--color-text-secondary)">Telefon</th>
                                        <th class="px-4 py-3 text-left text-sm font-semibold" style="color: var(--color-text-secondary)"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y" style="border-color: var(--color-card-border)">
                                    @foreach($group->users as $user)
                                        <tr class="transition-colors"
                                            onmouseover="this.style.backgroundColor='var(--color-surface-subtle)'"
                                            onmouseout="this.style.backgroundColor=''">
                                            <td class="px-4 py-3" style="color: var(--color-text-primary)">
                                                @can('edit user')
                                                    <a href="{{url('users/'.$user->id)}}"
                                                       class="inline-flex items-center gap-2 font-medium hover:underline"
                                                       style="color: var(--color-widget-primary-from)">
                                                        <i class="fas fa-user-edit"></i>
                                                        {{$user->name}}
                                                    </a>
                                                @else
                                                    {{$user->name}}
                                                @endcan
                                            </td>
                                            <td class="px-4 py-3">
                                                @php($contactMail = $user->groupContactMailFor(auth()->user()))
                                                @if(filled($contactMail))
                                                    <a href="mailto:{{$contactMail}}"
                                                       class="hover:underline"
                                                       style="color: var(--color-widget-primary-from)">
                                                        {{$contactMail}}
                                                    </a>
                                                    @if($user->showsAccountMailTo(auth()->user()))
                                                        <span class="block text-xs" style="color: var(--color-text-secondary)">(Konto-E-Mail, nicht öffentlich)</span>
                                                    @endif
                                                @endif
                                            </td>
                                            <td class="px-4 py-3">
                                                @if($user->publicPhone !="")
                                                    <a href="tel:{{$user->publicPhone}}"
                                                       class="hover:underline"
                                                       style="color: var(--color-widget-primary-from)">
                                                        {{$user->publicPhone}}
                                                    </a>
                                                @endif
                                            </td>
                                            <td class="px-4 py-3">
                                                @if(auth()->user()->can('create own group') and $group->owner_id == auth()->user()->id)
                                                    <form action="{{url('groups/'.$group->id.'/removeUser')}}"
                                                          method="post">
                                                        @csrf
                                                        <input type="hidden" name="user_id" value="{{$user->id}}">
                                                        <button type="submit"
                                                                class="inline-flex items-center justify-center p-2 text-red-600 hover:bg-red-50 rounded-lg transition-all duration-200">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="space-y-4">
                            @foreach($group->users as $user)
                                     <div class="border rounded-lg p-3 hover:shadow-md transition-all duration-200"
                                          style="border-color: var(--color-card-border)"
                                          onmouseover="this.style.borderColor='var(--color-widget-primary-from)'"
                                          onmouseout="this.style.borderColor='var(--color-card-border)'">
                                    <div class="flex items-center gap-2 mb-2">
                                        @can('edit user')
                                            <a href="{{url('user/'.$user->id)}}"
                                               class="inline-flex items-center justify-center p-2 rounded-lg transition-all duration-200"
                                               style="color: var(--color-widget-primary-from)"
                                               onmouseover="this.style.backgroundColor='var(--color-surface-subtle)'"
                                               onmouseout="this.style.backgroundColor=''">
                                                <i class="fas fa-user-edit"></i>
                                            </a>
                                        @endcan
                                        <span class="font-semibold" style="color: var(--color-text-primary)">{{$user->name}}</span>
                                    </div>
                                    @if($user->publicMail !="")
                                        <div class="flex items-center gap-2 text-sm mb-1" style="color: var(--color-text-secondary)">
                                            <i class="fas fa-envelope" style="color: var(--color-widget-primary-from)"></i>
                                            <a href="mailto:{{$user->publicMail}}"
                                               class="hover:underline break-all"
                                               style="color: var(--color-widget-primary-from)">
                                                {{$user->publicMail}}
                                            </a>
                                        </div>
                                    @endif
                                    @if($user->publicPhone !="")
                                        <div class="flex items-center gap-2 text-sm" style="color: var(--color-text-secondary)">
                                            <i class="fas fa-phone" style="color: var(--color-widget-success-from)"></i>
                                            <a href="tel:{{$user->publicPhone}}"
                                               class="hover:underline"
                                               style="color: var(--color-widget-primary-from)">
                                                {{$user->publicPhone}}
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endcan
                </div>
            </div>
        @endforeach
        @if(auth()->user()->can('edit groups') or auth()->user()->can('create own group'))
            <!-- Eigene Gruppe anlegen -->
            @can('create own group')
                <div class="rounded-lg shadow-lg overflow-hidden" style="background-color: var(--color-card-bg); border: 1px solid var(--color-card-border)">
                    @if ($errors->any())
                        <div class="p-4">
                            <div class="flex items-start gap-3 p-3 bg-red-50 border-l-4 border-red-500 rounded">
                                <i class="fas fa-times-circle text-red-600 mt-1"></i>
                                <div class="flex-1">
                                    <ul class="list-disc list-inside text-red-700 text-sm mb-0">
                                        @foreach ($errors->all() as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            </div>
                        </div>
                    @endif
                    <div class="px-4 py-3 border-b"
                         style="background: linear-gradient(to right, var(--color-widget-success-from), var(--color-widget-success-to)); border-color: var(--color-widget-success-border)">
                        <h5 class="text-lg font-bold flex items-center gap-2 mb-0" style="color: var(--color-widget-header-text)">
                            <i class="fas fa-plus-circle"></i>
                            Eigene Gruppe anlegen
                        </h5>
                    </div>
                    <div class="p-4">
                        <p class="text-sm mb-4" style="color: var(--color-text-secondary)">
                            Eigene Gruppen werden vom Ersteller verwaltet (Personen hinzufügen etc.). Die Gruppe ist
                            nicht öffentlich und kann nur vom Ersteller gesehen und genutzt werden.
                            Persönliche Gruppen werden grundsätzlich
                            zum {{config('app.own_groups_delete', \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', '2020-07-01 00:00:00')->format('d.m.Y'))}} gelöscht.
                        </p>
                        <form action="{{url('groups/own')}}" method="post" class="space-y-4">
                            @csrf
                            <div>
                                <label class="block text-sm font-medium mb-2" style="color: var(--color-text-secondary)">Name</label>
                                <input type="text"
                                       class="w-full px-4 py-2 border-2 rounded-lg transition-all duration-200 outline-none"
                                       style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary)"
                                       placeholder="Name der Gruppe"
                                       name="name"
                                       value="{{old('name')}}"
                                       required>
                            </div>
                            <button type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 text-white font-medium rounded-lg transition-colors duration-200"
                                    style="background-color: var(--color-widget-success-from)">
                                <i class="fas fa-save"></i>
                                Speichern
                            </button>
                        </form>
                    </div>
                </div>
            @endcan
            <!-- Globale Gruppe anlegen -->
            @can('edit groups')
                <div class="rounded-lg shadow-lg overflow-hidden" style="background-color: var(--color-card-bg); border: 1px solid var(--color-card-border)">
                    <div class="px-4 py-3 border-b"
                         style="background: linear-gradient(to right, var(--color-widget-accent-from), var(--color-widget-accent-to)); border-color: var(--color-widget-accent-border)">
                        <h5 class="text-lg font-bold flex items-center gap-2 mb-0" style="color: var(--color-widget-header-text)">
                            <i class="fas fa-globe"></i>
                            Globale Gruppe anlegen
                        </h5>
                    </div>
                    <div class="p-4">
                        <p class="text-sm mb-4" style="color: var(--color-text-secondary)">
                            Die hier angelegten Gruppen stehen allen Benutzern zur Verfügung.
                        </p>
                        <form action="{{url('groups')}}" method="post" class="space-y-4">
                            @csrf
                            <div class="grid grid-cols-1 md:grid-cols-12 gap-4">
                                <div class="md:col-span-6">
                                    <label class="block text-sm font-medium mb-2" style="color: var(--color-text-secondary)">Name</label>
                                    <input type="text"
                                           class="w-full px-4 py-2 border-2 rounded-lg transition-all duration-200 outline-none"
                                           style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary)"
                                           placeholder="Name der Gruppe"
                                           name="name"
                                           value="{{old('name')}}"
                                           required>
                                </div>
                                <div class="md:col-span-4">
                                    <label class="block text-sm font-medium mb-2" style="color: var(--color-text-secondary)">Bereich</label>
                                    <input type="text"
                                           class="w-full px-4 py-2 border-2 rounded-lg transition-all duration-200 outline-none"
                                           style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary)"
                                           name="bereich"
                                           placeholder="Bereich der Gruppe"
                                           value="{{old('bereich')}}">
                                </div>

                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium mb-2" style="color: var(--color-text-secondary)">Benutzer aus Gruppe übernehmen</label>
                                    <select name="copy_user_from_group" class="w-full px-4 py-2 border-2 rounded-lg transition-all duration-200 outline-none" style="border-color: var(--color-input-border); background-color: var(--color-input-bg); color: var(--color-text-primary)">
                                        <option value="">Keine</option>
                                        @foreach($groups as $group)
                                            <option value="{{$group->id}}">{{$group->name}}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium mb-2" style="color: var(--color-text-secondary)">Geschützt</label>
                                    <label class="relative inline-flex items-center cursor-pointer mt-2">
                                        <input type="checkbox" name="protected" value="1"
                                               class="sr-only peer" {{ old('protected') ? 'checked="checked"' : '' }}>
                                        <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-indigo-600"></div>
                                    </label>
                                </div>
                            </div>
                            <button type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 text-white font-medium rounded-lg transition-colors duration-200"
                                    style="background-color: var(--color-widget-accent-from)">
                                <i class="fas fa-save"></i>
                                Speichern
                            </button>
                        </form>
                    </div>
                </div>
            @endcan
        @endif
    </div>
@endsection
