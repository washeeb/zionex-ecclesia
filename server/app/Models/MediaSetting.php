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
    ];

    /** Keys that are not secrets: shown back so they can be checked. */
    public const PLAIN = ['account_id', 'token_id', 'client_id'];

    protected $hidden = ['credentials'];

    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $attributes = ['version' => 1, 'public_pages' => false, 'youtube_privacy' => 'public'];

    protected function casts(): array
    {
        return ['public_pages' => 'boolean', 'credentials' => 'encrypted:array'];
    }

    public function auditRedacted(): array
    {
        return ['credentials'];
    }

    /** Every key filled in (and, for YouTube, the channel connected). */
    public function streamReady(): bool
    {
        $keys = self::KEYS[$this->stream_provider] ?? null;

        return $keys !== null && collect($keys)->keys()->every(fn ($k) => filled($this->credentials[$k] ?? null))
            && ($this->stream_provider !== 'youtube' || filled($this->credentials['refresh_token'] ?? null));
    }
}
