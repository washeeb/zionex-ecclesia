<?php

namespace App\Domain\Care;

use App\Models\CareCase;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\MemberAccount;
use App\Models\PrayerChain;
use App\Models\PrayerMark;
use App\Models\PrayerRequest;
use App\Models\User;
use App\Notifications\PrayerRequestSent;
use App\Security\Authorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/**
 * Prayer requests and prayer chains (part 3). A request is taken down at a place by someone who may care for people or
 * keep members there, and shared only as widely as the person allowed:
 *  - "pastors": whoever took it down, and those who give out care there (care.manage);
 *  - "chain": also the members of one prayer chain at that place or above it;
 *  - "church": also anyone who may see members or care there (it may be read out in a service).
 * An anonymous request hides the name from the chain and the church; the pastors still see it. Chain members say
 * when they prayed; an answered prayer keeps its testimony. Every list read is written to the audit trail.
 */
final class Prayers
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Cases $cases) {}

    public function addChain(User $by, ChurchUnit $at, string $name): PrayerChain
    {
        $this->mustManageAt($by, $at);
        if (! $at->is_active) {
            throw new CareException('Choose an open place for the chain.');
        }

        return $this->recorder->save($by->actor(), new PrayerChain(['church_id' => $by->church_id, 'unit_id' => $at->id, 'name' => $this->name($by, $at, $name)]),
            'prayer_chain.created');
    }

    public function renameChain(User $by, PrayerChain $chain, string $name): PrayerChain
    {
        $this->mustManageAt($by, $chain->unit);
        $chain->name = $this->name($by, $chain->unit, $name, $chain);

        return $this->recorder->save($by->actor(), $chain, 'prayer_chain.renamed');
    }

    public function setChainActive(User $by, PrayerChain $chain, bool $active, string $reason): PrayerChain
    {
        $this->mustManageAt($by, $chain->unit);
        if (trim($reason) === '') {
            throw new CareException('Give a reason. It is kept in the audit trail.');
        }
        $chain->is_active = $active;

        return $this->recorder->save($by->actor(), $chain, $active ? 'prayer_chain.reopened' : 'prayer_chain.closed', mb_substr(trim($reason), 0, 255));
    }

    /** Who is on the chain: open staff accounts of the church. Being on it is what lets them read its requests. @param list<User> $users */
    public function setChainMembers(User $by, PrayerChain $chain, array $users): PrayerChain
    {
        $this->mustManageAt($by, $chain->unit);
        foreach ($users as $u) {
            if ($u->church_id !== $chain->church_id || ! $u->is_active) {
                throw new CareException('Choose open staff accounts of this church.');
            }
        }
        $before = $chain->users()->pluck('users.id')->sort()->values()->all();
        $after = collect($users)->pluck('id')->unique()->sort()->values()->all();
        if ($before === $after) {
            return $chain;
        }

        return $this->recorder->transaction(function () use ($by, $chain, $before, $after) {
            $chain->users()->detach(array_values(array_diff($before, $after)));
            foreach (array_diff($after, $before) as $id) {
                $chain->users()->attach($id, ['id' => (string) Str::uuid7(), 'church_id' => $chain->church_id, 'created_at' => now()]);
            }
            $this->recorder->audit->record($by->actor(), 'prayer_chain.members', $chain, ['members' => [$before, $after]]);
            $this->recorder->outbox->publish($by->actor(), $chain, 'prayer_chain.members');

            return $chain;
        });
    }

    public function record(User $by, ChurchUnit $at, ?Member $member, ?string $name, bool $anonymous, string $request, string $sharing, ?PrayerChain $chain): PrayerRequest
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active) {
            throw new CareException('Choose an open place for the request.');
        }
        if (! collect(['care.manage', 'care.view', 'members.manage'])->contains(fn ($p) => $this->authz->allows($by, $p, $at))) {
            throw new CareException('You may not take down prayer requests here.');
        }
        if (! isset(PrayerRequest::SHARING[$sharing])) {
            throw new CareException('Say who may read the request.');
        }
        if ($sharing === 'chain') {
            if (! $chain || ! $chain->is_active || $chain->church_id !== $by->church_id || ! in_array($chain->unit_id, $this->authz->lineage($at), true)) {
                throw new CareException('Choose an open prayer chain of this place or above it.');
            }
        } else {
            $chain = null;
        }
        if ($member && ($member->church_id !== $by->church_id || $member->status === 'erased')) {
            throw new CareException('Choose a member of this church.');
        }
        $name = $member ? null : trim((string) $name);
        if ($name !== null && mb_strlen($name) > 150) {
            throw new CareException('Keep the name under 150 characters.');
        }
        $request = trim($request);
        if ($request === '' || mb_strlen($request) > 3000) {
            throw new CareException($request === '' ? 'Write the prayer request.' : 'Keep the request under 3,000 characters.');
        }

        return $this->recorder->transaction(function () use ($by, $at, $member, $name, $anonymous, $request, $sharing, $chain) {
            $p = $this->recorder->save($by->actor(), new PrayerRequest(['church_id' => $by->church_id, 'unit_id' => $at->id, 'member_id' => $member?->id,
                'person_name' => $name === '' ? null : $name, 'anonymous' => $anonymous, 'request' => $request, 'sharing' => $sharing,
                'prayer_chain_id' => $chain?->id, 'received_by' => $by->id]), 'prayer_request.recorded');
            if ($chain) {
                Notification::send($chain->users()->where('is_active', true)->where('users.id', '!=', $by->id)->get(), new PrayerRequestSent($p));
            }

            return $p;
        });
    }

    /**
     * A request the member sends from the member app (part 11c), for themselves, at their own assembly. They choose the
     * pastors only, or the church (where they may hide their name); prayer chains stay with the office. Those who give out
     * care there are told on the bell.
     */
    public function recordForMember(MemberAccount $account, string $request, string $sharing, bool $anonymous): PrayerRequest
    {
        $member = $account->member;
        $at = $member->unit;
        if (! in_array($sharing, ['pastors', 'church'], true)) {
            throw new CareException('Say who may read the request.');
        }
        if (! $at->is_active) {
            throw new CareException('Your assembly is not taking requests here. Speak to a pastor.');
        }
        $request = trim($request);
        if ($request === '' || mb_strlen($request) > 3000) {
            throw new CareException($request === '' ? 'Write the prayer request.' : 'Keep the request under 3,000 characters.');
        }

        return $this->recorder->transaction(function () use ($account, $member, $at, $request, $sharing, $anonymous) {
            $p = $this->recorder->save($account->actor(), new PrayerRequest(['church_id' => $member->church_id, 'unit_id' => $at->id, 'member_id' => $member->id,
                'anonymous' => $sharing === 'church' && $anonymous, 'request' => $request, 'sharing' => $sharing, 'from_app' => true]), 'prayer_request.recorded');
            $pastors = User::query()->where('church_id', $member->church_id)->where('is_active', true)->get()
                ->filter(fn (User $u) => $this->authz->allows($u, 'care.manage', $at));
            Notification::send($pastors, new PrayerRequestSent($p));

            return $p;
        });
    }

    /** What the member sent from the app; not what others took down about them. @return Builder<PrayerRequest> */
    public function sentBy(Member $member): Builder
    {
        return PrayerRequest::query()->where('member_id', $member->id)->where('from_app', true);
    }

    /** The member says their prayer was answered, with a testimony if they like. */
    public function answeredByMember(MemberAccount $account, PrayerRequest $p, ?string $testimony): PrayerRequest
    {
        $this->mustBeTheirs($account, $p);
        $this->mustBeOpen($p);
        $testimony = trim((string) $testimony);
        if (mb_strlen($testimony) > 3000) {
            throw new CareException('Keep the testimony under 3,000 characters.');
        }
        $p->fill(['status' => 'answered', 'testimony' => $testimony === '' ? null : $testimony, 'answered_at' => now()]);

        return $this->recorder->save($account->actor(), $p, 'prayer_request.answered');
    }

    /** The member takes back a request they sent. */
    public function withdrawByMember(MemberAccount $account, PrayerRequest $p): PrayerRequest
    {
        $this->mustBeTheirs($account, $p);
        $this->mustBeOpen($p);
        $p->status = 'closed';

        return $this->recorder->save($account->actor(), $p, 'prayer_request.closed', 'Taken back by the member in the app');
    }

    /** "I prayed": once per person, the time moves on each time they pray again. */
    public function prayed(User $by, PrayerRequest $p): void
    {
        if (! $this->mayRead($by, $p)) {
            throw new CareException('You may not read this request.');
        }
        if ($p->status !== 'open') {
            throw new CareException('This request is no longer open.');
        }
        $this->recorder->transaction(function () use ($by, $p) {
            $mark = PrayerMark::query()->firstOrNew(['prayer_request_id' => $p->id, 'user_id' => $by->id], ['church_id' => $p->church_id]);
            $mark->prayed_at = now();
            $this->recorder->save($by->actor(), $mark, 'prayer_request.prayed');
        });
    }

    /** Answered, with the testimony if there is one. Whoever took it down, or those who give out care there. */
    public function answered(User $by, PrayerRequest $p, ?string $testimony): PrayerRequest
    {
        $this->mustLook($by, $p);
        $this->mustBeOpen($p);
        $testimony = trim((string) $testimony);
        if (mb_strlen($testimony) > 3000) {
            throw new CareException('Keep the testimony under 3,000 characters.');
        }
        $p->fill(['status' => 'answered', 'testimony' => $testimony === '' ? null : $testimony, 'answered_at' => now()]);

        return $this->recorder->save($by->actor(), $p, 'prayer_request.answered');
    }

    public function close(User $by, PrayerRequest $p, string $reason): PrayerRequest
    {
        $this->mustLook($by, $p);
        $this->mustBeOpen($p);
        if (trim($reason) === '') {
            throw new CareException('Give a reason. It is kept in the audit trail.');
        }
        $p->status = 'closed';

        return $this->recorder->save($by->actor(), $p, 'prayer_request.closed', mb_substr(trim($reason), 0, 255));
    }

    /** A request that needs more than prayer becomes a care case (at the request's assembly), linked both ways. */
    public function toCase(User $by, PrayerRequest $p, string $kind, bool $confidential, array $carers): CareCase
    {
        if (! $this->authz->allows($by, 'care.manage', $p->unit)) {
            throw new CareException('Only someone who gives out care cases here may do that.');
        }
        if ($p->care_case_id) {
            throw new CareException('This request already has a care case.');
        }
        if ($p->unit->level !== 'assembly') {
            throw new CareException('This request was taken down above an assembly. Raise the care case at the person\'s assembly.');
        }

        return $this->recorder->transaction(function () use ($by, $p, $kind, $confidential, $carers) {
            $case = $this->cases->raise($by, $p->unit, $p->member, $p->person_name ?: ($p->member ? null : 'Unnamed'), null, $kind,
                $p->request, $confidential, false, $carers);
            $p->care_case_id = $case->id;
            $this->recorder->save($by->actor(), $p, 'prayer_request.care_case');

            return $case;
        });
    }

    /** Requests the person may read (see the class note). */
    public function visible(User $me): Builder
    {
        $manage = $this->authz->reach($me, 'care.manage');
        $wide = array_values(array_unique([...$this->authz->reach($me, 'members.view'), ...$this->authz->reach($me, 'care.view'), ...$manage]));
        $chains = $this->chainsOf($me);

        return PrayerRequest::query()->where('church_id', $me->church_id)->where(fn ($q) => $q
            ->where('received_by', $me->id)
            ->orWhereIn('unit_id', $manage)
            ->orWhere(fn ($w) => $w->where('sharing', 'chain')->whereIn('prayer_chain_id', $chains))
            ->orWhere(fn ($w) => $w->where('sharing', 'church')->whereIn('unit_id', $wide)));
    }

    public function mayRead(User $me, PrayerRequest $p): bool
    {
        return $p->church_id === $me->church_id && $this->visible($me)->whereKey($p->id)->exists();
    }

    /** Answer, close, see the name of an anonymous request: whoever took it down, or those who give out care there. */
    public function mayLook(User $me, PrayerRequest $p): bool
    {
        return $p->church_id === $me->church_id && ($p->received_by === $me->id || $this->authz->allows($me, 'care.manage', $p->unit));
    }

    /** Reading a page of requests goes into the audit trail, with which ones. @param list<string> $ids */
    public function read(User $by, array $ids): void
    {
        if ($ids !== []) {
            $this->recorder->transaction(fn () => $this->recorder->audit->recordRef($by->actor(), 'prayer_requests.read', 'prayer_request', null,
                ['ids' => [null, $ids]]));
        }
    }

    /** @return list<string> */
    public function chainsOf(User $me): array
    {
        return PrayerChain::query()->where('church_id', $me->church_id)->where('is_active', true)
            ->whereHas('users', fn ($u) => $u->where('users.id', $me->id))->pluck('id')->all();
    }

    /** Chains a request taken down at this place may go to: open ones here and above. @return Collection<int, PrayerChain> */
    public function chainsFor(ChurchUnit $at): Collection
    {
        return PrayerChain::query()->where('church_id', $at->church_id)->where('is_active', true)->whereIn('unit_id', $this->authz->lineage($at))
            ->orderBy('name')->get();
    }

    private function mustLook(User $by, PrayerRequest $p): void
    {
        if (! $this->mayLook($by, $p)) {
            throw new CareException('Only whoever took this request down, or the pastors there, may do that.');
        }
    }

    private function mustBeTheirs(MemberAccount $account, PrayerRequest $p): void
    {
        if (! $p->from_app || $p->member_id !== $account->member_id) {
            throw new CareException('This request is not yours.');
        }
    }

    private function mustBeOpen(PrayerRequest $p): void
    {
        if ($p->status !== 'open') {
            throw new CareException('This request is no longer open.');
        }
    }

    private function mustManageAt(User $by, ChurchUnit $at): void
    {
        if ($at->church_id !== $by->church_id || ! $this->authz->allows($by, 'care.manage', $at)) {
            throw new CareException('Only someone who gives out pastoral care here may change its prayer chains.');
        }
    }

    private function name(User $by, ChurchUnit $at, string $name, ?PrayerChain $self = null): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new CareException('Give the chain a name of up to 100 characters.');
        }
        if (PrayerChain::query()->where('church_id', $by->church_id)->where('unit_id', $at->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($self, fn ($q) => $q->whereKeyNot($self->id))->exists()) {
            throw new CareException("{$at->name} already has a chain called {$name}.");
        }

        return $name;
    }
}
