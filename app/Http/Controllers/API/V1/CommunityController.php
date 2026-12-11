<?php

namespace App\Http\Controllers\API\V1;

use App\Model\Site;
use App\Model\SiteBlockFiles;
use App\Model\SiteBlockImages;
use App\Model\SiteBlockText;
use App\Services\App\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Infoseiten der Schule (Elternrat: `ElternratController`).
 *
 * @group Seiten & Elternrat
 */
class CommunityController extends ApiController
{
    /** Aktive Infoseiten der eigenen Gruppen. */
    public function sites(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->visibleSites($request)->get(['sites.id', 'sites.name', 'sites.updated_at'])
            ->map(fn (Site $s) => ['id' => $s->id, 'name' => $s->name, 'updated_at' => $s->updated_at?->toIso8601String()])]);
    }

    /** Infoseite mit Blöcken (Text als bereinigtes HTML, Bilder, Dateien). */
    public function site(Request $request, int $site): JsonResponse
    {
        $site = $this->visibleSites($request)->findOrFail($site);
        $blocks = $site->blocks()->orderBy('position')->with('block')->get();

        return response()->json(['data' => [
            'id' => $site->id,
            'name' => $site->name,
            'blocks' => $blocks->map(function ($b) {
                $content = $b->block;
                $media = fn ($m) => [
                    'uuid' => $m->uuid,
                    'name' => $m->name ?: $m->file_name,
                    'mime_type' => $m->mime_type,
                    'size' => $m->size,
                    'url' => \App\Services\App\MediaAccess::downloadUrl($m),
                ];

                return [
                    'id' => $b->id,
                    'title' => $b->title,
                    'type' => match (true) {
                        $content instanceof SiteBlockText => 'text',
                        $content instanceof SiteBlockImages => 'images',
                        $content instanceof SiteBlockFiles => 'files',
                        default => 'unknown',
                    },
                    'html' => $content instanceof SiteBlockText ? HtmlSanitizer::clean((string) $content->content) : null,
                    'media' => ($content instanceof SiteBlockImages || $content instanceof SiteBlockFiles)
                        ? $content->getMedia()->map($media)->values() : [],
                ];
            })->values(),
        ]]);
    }

    private function visibleSites(Request $request)
    {
        $user = $request->user();

        return Site::query()
            ->where('is_active', true)
            ->when(! $user->can('view sites'), fn ($q) => $q->whereExists(function ($sub) use ($user) {
                $sub->selectRaw(1)->from('site_group')
                    ->join('group_user', 'site_group.group_id', '=', 'group_user.group_id')
                    ->whereColumn('site_group.site_id', 'sites.id')
                    ->where('group_user.user_id', $user->id);
            }))
            ->orderBy('name');
    }
}
