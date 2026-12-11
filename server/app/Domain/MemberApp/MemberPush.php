<?php

namespace App\Domain\MemberApp;

use App\Models\MemberAccount;
use App\Models\PushSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use RuntimeException;
use Throwable;

/**
 * Notifications on members' phones, even with the app closed (standard Web Push, part 11a). The message carries a
 * title, a short line and the page to open; nothing personal beyond what the member would see in the app. Sent after
 * the reply, so nobody waits for it; a phone that has gone away is forgotten. The same way the Suite sends them.
 */
final class MemberPush
{
    /** For tests: what would have been sent. */
    public static ?array $sent = null;

    /** The church's public key, which a phone needs to subscribe. Made once per church. */
    public function publicKey(string $churchId): string
    {
        return $this->keys($churchId)['publicKey'];
    }

    public function subscribe(MemberAccount $account, string $endpoint, string $publicKey, string $authToken, ?string $device): PushSubscription
    {
        if (! Str::startsWith($endpoint, 'https://') || mb_strlen($endpoint) > 2000) {
            throw new InvalidArgumentException('Not a push address.');
        }
        $hash = hash('sha256', $endpoint);
        $s = PushSubscription::query()->where('endpoint_hash', $hash)->first() ?? new PushSubscription(['endpoint_hash' => $hash]);
        $s->fill(['church_id' => $account->church_id, 'member_account_id' => $account->id, 'endpoint' => $endpoint, 'public_key' => $publicKey,
            'auth_token' => $authToken, 'device' => $device ? mb_substr($device, 0, 255) : null]);
        $s->save();

        return $s;
    }

    public function unsubscribe(MemberAccount $account, string $endpoint): void
    {
        PushSubscription::query()->where('member_account_id', $account->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
    }

    /** @param  Collection<int, MemberAccount>|list<string>  $accounts  accounts or their ids */
    public function send(Collection|array $accounts, string $title, ?string $body, ?string $url, string $tag): int
    {
        $ids = collect($accounts)->map(fn ($a) => $a instanceof MemberAccount ? $a->id : $a)->filter()->unique()->values();
        $subs = $ids->isEmpty() ? collect() : PushSubscription::query()->whereIn('member_account_id', $ids)->get();
        if ($subs->isEmpty()) {
            return 0;
        }
        $payload = (string) json_encode(['title' => $title, 'body' => Str::limit((string) $body, 300), 'url' => $url, 'tag' => $tag]);
        if (self::$sent !== null) {
            self::$sent[] = ['accounts' => $subs->pluck('member_account_id')->unique()->values()->all(), 'title' => $title, 'body' => $body,
                'url' => $url, 'devices' => $subs->count()];

            return $subs->count();
        }
        $churchId = $subs->first()->church_id;
        defer(fn () => $this->deliver($churchId, $subs, $payload));

        return $subs->count();
    }

    /** @param  Collection<int, PushSubscription>  $subs */
    public function deliver(string $churchId, Collection $subs, string $payload): void
    {
        try {
            $keys = $this->keys($churchId);
            $push = new WebPush(['VAPID' => ['subject' => rtrim((string) config('app.url'), '/') ?: 'mailto:support@localhost',
                'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]], ['TTL' => 3600, 'urgency' => 'normal']);
            foreach ($subs as $s) {
                $push->queueNotification(Subscription::create(['endpoint' => $s->endpoint, 'publicKey' => $s->public_key,
                    'authToken' => $s->auth_token, 'contentEncoding' => 'aes128gcm']), $payload);
            }
            foreach ($push->flush() as $report) {
                $hash = hash('sha256', $report->getEndpoint());
                if ($report->isSuccess()) {
                    PushSubscription::query()->where('endpoint_hash', $hash)->update(['last_sent_at' => now()]);
                } elseif ($report->isSubscriptionExpired()) {
                    PushSubscription::query()->where('endpoint_hash', $hash)->delete(); // the member turned it off, or the phone is gone
                } else {
                    Log::warning('Push notification not delivered', ['reason' => $report->getReason()]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Push notifications could not be sent', ['error' => $e->getMessage()]);
        }
    }

    /**
     * A new P-256 key pair as Web Push wants it (base64url: the 65-byte public point, the 32-byte private number). Made
     * with a configuration file shipped with the server, because Windows PHP builds come without one.
     *
     * @return array{publicKey: string, privateKey: string}
     */
    public static function newKeys(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => resource_path('openssl/openssl.cnf')]);
        $ec = $key ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
        if (! $ec) {
            throw new RuntimeException('Could not make the notification key: '.(openssl_error_string() ?: 'OpenSSL refused.'));
        }
        $pad = fn (string $b) => str_pad($b, 32, "\0", STR_PAD_LEFT);
        $b64 = fn (string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');

        return ['publicKey' => $b64("\x04".$pad($ec['x']).$pad($ec['y'])), 'privateKey' => $b64($pad($ec['d']))];
    }

    /** @return array{publicKey: string, privateKey: string} */
    private function keys(string $churchId): array
    {
        $row = DB::table('web_push_keys')->where('church_id', $churchId)->first();
        if (! $row) {
            $new = self::newKeys();
            DB::table('web_push_keys')->insertOrIgnore(['id' => (string) Str::uuid7(), 'church_id' => $churchId, 'public_key' => $new['publicKey'],
                'private_key' => Crypt::encryptString($new['privateKey']), 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('web_push_keys')->where('church_id', $churchId)->first();
        }

        return ['publicKey' => $row->public_key, 'privateKey' => Crypt::decryptString($row->private_key)];
    }
}
