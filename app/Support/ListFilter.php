<?php

namespace App\Support;

use App\Enums\GuardianRight;
use App\Model\Post;
use App\Model\Termin;
use App\Model\User;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Filter für die Listen „Alle Nachrichten“ und „Alle Termine“.
 *
 * Gefiltert wird im Browser (public/js/list-filter.js). Diese Klasse liefert
 * die Filteroptionen (Kinder, Gruppen) und die data-Attribute der Einträge.
 * Ein Kind steht für die Gruppen, aus denen sich die Mitgliedschaften seiner
 * Bezugspersonen ableiten (Klasse, Gruppe, weitere Gruppen, AGs).
 */
class ListFilter
{
    /**
     * @param  Collection<int, Post|Termin>  $items
     * @return array{children: list<array{id:int,label:string,groups:list<int>}>, groups: list<array{id:int,name:string}>}
     */
    public static function options(User $user, Collection $items): array
    {
        $groups = $items
            ->flatMap(fn ($item) => $item->exists ? $item->groups : collect())
            ->unique('id')
            ->sortBy(fn ($group) => Str::lower($group->name), SORT_NATURAL)
            ->map(fn ($group) => ['id' => (int) $group->id, 'name' => (string) $group->name])
            ->values();

        $children = $user->children(GuardianRight::Information)
            ->sortBy(fn ($child) => Str::lower($child->first_name.' '.$child->last_name))
            ->values();

        // Gleiche Vornamen (Geschwister, Patchwork) unterscheidbar machen
        $duplicateFirstNames = $children->countBy('first_name')->filter(fn ($count) => $count > 1);

        $childOptions = $children->map(function ($child) use ($duplicateFirstNames) {
            $label = (string) $child->first_name;
            if ($duplicateFirstNames->has($child->first_name) && $child->last_name) {
                $label .= ' '.Str::substr($child->last_name, 0, 1).'.';
            }

            $className = $child->class?->name ?? $child->group?->name;

            return [
                'id' => (int) $child->id,
                'label' => $label,
                'hint' => $className,
                'groups' => $child->derivedGroupIds(),
            ];
        })->values();

        return [
            'children' => $childOptions->all(),
            'groups' => $groups->all(),
        ];
    }

    /**
     * data-Attribute eines Beitrags.
     */
    public static function postAttributes(Post $post, bool $countable = true): HtmlString
    {
        $kinds = [];
        if (in_array($post->type, ['pflicht', 'wahl'], true)) {
            $kinds[] = 'aufgabe';
        }
        if (! is_null($post->rueckmeldung)) {
            $kinds[] = 'rueckmeldung';
        }
        if ((int) $post->read_receipt === 1) {
            $kinds[] = 'lesebestaetigung';
        }
        if ($post->created_at && $post->created_at->greaterThanOrEqualTo(now()->subDays(7))) {
            $kinds[] = 'neu';
        }

        $text = $post->header.' '.Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $post->news))), 1500, '');

        return self::attributes([
            'groups' => $post->groups->pluck('id')->all(),
            'personal' => $post->groups->isEmpty(),
            'kinds' => $kinds,
            'text' => $text,
            'countable' => $countable,
        ]);
    }

    /**
     * data-Attribute eines Termins (auch der ungespeicherten Reinigungs-Termine).
     */
    public static function terminAttributes(Termin $termin): HtmlString
    {
        $isCleaning = (bool) ($termin->sourceUrl ?? false);
        $groups = $termin->exists ? $termin->groups->pluck('id')->all() : [];
        $end = $termin->ende ?? $termin->start;

        $kinds = [];
        if ($termin->ende && $termin->start->format('Y-m-d') !== $termin->ende->format('Y-m-d')) {
            $kinds[] = 'mehrtaegig';
        }
        if ($isCleaning) {
            $kinds[] = 'reinigung';
        }

        return self::attributes([
            'groups' => $groups,
            'personal' => $isCleaning || $groups === [],
            'kinds' => $kinds,
            'text' => (string) $termin->terminname,
            'start' => $termin->start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'countable' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function attributes(array $data): HtmlString
    {
        $attributes = [
            'data-filter-item' => '',
            'data-filter-groups' => implode(' ', array_map('intval', $data['groups'])),
            'data-filter-personal' => $data['personal'] ? '1' : '0',
            'data-filter-kinds' => implode(' ', $data['kinds']),
            'data-filter-text' => Str::lower($data['text']),
        ];
        if (isset($data['start'])) {
            $attributes['data-filter-start'] = $data['start'];
            $attributes['data-filter-end'] = $data['end'];
        }
        if ($data['countable']) {
            $attributes['data-filter-countable'] = '';
        }

        return new HtmlString(collect($attributes)
            ->map(fn ($value, $name) => $value === '' ? $name : $name.'="'.e($value).'"')
            ->implode(' '));
    }
}
