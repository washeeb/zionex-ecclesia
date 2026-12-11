<?php

namespace App\Http\Controllers;

use App\Domain\Media\Media;
use App\Domain\Media\Providers\OwnServer;
use App\Models\Church;
use App\Models\LiveStream;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The church's own media server asks here who may stream and who may watch (part 10d: MediaMTX with authMethod
 * http). A 2xx answer lets the request through; anything else refuses it.
 *
 * - publish: only to a live service Zoe made on this server, still coming up or live, with its own stream key;
 * - read: a live service coming up or live, while the church's public pages are open;
 * - playback and api (Zoe fetching recordings, checking the server): only as user "zoe" with Zoe's token.
 */
final class OwnMediaController
{
    public function __construct(private readonly Media $media) {}

    public function auth(Request $request): Response
    {
        $church = Church::query()->orderBy('created_at')->first();
        $s = $church ? $this->media->settings($church->id) : null;
        if (! $church || ! Media::on() || $s->stream_provider !== 'own') {
            return $this->no();
        }
        $action = (string) $request->json('action', '');
        $path = trim((string) $request->json('path', ''), '/');
        $user = (string) $request->json('user', '');
        $pass = (string) $request->json('password', '');
        if ($user === '' && $pass === '') {
            // RTMP sends them in the query of the address: ?user=…&pass=…
            parse_str((string) $request->json('query', ''), $q);
            $user = is_string($q['user'] ?? null) ? $q['user'] : '';
            $pass = is_string($q['pass'] ?? null) ? $q['pass'] : '';
        }
        $token = (string) (($s->credentials ?? [])['token'] ?? '');

        if (in_array($action, ['playback', 'api'], true)) {
            return $token !== '' && $user === 'zoe' && hash_equals($token, $pass) ? $this->yes() : $this->no();
        }
        if (! in_array($action, ['publish', 'read'], true) || ! preg_match('~^live/[a-z0-9]{8,40}$~', $path)) {
            return $this->no();
        }
        $l = LiveStream::query()->where('church_id', $church->id)->where('provider', 'own')->where('source_ref', $path)
            ->whereIn('status', ['scheduled', 'live'])->first();
        if (! $l) {
            return $this->no();
        }
        if ($action === 'publish') {
            $secret = $l->made_by_zoe ? OwnServer::secretOf($l->stream_key) : null;

            return $secret !== null && $pass !== '' && hash_equals($secret, $pass) ? $this->yes() : $this->no();
        }

        return $s->public_pages ? $this->yes() : $this->no();
    }

    private function yes(): Response
    {
        return response('', 200);
    }

    private function no(): Response
    {
        return response('', 401);
    }
}
