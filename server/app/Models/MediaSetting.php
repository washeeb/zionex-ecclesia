<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The church's media choices (part 10): whether the watch and sermon pages are public, its Cloudflare address, and the
 * provider Zoe sets up live streams with, with that provider's keys (encrypted; never shown back, never in the audit
 * trail or the outbox).
 */
class MediaSetting extends Model
{
    /** The keys each provider needs, with their labels. YouTube's refresh token comes from connecting, not typing. */
    public const KEYS = [
        'cloudflare' => ['account_id' => 'Account ID', 'api_token' => 'API token (with Stream: Edit)'],
        'mux' => ['token_id' => 'Access token ID', 'token_secret' => 'Secret key'],
        'youtube' => ['client_id' => 'OAuth client ID', 'client_secret' => 'OAuth client secret'],
        'own' => ['hls_url' => 'Player address (https://…)', 'rtmp_url' => 'Address for the streaming software (rtmp://…)',
            'playback_url' => 'Recordings address, as Zoe reaches it', 'api_url' => 'Control address, as Zoe reaches it'],
    ];

    /** Shown filled in for the church's own media server: MediaMTX's usual addresses on the same machine. */
    public const OWN_DEFAULTS = ['playback_url' => 'http://127.0.0.1:9996', 'api_url' => 'http://127.0.0.1:9997'];

    /** Keys that are not secrets: shown back so they can be checked. */
    public const PLAIN = ['account_id', 'token_id', 'client_id', 'hls_url', 'rtmp_url', 'playback_url', 'api_url'];

    /** The church's own cloud storage (Amazon S3 or S3-compatible): what to fill in, with labels. */
    public const CLOUD_KEYS = ['endpoint' => 'Service address (empty for Amazon S3)', 'region' => 'Region', 'bucket' => 'Bucket',
        'key' => 'Access key ID', 'secret' => 'Secret access key'];

    /** Cloud keys that are not secrets: shown back so they can be checked. */
    public const CLOUD_PLAIN = ['endpoint', 'region', 'bucket', 'key'];

    protected $hidden = ['credentials', 'cloud_credentials'];

    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $attributes = ['version' => 1, 'public_pages' => false, 'youtube_privacy' => 'public', 'listen_type' => 'audio/mpeg', 'file_storage' => 'server'];

    protected function casts(): array
    {
        return ['public_pages' => 'boolean', 'credentials' => 'encrypted:array', 'cloud_credentials' => 'encrypted:array'];
    }

    public function auditRedacted(): array
    {
        return ['credentials', 'cloud_credentials'];
    }

    /** Bucket, region and both keys filled in (the address only for services other than Amazon S3). */
    public function cloudReady(): bool
    {
        $c = (array) ($this->cloud_credentials ?? []);

        return collect(['region', 'bucket', 'key', 'secret'])->every(fn ($k) => filled($c[$k] ?? null));
    }

    /** The church's own media server's player address, when that is the provider. */
    public function ownPlayer(): ?string
    {
        return $this->stream_provider === 'own' ? (($this->credentials ?? [])['hls_url'] ?? null) : null;
    }

    /** Every key filled in (and, for YouTube, the channel connected). */
    public function streamReady(): bool
    {
        $keys = self::KEYS[$this->stream_provider] ?? null;

        return $keys !== null && collect($keys)->keys()->every(fn ($k) => filled($this->credentials[$k] ?? null))
            && ($this->stream_provider !== 'youtube' || filled($this->credentials['refresh_token'] ?? null))
            && ($this->stream_provider !== 'own' || filled($this->credentials['token'] ?? null));
    }
}
