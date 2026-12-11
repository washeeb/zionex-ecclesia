<?php

namespace App\Domain\MemberApp;

use App\Domain\Members\MemberException;
use App\Domain\Members\Members;
use App\Models\Member;
use App\Models\MemberAccount;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Support\Collection;
use ZionEX\Platform\Audit\Recorder;

/**
 * A member's own details and family in the member app (part 11a, owner 2026-12-11). Members see their own details
 * and, as head or spouse of a household, their children's. Changes they ask for wait for the office, which applies
 * them through the usual member change (so the same checks and audit apply); the member gets a notification.
 */
final class MemberProfile
{
    /** What a member may ask to change; pastoral notes, the journey and how they came stay with the office. */
    public const FIELDS = ['first_name', 'last_name', 'other_names', 'gender', 'date_of_birth', 'phone', 'email', 'address', 'occupation',
        'marital_status', 'allergies'];

    /** Household places that see and look after the children's details. */
    private const PARENTS = ['head', 'spouse'];

    public function __construct(private readonly Recorder $recorder, private readonly Members $members, private readonly MemberPush $push) {}

    /** @return array<string, mixed> the member's details, their household and the children they look after */
    public function view(MemberAccount $account): array
    {
        $me = $account->member;
        $children = $this->children($me);
        $pending = MemberChange::query()->whereIn('member_id', $children->pluck('id')->push($me->id))->where('status', 'pending')
            ->get()->keyBy('member_id');
        $last = MemberChange::query()->where('member_account_id', $account->id)->whereIn('status', ['approved', 'declined'])
            ->latest('decided_at')->first();
        $person = fn (Member $m) => ['id' => $m->id, 'number' => $m->reference(), 'details' => $m->only(self::FIELDS),
            'pending' => isset($pending[$m->id]) ? ['id' => $pending[$m->id]->id, 'changes' => $pending[$m->id]->changes, 'at' => $pending[$m->id]->created_at] : null];

        return [
            'me' => $person($me) + ['assembly' => $me->unit?->name],
            'household' => $me->household ? ['name' => $me->household->name, 'role' => $me->household_role,
                'people' => $me->household->members()->where('status', 'active')->where('id', '!=', $me->id)->orderBy('first_name')->get()
                    ->map(fn (Member $m) => ['id' => $m->id, 'first_name' => $m->first_name, 'role' => $m->household_role])->values()] : null,
            'children' => $children->map($person)->values(),
            'last_decision' => $last ? ['status' => $last->status, 'reason' => $last->reason, 'at' => $last->decided_at] : null,
        ];
    }

    /** Ask the office to change details of oneself or one's child. A newer request replaces one still waiting. */
    public function ask(MemberAccount $account, string $memberId, array $details): MemberChange
    {
        $me = $account->member;
        $who = $memberId === $me->id ? $me : $this->children($me)->firstWhere('id', $memberId);
        if (! $who) {
            throw new MemberException('You can change your own details and your children\'s only.');
        }
        $details = array_intersect_key($details, array_flip(self::FIELDS));
        $clean = $this->members->clean($details);
        $changes = array_filter($clean, fn ($v, $f) => (string) $v !== (string) ($f === 'date_of_birth' ? $who->date_of_birth?->toDateString() : $who->{$f}),
            ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            throw new MemberException('Nothing has changed.');
        }

        return $this->recorder->transaction(function () use ($account, $who, $changes) {
            $open = MemberChange::query()->where('member_id', $who->id)->where('status', 'pending')->lockForUpdate()->first();
            if ($open) {
                $open->changes = $changes;
                $open->member_account_id = $account->id;

                return $this->recorder->save($account->actor(), $open, 'member_change.updated');
            }

            return $this->recorder->save($account->actor(), new MemberChange(['church_id' => $who->church_id, 'member_id' => $who->id,
                'member_account_id' => $account->id, 'changes' => $changes]), 'member_change.asked');
        });
    }

    public function withdraw(MemberAccount $account, MemberChange $change): MemberChange
    {
        if ($change->member_account_id !== $account->id || $change->status !== 'pending') {
            throw new MemberException('Only a request of yours that is still waiting can be withdrawn.');
        }
        $change->status = 'withdrawn';

        return $this->recorder->save($account->actor(), $change, 'member_change.withdrawn');
    }

    /** Requests waiting for this person in the office: for members they may change. */
    public function waiting(User $by): Collection
    {
        return MemberChange::query()->where('status', 'pending')
            ->whereIn('member_id', $this->members->visible($by, 'members.manage')->select('id'))
            ->with('member.unit')->oldest()->get();
    }

    /** The office applies the change through the usual member change, then tells the member. */
    public function approve(User $by, MemberChange $change): MemberChange
    {
        $this->mustDecide($by, $change);
        $change = $this->recorder->transaction(function () use ($by, $change) {
            $change = MemberChange::query()->whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($change->status !== 'pending') {
                throw new MemberException('This request has already been dealt with.');
            }
            $this->members->update($by, $change->member, $change->changes);
            $change->fill(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now()]);

            return $this->recorder->save($by->actor(), $change, 'member_change.approved');
        });
        $this->push->send(array_filter([$change->member_account_id]), 'Your changes were made', 'The church office has updated the details you sent.', '/my/profile', 'member-change');

        return $change;
    }

    public function decline(User $by, MemberChange $change, string $reason): MemberChange
    {
        $this->mustDecide($by, $change);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new MemberException('Say why, in up to 255 characters: the member sees it.');
        }
        $change = $this->recorder->transaction(function () use ($by, $change, $reason) {
            $change = MemberChange::query()->whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($change->status !== 'pending') {
                throw new MemberException('This request has already been dealt with.');
            }
            $change->fill(['status' => 'declined', 'decided_by' => $by->id, 'decided_at' => now(), 'reason' => $reason]);

            return $this->recorder->save($by->actor(), $change, 'member_change.declined');
        });
        $this->push->send(array_filter([$change->member_account_id]), 'Your changes were not made', 'Open the app to see why.', '/my/profile', 'member-change');

        return $change;
    }

    /** @return Collection<int, Member> the children a head or spouse of a household looks after */
    public function children(Member $me): Collection
    {
        if (! $me->household_id || ! in_array($me->household_role, self::PARENTS, true)) {
            return collect();
        }

        return Member::query()->where('household_id', $me->household_id)->where('household_role', 'child')->where('status', 'active')
            ->where('id', '!=', $me->id)->orderBy('first_name')->get();
    }

    private function mustDecide(User $by, MemberChange $change): void
    {
        if ($change->church_id !== $by->church_id || ! $this->members->mayChange($by, $change->member)) {
            throw new MemberException('You may not do that here.');
        }
    }
}
