<?php

namespace App\Domain\Messages;

use App\Models\Announcement;
use App\Models\ChurchUnit;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use ZionEX\Platform\Audit\Recorder;

/**
 * Notices (part 6b). announcements.manage at a place: write, publish and withdraw its notices. A notice shows at its
 * place and the places under it (a district's notice reaches its assemblies) from its first day to its last (or
 * until withdrawn). Staff who see members or events there read them; members will see them in the member app.
 */
final class Announcements
{
    private const READ = ['announcements.manage', 'members.view', 'events.view', 'messages.send'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** @param array<string, mixed> $d title, body, starts_on, ends_on, pinned */
    public function save(User $by, ?Announcement $a, ChurchUnit $at, array $d): Announcement
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active || ! $this->authz->allows($by, 'announcements.manage', $at)) {
            throw new MessagingException('You may not put notices up there.');
        }
        if ($a && $a->status === 'withdrawn') {
            throw new MessagingException('This notice was withdrawn.');
        }
        $title = trim((string) ($d['title'] ?? ''));
        $body = trim((string) ($d['body'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150 || $body === '' || mb_strlen($body) > 5000) {
            throw new MessagingException('A notice has a title (up to 150 characters) and its words (up to 5000).');
        }
        $from = CarbonImmutable::parse((string) ($d['starts_on'] ?? today()->toDateString()));
        $to = filled($d['ends_on'] ?? null) ? CarbonImmutable::parse($d['ends_on']) : null;
        if ($to && ($to->lt($from) || $to->gt($from->addYear()))) {
            throw new MessagingException('The last day is on or after the first, and within a year.');
        }
        $a ??= new Announcement(['church_id' => $by->church_id, 'created_by' => $by->id]);
        $a->fill(['unit_id' => $at->id, 'title' => $title, 'body' => $body, 'starts_on' => $from->toDateString(), 'ends_on' => $to?->toDateString(),
            'pinned' => (bool) ($d['pinned'] ?? false)]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $a, $a->exists ? 'announcement.changed' : 'announcement.written'));
    }

    public function publish(User $by, Announcement $a): Announcement
    {
        $this->mustManage($by, $a);
        if ($a->status !== 'draft') {
            throw new MessagingException('Only a draft can be published.');
        }
        $a->fill(['status' => 'published', 'published_at' => now()]);

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $a, 'announcement.published'));
    }

    public function withdraw(User $by, Announcement $a, string $reason): Announcement
    {
        $this->mustManage($by, $a);
        if ($a->status === 'withdrawn') {
            throw new MessagingException('It is already withdrawn.');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw new MessagingException('Say why it is withdrawn.');
        }
        $a->status = 'withdrawn';

        return $this->recorder->transaction(fn () => $this->recorder->save($by->actor(), $a, 'announcement.withdrawn', trim($reason)));
    }

    /** Notices at the person's places and at the places above them; drafts only where they may change them. */
    public function visible(User $me): Builder
    {
        $mine = collect(self::READ)->flatMap(fn ($p) => $this->authz->reach($me, $p, true))->unique()->values()->all();
        $manage = $this->authz->reach($me, 'announcements.manage');

        return Announcement::query()->where('church_id', $me->church_id)->whereIn('unit_id', $this->withAbove($me->church_id, $mine))
            ->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhereIn('unit_id', $manage));
    }

    /** Published notices showing at this place on this day (its own and those of the places above it). */
    public function showingAt(ChurchUnit $unit, string $day): Builder
    {
        return Announcement::query()->where('church_id', $unit->church_id)->whereIn('unit_id', $this->authz->lineage($unit))->where('status', 'published')
            ->where('starts_on', '<=', $day)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day));
    }

    public function mayManage(User $me, Announcement $a): bool
    {
        // The place is read whole: a list may have loaded only its name, and the check needs where it sits.
        $unit = ChurchUnit::query()->find($a->unit_id);

        return $unit !== null && $a->church_id === $me->church_id && $this->authz->allows($me, 'announcements.manage', $unit);
    }

    public function mayRead(User $me): bool
    {
        return collect(self::READ)->contains(fn ($p) => $this->authz->holdsAnywhere($me, $p));
    }

    private function mustManage(User $me, Announcement $a): void
    {
        if (! $this->mayManage($me, $a)) {
            throw new MessagingException('You may not change notices there.');
        }
    }

    /** @param list<string> $ids @return list<string> */
    private function withAbove(string $churchId, array $ids): array
    {
        $parents = ChurchUnit::query()->where('church_id', $churchId)->pluck('parent_id', 'id');
        $out = [];
        foreach ($ids as $id) {
            for ($u = $id; $u !== null && ! isset($out[$u]); $u = $parents[$u] ?? null) {
                $out[$u] = true;
            }
        }

        return array_keys($out);
    }
}
