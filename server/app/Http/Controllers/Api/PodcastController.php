<?php

namespace App\Http\Controllers\Api;

use App\Domain\Media\Podcast;
use App\Models\PodcastEpisode;
use App\Models\PodcastSetting;
use App\Models\Sermon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The church's podcast in the back office (part 10c, paid extra `media`). */
final class PodcastController
{
    use Concerns;

    public function show(Request $request, Podcast $podcast): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($podcast->mayRun($me), 403, 'You may not do that here.');
        $s = $podcast->settings($me->church_id);
        $episodes = PodcastEpisode::query()->where('church_id', $me->church_id)->with('sermon:id,title')->orderByDesc('created_at')->limit(1000)->get();

        return response()->json([
            'settings' => $s->only(['mode', 'is_open', 'title', 'author', 'description', 'language', 'category', 'subcategory', 'explicit', 'owner_name', 'owner_email',
                'host_feed_url', 'apple_url', 'spotify_url', 'other_url']) + ['has_artwork' => (bool) $s->artwork_path],
            'categories' => PodcastSetting::CATEGORIES, 'feed_url' => url('/podcast/feed.xml'), 'page_url' => url('/podcast'),
            'artwork_url' => $s->artwork_path ? url('/podcast/artwork').'?v='.$s->version : null,
            'upload_limit_bytes' => Podcast::uploadLimit(), 'upload_wanted_bytes' => Podcast::wantedLimit(),
            'sermons' => Sermon::query()->where('church_id', $me->church_id)->orderByDesc('preached_on')->limit(200)->get(['id', 'title', 'preached_on', 'speaker']),
            'episodes' => $episodes->map(fn (PodcastEpisode $e) => ['id' => $e->id, 'title' => $e->title, 'description' => $e->description,
                'sermon' => $e->sermon ? ['id' => $e->sermon_id, 'title' => $e->sermon->title] : null, 'duration_seconds' => $e->duration_seconds,
                'audio_bytes' => $e->audio_bytes, 'season' => $e->season, 'episode' => $e->episode, 'is_published' => $e->is_published,
                'published_at' => $e->published_at?->toIso8601String(), 'audio_url' => url('/podcast/audio/'.$e->id.'.'.$e->extension())]),
        ]);
    }

    public function saveSettings(Request $request, Podcast $podcast): JsonResponse
    {
        $podcast->saveSettings($this->me($request), $request->validate(['mode' => 'required|in:zoe,host', 'is_open' => 'boolean', 'title' => 'nullable|string|max:150',
            'author' => 'nullable|string|max:150', 'description' => 'nullable|string|max:4000', 'language' => 'nullable|string|max:10', 'category' => 'required|string|max:60',
            'subcategory' => 'nullable|string|max:60', 'explicit' => 'boolean', 'owner_name' => 'nullable|string|max:150', 'owner_email' => 'nullable|string|max:150',
            'host_feed_url' => 'nullable|string|max:500', 'apple_url' => 'nullable|string|max:500', 'spotify_url' => 'nullable|string|max:500', 'other_url' => 'nullable|string|max:500']));

        return response()->json(['ok' => true]);
    }

    public function artwork(Request $request, Podcast $podcast): JsonResponse
    {
        $request->validate(['artwork' => 'required|file']);
        $podcast->setArtwork($this->me($request), $request->file('artwork'));

        return response()->json(['ok' => true]);
    }

    public function store(Request $request, Podcast $podcast): JsonResponse
    {
        $d = $request->validate(['audio' => 'required|file', 'title' => 'nullable|string|max:200', 'description' => 'nullable|string|max:10000', 'sermon_id' => 'nullable|uuid',
            'duration_seconds' => 'nullable|integer', 'season' => 'nullable|integer', 'episode' => 'nullable|integer', 'is_published' => 'boolean']);
        $e = $podcast->addEpisode($this->me($request), $request->file('audio'), $d);

        return response()->json(['id' => $e->id], 201);
    }

    public function update(Request $request, Podcast $podcast, string $id): JsonResponse
    {
        $d = $request->validate(['title' => 'nullable|string|max:200', 'description' => 'nullable|string|max:10000', 'sermon_id' => 'nullable|uuid',
            'season' => 'nullable|integer', 'episode' => 'nullable|integer', 'is_published' => 'boolean']);
        $podcast->updateEpisode($this->me($request), $this->episode($request, $id), $d);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, Podcast $podcast, string $id): JsonResponse
    {
        $podcast->removeEpisode($this->me($request), $this->episode($request, $id), (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    private function episode(Request $request, string $id): PodcastEpisode
    {
        return PodcastEpisode::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
