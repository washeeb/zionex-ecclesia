<?php

namespace App\Domain\Care;

use App\Models\CareCarer;
use App\Models\CareCase;
use App\Models\CareNote;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Member;
use App\Models\User;
use App\Notifications\CareCaseGiven;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use ZionEX\Platform\Audit\Recorder;

/**
 * Pastoral care (part 3). A case is raised for someone at an assembly and given to carers, who log visits, calls and
 * notes and say when the next contact is due. Need-to-know:
 *  - care.view (carers): only the cases given to them;
 *  - care.manage at the place (pastors, the care officer): every case there that is not confidential, to take and
 *    give out; a confidential case only if they are one of its carers or raised it;
 *  - whoever raised a case sees what they wrote and whether it is open, not the notes, unless they care for it.
 * Every opening of a case is written to the audit trail; what was said never is (it is encrypted, kept out of the
 * trail and the outbox).
 */
final class Cases
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /**
     * @param  list<User>  $carers
     */
    public function raise(User $by, ChurchUnit $assembly, ?Member $member, ?string $name, ?string $phone, string $kind, string $summary,
        bool $confidential, bool $urgent, array $carers = [], ?string $nextContactOn = null): CareCase
    {
        if ($assembly->church_id !== $by->church_id || $assembly->level !== 'assembly' || ! $assembly->is_active) {
            throw new CareException('A care case belongs to an open assembly. Choose one.');
        }
        $manages = $this->authz->allows($by, 'care.manage', $assembly);
        if (! $manages && ! $this->authz->allows($by, 'care.view', $assembly)) {
            throw new CareException('You may not raise care cases here.');
        }
        if (! $manages && $carers !== []) {
            throw new CareException('Only someone who gives out care cases may choose the carers. The pastors will see it.');
        }
        $this->checkPerson($by, $member, $name);
        $this->checkKind($kind);

        return $this->recorder->transaction(function () use ($by, $assembly, $member, $name, $phone, $kind, $summary, $confidential, $urgent, $carers, $manages, $nextContactOn) {
            // One number after another per church, taken under a lock so two desks never get the same.
            Church::query()->whereKey($by->church_id)->lockForUpdate()->first();
            $number = (int) CareCase::query()->where('church_id', $by->church_id)->max('number') + 1;
            $case = new CareCase(['church_id' => $by->church_id, 'unit_id' => $assembly->id, 'member_id' => $member?->id,
                'person_name' => $member ? null : $this->text($name, 150, 'the person\'s name'), 'person_phone' => $member ? null : $this->phone($phone),
                'kind' => $kind, 'summary' => $this->text($summary, 5000, 'what the need is'), 'confidential' => $confidential, 'urgent' => $urgent,
                'next_contact_on' => $this->date($nextContactOn), 'raised_by' => $by->id]);
            $case->number = $number;
            $this->recorder->save($by->actor(), $case, 'care_case.raised');
            // A confidential case raised by a carer who cannot give it out stays theirs, so it is never left with nobody.
            if (! $manages && $confidential) {
                $carers = [$by];
            }
            foreach ($carers as $carer) {
                $this->assign($by, $case, $carer);
            }

            return $case;
        });
    }

    public function update(User $by, CareCase $case, string $kind, string $summary, bool $confidential, bool $urgent, ?string $nextContactOn): CareCase
    {
        $this->mustWork($by, $case);
        $this->checkKind($kind);
        if ($confidential && ! $case->confidential && ! $this->isCarer($by, $case) && $case->raised_by !== $by->id) {
            throw new CareException('Make yourself one of the carers first: a confidential case is seen only by its carers.');
        }
        $case->fill(['kind' => $kind, 'summary' => $this->text($summary, 5000, 'what the need is'), 'confidential' => $confidential, 'urgent' => $urgent,
            'next_contact_on' => $this->date($nextContactOn)]);

        return $this->recorder->save($by->actor(), $case, 'care_case.updated');
    }

    public function give(User $by, CareCase $case, User $to): CareCarer
    {
        $this->mustManage($by, $case);

        return $this->assign($by, $case, $to);
    }

    private function assign(User $by, CareCase $case, User $to): CareCarer
    {
        if (! $this->mayCare($to, $case)) {
            throw new CareException("{$to->name} may not care for people at {$case->unit->name}. Give them a role with pastoral care there first.");
        }
        if ($case->carers()->whereNull('removed_at')->where('user_id', $to->id)->exists()) {
            throw new CareException("{$to->name} already cares for this case.");
        }
        $carer = $this->recorder->save($by->actor(), new CareCarer(['church_id' => $case->church_id, 'care_case_id' => $case->id, 'user_id' => $to->id,
            'assigned_by' => $by->id]), 'care_case.given');
        if (! $to->is($by)) {
            $to->notify(new CareCaseGiven($case, $by->name));
        }

        return $carer;
    }

    public function takeOff(User $by, CareCarer $carer): CareCarer
    {
        $case = $carer->careCase;
        if ($carer->user_id !== $by->id) {
            $this->mustManage($by, $case);
        }
        if ($carer->removed_at) {
            throw new CareException('They are already off this case.');
        }
        $carer->removed_at = now();

        return $this->recorder->save($by->actor(), $carer, 'care_case.carer_removed');
    }

    /** A visit, call or note. Carers, and those who give out care there (not for a confidential case they do not care for). */
    public function note(User $by, CareCase $case, string $kind, string $happenedOn, string $body, ?string $nextContactOn = null): CareNote
    {
        $this->mustWork($by, $case);
        $this->mustBeOpen($case);
        if (! isset(CareNote::KINDS[$kind])) {
            throw new CareException('Choose a visit, a call, a message, a meeting or a note.');
        }
        $on = $this->date($happenedOn);
        if (! $on || $on > CarbonImmutable::today()->toDateString()) {
            throw new CareException('Give the day it happened: today or earlier.');
        }

        return $this->recorder->transaction(function () use ($by, $case, $kind, $on, $body, $nextContactOn) {
            $note = $this->recorder->save($by->actor(), new CareNote(['church_id' => $case->church_id, 'care_case_id' => $case->id, 'kind' => $kind,
                'happened_on' => $on, 'body' => $this->text($body, 5000, 'what happened'), 'written_by' => $by->id]), 'care_note.added');
            $case->next_contact_on = $this->date($nextContactOn);
            $this->recorder->save($by->actor(), $case, 'care_case.next_contact');

            return $note;
        });
    }

    public function close(User $by, CareCase $case, string $outcome): CareCase
    {
        $this->mustWork($by, $case);
        $this->mustBeOpen($case);
        $case->fill(['status' => 'closed', 'outcome' => $this->text($outcome, 5000, 'how it ended'), 'closed_at' => now(), 'closed_by' => $by->id,
            'next_contact_on' => null]);

        return $this->recorder->save($by->actor(), $case, 'care_case.closed');
    }

    public function reopen(User $by, CareCase $case, string $reason): CareCase
    {
        $this->mustWork($by, $case);
        if ($case->status !== 'closed') {
            throw new CareException('This case is open.');
        }
        $case->fill(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

        return $this->recorder->save($by->actor(), $case, 'care_case.reopened', $this->text($reason, 255, 'a reason'));
    }

    /** Opening a case is a read of pastoral notes: it goes into the audit trail. */
    public function opened(User $by, CareCase $case): void
    {
        $this->recorder->transaction(fn () => $this->recorder->audit->record($by->actor(), 'care_case.viewed', $case));
    }

    /** Cases the person may see (see the class note). */
    public function visible(User $me): Builder
    {
        $manages = $this->authz->reach($me, 'care.manage');

        return CareCase::query()->where('church_id', $me->church_id)->where(fn ($q) => $q
            ->whereHas('carers', fn ($c) => $c->whereNull('removed_at')->where('user_id', $me->id))
            ->orWhere('raised_by', $me->id)
            ->orWhere(fn ($w) => $w->where('confidential', false)->whereIn('unit_id', $manages)));
    }

    public function maySee(User $me, CareCase $case): bool
    {
        return $case->church_id === $me->church_id && ($this->isCarer($me, $case) || $case->raised_by === $me->id
            || (! $case->confidential && $this->authz->allows($me, 'care.manage', $case->unit)));
    }

    /** Read the notes, add to them, change and close the case. */
    public function mayWork(User $me, CareCase $case): bool
    {
        return $case->church_id === $me->church_id && ($this->isCarer($me, $case)
            || ($this->authz->allows($me, 'care.manage', $case->unit) && (! $case->confidential || $case->raised_by === $me->id)));
    }

    /** Give the case to carers and take them off. */
    public function mayManage(User $me, CareCase $case): bool
    {
        return $case->church_id === $me->church_id && $this->authz->allows($me, 'care.manage', $case->unit)
            && (! $case->confidential || $this->isCarer($me, $case) || $case->raised_by === $me->id);
    }

    /** Staff who may be given the case: open accounts with pastoral care at its assembly. @return Collection<int, User> */
    public function carersFor(CareCase|ChurchUnit $at): Collection
    {
        $unit = $at instanceof CareCase ? $at->unit : $at;

        return User::query()->where('church_id', $unit->church_id)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $this->authz->allows($u, 'care.view', $unit) || $this->authz->allows($u, 'care.manage', $unit))->values();
    }

    public function isCarer(User $me, CareCase $case): bool
    {
        return $case->carers()->whereNull('removed_at')->where('user_id', $me->id)->exists();
    }

    private function mayCare(User $to, CareCase $case): bool
    {
        return $to->church_id === $case->church_id && $to->is_active
            && ($this->authz->allows($to, 'care.view', $case->unit) || $this->authz->allows($to, 'care.manage', $case->unit));
    }

    private function mustWork(User $by, CareCase $case): void
    {
        if (! $this->mayWork($by, $case)) {
            throw new CareException('Only the carers of this case, or the pastors who give it out, may do that.');
        }
    }

    private function mustManage(User $by, CareCase $case): void
    {
        if (! $this->mayManage($by, $case)) {
            throw new CareException('Only someone who gives out care cases at this assembly may do that.');
        }
    }

    private function mustBeOpen(CareCase $case): void
    {
        if ($case->status !== 'open') {
            throw new CareException('This case is closed. Reopen it first.');
        }
    }

    private function checkPerson(User $by, ?Member $member, ?string $name): void
    {
        if ($member) {
            if ($member->church_id !== $by->church_id || $member->status === 'erased') {
                throw new CareException('Choose a member of this church.');
            }

            return;
        }
        if (trim((string) $name) === '') {
            throw new CareException('Choose the member, or give the name of the person to care for.');
        }
    }

    private function checkKind(string $kind): void
    {
        if (! isset(CareCase::KINDS[$kind])) {
            throw new CareException('Choose what kind of care is needed.');
        }
    }

    private function text(?string $value, int $max, string $what): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new CareException("Write {$what}.");
        }
        if (mb_strlen($value) > $max) {
            throw new CareException("Keep {$what} under {$max} characters.");
        }

        return $value;
    }

    private function phone(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if (mb_strlen($phone) > 30) {
            throw new CareException('That phone number is too long.');
        }

        return $phone === '' ? null : $phone;
    }

    private function date(?string $on): ?string
    {
        if ($on === null || trim($on) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($on)->toDateString();
        } catch (\Throwable) {
            throw new CareException('That is not a date.');
        }
    }
}
