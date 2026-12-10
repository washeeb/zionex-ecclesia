<?php

namespace App\Domain\Members;

use App\Models\FollowUp;
use App\Models\Member;
use App\Models\User;
use App\Notifications\FollowUpGiven;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use ZionEX\Platform\Audit\Recorder;

/**
 * Follow-ups: a call, visit or message for someone (a first-timer most often), given to a member of staff who may see
 * members at that person's assembly, due on a day. The person given it hears through the bell; it shows on their
 * to-do list until it is done or cancelled. What was said is kept on the follow-up, out of the audit trail.
 */
final class FollowUps
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz, private readonly Members $members) {}

    public function add(User $by, Member $member, string $kind, ?string $dueOn, ?User $to): FollowUp
    {
        $this->mustManage($by, $member);
        if (! isset(FollowUp::KINDS[$kind])) {
            throw new MemberException('Choose a call, a visit or a message.');
        }
        $this->assignable($member, $to);
        $due = $dueOn ? CarbonImmutable::parse($dueOn)->toDateString() : CarbonImmutable::today()->addDays(2)->toDateString();
        $f = $this->recorder->save($by->actor(), new FollowUp(['church_id' => $member->church_id, 'member_id' => $member->id, 'assigned_to' => $to?->id,
            'kind' => $kind, 'due_on' => $due, 'created_by' => $by->id]), 'follow_up.created');
        $this->tell($by, $f, $to);

        return $f;
    }

    public function reassign(User $by, FollowUp $f, ?User $to): FollowUp
    {
        $this->mustManage($by, $f->member);
        $this->open($f);
        $this->assignable($f->member, $to);
        $f->assigned_to = $to?->id;
        $this->recorder->save($by->actor(), $f, 'follow_up.reassigned');
        $this->tell($by, $f, $to);

        return $f;
    }

    /** Done, with what came of it. The person it was given to, or someone who manages members there. */
    public function done(User $by, FollowUp $f, string $outcome): FollowUp
    {
        $this->open($f);
        if ($f->assigned_to !== $by->id) {
            $this->mustManage($by, $f->member);
        }
        $outcome = trim($outcome);
        if ($outcome === '') {
            throw new MemberException('Say briefly what came of it.');
        }
        $f->fill(['status' => 'done', 'outcome' => mb_substr($outcome, 0, 5000), 'done_at' => now(), 'done_by' => $by->id]);

        return $this->recorder->save($by->actor(), $f, 'follow_up.done');
    }

    public function cancel(User $by, FollowUp $f, string $reason): FollowUp
    {
        $this->mustManage($by, $f->member);
        $this->open($f);
        if (trim($reason) === '') {
            throw new MemberException('Give a reason. It is kept in the audit trail.');
        }
        $f->status = 'cancelled';

        return $this->recorder->save($by->actor(), $f, 'follow_up.cancelled', mb_substr(trim($reason), 0, 255));
    }

    /** Staff who may be given a follow-up for this person: open accounts that may see members at their assembly. @return Collection<int, User> */
    public function assignees(Member $member): Collection
    {
        return User::query()->where('church_id', $member->church_id)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $this->authz->allows($u, 'members.view', $member->unit))->values();
    }

    private function assignable(Member $member, ?User $to): void
    {
        if ($to && ($to->church_id !== $member->church_id || ! $to->is_active || ! $this->authz->allows($to, 'members.view', $member->unit))) {
            throw new MemberException("{$to->name} may not see members at {$member->unit->name}, so cannot follow this up.");
        }
    }

    private function tell(User $by, FollowUp $f, ?User $to): void
    {
        if ($to && ! $to->is($by)) {
            $to->notify(new FollowUpGiven($f, $by->name));
        }
    }

    private function open(FollowUp $f): void
    {
        if ($f->status !== 'open') {
            throw new MemberException('This follow-up is already '.($f->status === 'done' ? 'done' : 'cancelled').'.');
        }
    }

    private function mustManage(User $by, Member $member): void
    {
        if (! $this->members->mayChange($by, $member)) {
            throw new MemberException('You may not do that here.');
        }
    }
}
