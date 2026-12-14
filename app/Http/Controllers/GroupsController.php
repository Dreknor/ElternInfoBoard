<?php

namespace App\Http\Controllers;

use App\Http\Requests\AddUserToOwnGroupRequest;
use App\Http\Requests\CreateGroupRequest;
use App\Http\Requests\CreateOwnGroupRequest;
use App\Model\Conversation;
use App\Model\Group;
use App\Model\User;
use App\Scopes\GetGroupsScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class GroupsController extends Controller
{
    /**
     * @return View
     */
    public function index(Request $request)
    {
        $showInactive = $request->boolean('inactive');
        $showPrivate = $request->boolean('private');

        if (auth()->user()->canAny(['edit groups', 'delete groups'])) {
            // Private Gruppen anderer Nutzer nur mit 'delete groups' einblenden
            $showPrivate = $showPrivate && auth()->user()->can('delete groups');

            $groups = Group::with('users')
                ->when($showPrivate, function (Builder $query) {
                    $query->withoutGlobalScope(GetGroupsScope::class);
                })
                ->when(! $showInactive, function (Builder $query) {
                    $query->where('active', true);
                })
                ->get();
        } elseif (auth()->user()->can('view groups')) {
            $groups = auth()->user()->groups;
            $groups = $groups->merge(auth()->user()->ownGroups);
            $groups = $groups->where('active', true)->values();
        } else {
            return redirect(url('/'))->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        // Natürliche Sortierung nach Name, damit z.B. "Klassenstufe 10" nach
        // "Klassenstufe 9" statt nach "Klassenstufe 1" einsortiert wird.
        $groups = $groups->sortBy('name', SORT_NATURAL)->values();

        return view('groups.index')->with([
            'groups' => $groups,
            'showInactive' => $showInactive,
            'showPrivate' => $showPrivate,
        ]);
    }

    /**
     * erstellt neue Gruppe
     *
     * @return RedirectResponse
     */
    public function store(CreateGroupRequest $createGroupRequest)
    {
        if (! auth()->user()->can('view groups')) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        $group = new Group($createGroupRequest->validated());
        $group->save();

        if ($createGroupRequest->filled('copy_user_from_group')) {
            $sourceGroup = Group::find($createGroupRequest->input('copy_user_from_group'));
            if ($sourceGroup) {
                $group->users()->sync($sourceGroup->users->pluck('id')->toArray());
            }
        }

        Cache::forget('groups');
        Cache::remember('groups', 60 * 5, function () {
            return Group::active()->get();
        });

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Gruppe wurde erstellt',
        ]);
    }

    public function storeOwnGroup(CreateOwnGroupRequest $request)
    {
        $group = new Group($request->validated());
        $group->owner_id = auth()->user()->id;
        $group->save();

        Cache::forget('groups');

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Gruppe wurde erstellt',
        ]);

    }

    public function addUserToOwnGroup(Group $group)
    {
        if ($group->owner->id !== auth()->id()) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        return view('groups.addUser')->with([
            'group' => $group,
            'users' => User::whereDoesntHave('groups', function (Builder $query) use ($group) {
                $query->where('group_id', $group->id);
            })->get(),
        ]);
    }

    public function storeUserToOwnGroup(AddUserToOwnGroupRequest $request, Group $group)
    {
        if ($group->owner->id !== auth()->id()) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        $group->users()->syncWithoutDetaching($request->user_id);

        // Neues Mitglied auch in die aktive Gruppenkonversation aufnehmen (falls vorhanden)
        $conversation = Conversation::withoutGlobalScopes()
            ->where('group_id', $group->id)
            ->where('type', 'group')
            ->where('is_active', true)
            ->first();

        if ($conversation) {
            $conversation->users()->syncWithoutDetaching([
                $request->user_id => ['joined_at' => now()],
            ]);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Benutzer wurde hinzugefügt.',
        ]);
    }

    public function removeUserFromOwnGroup(Request $request, Group $group)
    {
        if ($group->owner->id !== auth()->id()) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        if (! $group->users->contains($request->user_id)) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Benutzer ist nicht in der Gruppe.',
            ]);
        }

        $group->users()->detach($request->user_id);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Benutzer wurde entfernt.',
        ]);
    }

    /**
     * Löscht die angegebene Gruppe
     *
     * @return RedirectResponse|void
     */
    public function delete(Request $request, int $group)
    {
        // Private Gruppen anderer Nutzer werden durch den GetGroupsScope ausgeblendet.
        // Nutzer mit 'delete groups' sehen diese in der Übersicht und müssen sie
        // daher auch löschen können – sonst schlägt das Route-Model-Binding mit 404 fehl.
        $group = Group::withoutGlobalScope(GetGroupsScope::class)->findOrFail($group);

        if (! auth()->user()->can('delete groups') and $group->owner_id !== auth()->id()) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        $request->validate([
            'passwort' => ['required', 'string'],
        ]);

        if (! Hash::check($request->passwort, auth()->user()->password)) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Das Passwort ist nicht korrekt. Die Gruppe wurde nicht gelöscht.',
            ]);
        }

        $group->users()->sync([]);
        $group->posts()->sync([]);
        $group->termine()->sync([]);
        $group->listen()->sync([]);
        $group->media()->delete();
        $group->delete();

        return redirect()->back()->with([
            'type' => 'warning',
            'Meldung' => 'Gruppe wurde gelöscht.',
        ]);
    }

    public function deletePrivateGroups()
    {
        $groups = Group::whereNot('owner_id', null)->get();
        foreach ($groups as $group) {
            $group->users()->sync([]);
            $group->posts()->sync([]);
            $group->termine()->sync([]);
            $group->listen()->sync([]);
            $group->media()->delete();
            $group->delete();
        }
    }

    /**
     * Gruppe aktivieren oder deaktivieren. Deaktivierte Gruppen tauchen im
     * Gruppen-Modul (standardmäßig), bei der Erstellung von Inhalten und in
     * den Nachrichten-Filtern nicht mehr auf, bleiben aber inklusive ihrer
     * bestehenden Verknüpfungen erhalten und können jederzeit reaktiviert werden.
     */
    public function toggleActive(Group $group): RedirectResponse
    {
        if (! auth()->user()->can('edit groups')) {
            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        $group->update(['active' => ! $group->active]);

        return redirect()->back()->with([
            'type'    => 'success',
            'Meldung' => 'Gruppe "'.$group->name.'" wurde '.($group->active ? 'aktiviert' : 'deaktiviert').'.',
        ]);
    }

    /**
     * Gruppen-Chat für eine Gruppe aktivieren oder deaktivieren.
     * Wird automatisch eine Conversation angelegt bzw. deaktiviert.
     */
    public function toggleChat(Group $group): RedirectResponse
    {
        if (! auth()->user()->can('edit groups')) {
            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Berechtigung fehlt.',
            ]);
        }

        if ($group->has_chat) {
            // Chat deaktivieren
            Conversation::withoutGlobalScopes()
                ->where('group_id', $group->id)
                ->where('type', 'group')
                ->update(['is_active' => false]);

            $group->update(['has_chat' => false]);

            return redirect()->back()->with([
                'type'    => 'success',
                'Meldung' => 'Gruppen-Chat für "' . $group->name . '" wurde deaktiviert.',
            ]);
        }

        // Chat aktivieren
        $group->update(['has_chat' => true]);

        // Bestehende Konversation suchen – inkl. soft-deleted (withoutGlobalScopes entfernt SoftDeletingScope)
        $conv = Conversation::withoutGlobalScopes()
            ->where('group_id', $group->id)
            ->where('type', 'group')
            ->first();

        if ($conv) {
            // Ggf. wiederherstellen und reaktivieren
            if ($conv->trashed()) {
                $conv->restore();
            }
            $conv->update(['is_active' => true]);
        } else {
            $conv = Conversation::create([
                'group_id'    => $group->id,
                'type'        => 'group',
                'title'       => $group->name,
                'created_by'  => auth()->id(),
                'is_active'   => true,
            ]);
        }

        // Alle Gruppenmitglieder zur Konversation hinzufuegen (ohne Duplikate)
        // intval() sichert konsistente Typen fuer array_diff
        $groupUserIds    = DB::table('group_user')
            ->where('group_id', $group->id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $existingUserIds = $conv->users()
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $newUserIds = array_values(array_diff($groupUserIds, $existingUserIds));

        if (! empty($newUserIds)) {
            // syncWithoutDetaching verhindert Duplicate-Key-Fehler bei Race Conditions
            $attachData = collect($newUserIds)
                ->mapWithKeys(fn ($id) => [$id => ['joined_at' => now()]])
                ->all();
            $conv->users()->syncWithoutDetaching($attachData);
        }

        return redirect()->back()->with([
            'type'    => 'success',
            'Meldung' => 'Gruppen-Chat fuer "' . $group->name . '" wurde aktiviert. ' . count($newUserIds) . ' Mitglieder hinzugefuegt.',
        ]);

    }
}
