<?php

namespace App\Domain\Members;

use App\Models\CareCase;
use App\Models\ChildCheckin;
use App\Models\ChildCollector;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\DepartmentMember;
use App\Models\FollowUp;
use App\Models\GroupMember;
use App\Models\Household;
use App\Models\JourneyStage;
use App\Models\Member;
use App\Models\MemberConsent;
use App\Models\MemberMilestone;
use App\Models\MessageRecipient;
use App\Models\PrayerRequest;
use App\Models\User;
use App\Security\Authorizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\Recorder;

/**
 * Members and visitors (part 2a). A person is added at an assembly, with a journey stage; visitors are members at an
 * early stage, so nobody is typed in twice when a first-timer joins. Records close (moved away, died, left), never
 * delete; on the person's request their personal details are erased (Act 843), leaving only the number and dates.
 *
 * Who: members.view / members.manage held at the member's assembly or above. Roles held for one department or group
 * see no members yet: their lists come with groups (part 4). Erasing needs members.erase.
 */
final class Members
{
    /** What a person can give consent for. key => [label, what it allows] */
    public const CONSENTS = [
        'records' => ['Church records', 'Keep their details in the church\'s records.'],
        'messages' => ['Messages', 'Send them SMS, WhatsApp and e-mail from the church.'],
        'photos' => ['Photos', 'Keep and use their photo (identification, church media).'],
        'birthday' => ['Birthday', 'Mention their birthday in announcements.'],
    ];

    public const CONSENT_HOW = ['form' => 'Signed form', 'spoken' => 'Said so in person', 'app' => 'In the member app', 'guardian' => 'Parent or guardian'];

    public const GENDERS = ['female' => 'Female', 'male' => 'Male'];

    public const MARITAL = ['single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed', 'divorced' => 'Divorced', 'separated' => 'Separated'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /**
     * Add a member or visitor at an assembly.
     *
     * @param  array<string, mixed>  $details  first_name, last_name and the other personal fields
     * @param  array{id?: string, name?: string, role?: string|null}|null  $household  join one (id) or start one (name)
     */
    public function add(User $by, ChurchUnit $assembly, array $details, JourneyStage $stage, ?array $household = null, ?string $reachedOn = null): Member
    {
        $this->openAssembly($assembly);
        $this->must($by, 'members.manage', $assembly);
        $this->openStage($by, $stage);
        $details = $this->details($details, true);
        $reached = $this->day($reachedOn ?? $details['first_visit_on'] ?? null) ?? CarbonImmutable::today()->toDateString();

        return $this->recorder->transaction(function () use ($by, $assembly, $details, $stage, $household, $reached) {
            Church::query()->whereKey($by->church_id)->lockForUpdate()->first();
            $member = new Member($details + ['church_id' => $by->church_id, 'unit_id' => $assembly->id, 'journey_stage_id' => $stage->id]);
            $member->number = (int) Member::query()->where('church_id', $by->church_id)->max('number') + 1;
            $this->placeInHousehold($by, $member, $assembly, $household);
            $this->recorder->save($by->actor(), $member, 'member.created');
            $this->milestone($by, $member, $stage, $reached);

            return $member;
        });
    }

    /** Change personal details, or the household. The assembly changes only by transfer. */
    public function update(User $by, Member $member, array $details, ?array $household = null): Member
    {
        $this->mustChange($by, $member);
        $member->fill($this->details($details + $member->only(['first_name', 'last_name']), false, array_keys($details)));

        return $this->recorder->transaction(function () use ($by, $member, $household) {
            if ($household !== null) {
                $this->placeInHousehold($by, $member, $member->unit, $household);
            }

            return $this->recorder->save($by->actor(), $member, 'member.updated');
        });
    }

    /** Move a person on (or back) along the journey, on a day: the member shows the stage, the milestone keeps when. */
    public function setStage(User $by, Member $member, JourneyStage $stage, ?string $on = null): Member
    {
        $this->mustChange($by, $member);
        $this->openStage($by, $stage);
        $on = $this->day($on) ?? CarbonImmutable::today()->toDateString();

        return $this->recorder->transaction(function () use ($by, $member, $stage, $on) {
            $member->journey_stage_id = $stage->id;
            $this->recorder->save($by->actor(), $member, 'member.stage_changed');
            $this->milestone($by, $member, $stage, $on);

            return $member;
        });
    }

    /** Moved away, died, left the church, or back to active. A reason goes into the audit trail. */
    public function setStatus(User $by, Member $member, string $status, ?string $on, string $reason): Member
    {
        $this->mustChange($by, $member);
        if (! isset(Member::STATUSES[$status]) || $status === 'erased') {
            throw new MemberException('Choose active, moved away, died or left.');
        }
        $member->status = $status;
        $member->status_on = $status === 'active' ? null : ($this->day($on) ?? CarbonImmutable::today()->toDateString());

        return $this->recorder->save($by->actor(), $member, 'member.status_changed', $this->reason($reason));
    }

    /** To another assembly: needs members.manage at both. They leave their household, which belongs to the old one. */
    public function transfer(User $by, Member $member, ChurchUnit $to, string $reason): Member
    {
        $this->mustChange($by, $member);
        $this->openAssembly($to);
        $this->must($by, 'members.manage', $to);
        if ($to->id === $member->unit_id) {
            throw new MemberException("{$member->name()} is already at {$to->name}.");
        }
        $member->unit_id = $to->id;
        $member->household_id = null;
        $member->household_role = null;

        return $this->recorder->save($by->actor(), $member, 'member.transferred', $this->reason($reason));
    }

    /** Consent given or withdrawn for one purpose. Records are only added; the newest per purpose holds. */
    public function recordConsent(User $by, Member $member, string $purpose, bool $granted, string $how, ?string $note = null): MemberConsent
    {
        $this->mustChange($by, $member);
        if (! isset(self::CONSENTS[$purpose]) || ! isset(self::CONSENT_HOW[$how])) {
            throw new MemberException('Choose what the consent is for and how it was given.');
        }

        return $this->recorder->transaction(function () use ($by, $member, $purpose, $granted, $how, $note) {
            $consent = $this->recorder->save($by->actor(), new MemberConsent(['church_id' => $member->church_id, 'member_id' => $member->id, 'purpose' => $purpose,
                'granted' => $granted, 'how' => $how, 'note' => $this->optional($note, 500), 'recorded_by' => $by->id, 'recorded_at' => now()]),
                $granted ? 'member.consent_given' : 'member.consent_withdrawn');
            // Without consent for photos, their photo goes.
            if ($purpose === 'photos' && ! $granted && $member->photo_path) {
                $this->dropPhoto($by, $member, 'member.photo_removed');
            }

            return $consent;
        });
    }

    /** Their photo (identification, and the photo check when a child is collected): only with consent for photos. */
    public function setPhoto(User $by, Member $member, UploadedFile $file): Member
    {
        $this->mustChange($by, $member);
        if (! (self::currentConsents($member)['photos']?->granted)) {
            throw new MemberException('Record their consent for photos first (for a child, the parent or guardian gives it).');
        }
        $old = $member->photo_path;
        $member->photo_path = Photos::store($file, 'members');
        try {
            $this->recorder->save($by->actor(), $member, 'member.photo_changed');
        } catch (\Throwable $e) {
            Photos::delete($member->photo_path);
            throw $e;
        }
        Photos::delete($old);

        return $member;
    }

    public function removePhoto(User $by, Member $member): Member
    {
        $this->mustChange($by, $member);
        if (! $member->photo_path) {
            throw new MemberException('There is no photo to remove.');
        }
        $this->dropPhoto($by, $member, 'member.photo_removed');

        return $member;
    }

    private function dropPhoto(User $by, Member $member, string $action): void
    {
        $old = $member->photo_path;
        $member->photo_path = null;
        $this->recorder->save($by->actor(), $member, $action);
        Photos::delete($old);
    }

    /** The consent that holds now, per purpose (null = never asked). @return array<string, MemberConsent|null> */
    public static function currentConsents(Member $member): array
    {
        $latest = $member->consents()->orderByDesc('recorded_at')->orderByDesc('id')->get()->unique('purpose')->keyBy('purpose');

        return collect(self::CONSENTS)->map(fn ($c, $key) => $latest[$key] ?? null)->all();
    }

    /**
     * Erase the person's personal details on their request (Act 843). Their number, stage history, consent records
     * and follow-up dates stay, so counts and the audit trail still add up; nothing in them names the person. Earlier
     * outbox snapshots of the record are blanked too. This cannot be undone.
     */
    public function erase(User $by, Member $member, string $reason): Member
    {
        if ($member->status === 'erased') {
            throw new MemberException('This record is already erased.');
        }
        $this->must($by, 'members.erase', $member->unit);
        $reason = $this->reason($reason);

        return $this->recorder->transaction(function () use ($by, $member, $reason) {
            $household = $member->household;
            foreach (Member::PERSONAL as $field) {
                $member->{$field} = null;
            }
            $photo = $member->photo_path;
            $member->photo_path = null;
            $member->card_code = null;
            $member->first_name = 'Erased';
            $member->last_name = 'record';
            $member->household_id = null;
            $member->household_role = null;
            $member->status = 'erased';
            $member->status_on = CarbonImmutable::today()->toDateString();
            $member->erased_at = now();
            $this->recorder->save($by->actor(), $member, 'member.erased', $reason);

            $followUps = FollowUp::query()->where('member_id', $member->id)->get();
            foreach ($followUps as $f) {
                $f->outcome = null;
                $this->recorder->save($by->actor(), $f, 'follow_up.erased');
            }
            MemberConsent::query()->where('member_id', $member->id)->update(['note' => null]);
            // Those who could collect them as a child: off the list, with names, phones and photos gone. Names on their
            // children's check-ins go too.
            $collectors = ChildCollector::query()->where('child_id', $member->id)->get();
            foreach ($collectors as $c) {
                $photos[] = $c->photo_path;
                $c->fill(['is_active' => false, 'name' => $c->name ? 'Erased' : null, 'phone' => null, 'photo_path' => null, 'photo_agreed_at' => null]);
                $this->recorder->save($by->actor(), $c, 'child_collector.erased');
            }
            $checkins = ChildCheckin::query()->where('child_id', $member->id)->get();
            ChildCheckin::query()->where('child_id', $member->id)->update(['brought_by_name' => null, 'collector_name' => null]);
            // Out of their groups and ministries, from today; the history stays.
            GroupMember::query()->where('member_id', $member->id)->whereNull('left_on')->get()
                ->each(fn (GroupMember $g) => $this->recorder->save($by->actor(), $g->fill(['left_on' => today()->toDateString()]), 'group_member.left'));
            DepartmentMember::query()->where('member_id', $member->id)->whereNull('left_on')->get()
                ->each(fn (DepartmentMember $d) => $this->recorder->save($by->actor(), $d->fill(['left_on' => today()->toDateString()]), 'department_member.left'));
            // Where messages went: the numbers and addresses go; that a message was sent stays. A number on the stop
            // list stays there, so the wish not to be messaged is still respected.
            MessageRecipient::query()->where('member_id', $member->id)->update(['address' => null]);
            // Pastoral care and prayer requests about them: what was said goes; the numbers, dates and carers stay.
            foreach (CareCase::query()->where('member_id', $member->id)->get() as $c) {
                $c->fill(['summary' => '[erased]', 'outcome' => $c->outcome === null ? null : '[erased]', 'person_phone' => null]);
                $this->recorder->save($by->actor(), $c, 'care_case.erased');
                foreach ($c->notes as $n) {
                    $n->body = '[erased]';
                    $n->save();
                }
            }
            foreach (PrayerRequest::query()->where('member_id', $member->id)->get() as $p) {
                $p->fill(['request' => '[erased]', 'testimony' => null]);
                $this->recorder->save($by->actor(), $p, 'prayer_request.erased');
            }
            // Bell messages about them (follow-ups) name them: they go.
            DB::table('notifications')->where('data->member_id', $member->id)->delete();
            $blank = [$member->id => $member, ...$followUps->keyBy('id')->all(), ...MemberConsent::query()->where('member_id', $member->id)->get()->keyBy('id')->all(),
                ...$collectors->keyBy('id')->all(), ...ChildCheckin::query()->whereIn('id', $checkins->pluck('id'))->get()->keyBy('id')->all()];

            if ($household && ! $household->members()->where('status', '!=', 'erased')->exists()) {
                $household->name = 'Erased household';
                $household->address = null;
                $household->phone = null;
                $this->recorder->save($by->actor(), $household, 'household.erased');
                $blank[$household->id] = $household;
            }
            foreach ($blank as $id => $model) {
                DB::table('outbox_events')->where('aggregate_id', $id)->update(['payload' => json_encode(
                    ['snapshot' => $model->attributesToArray(), 'meta' => ['erased' => true]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            }

            DB::afterCommit(fn () => array_map([Photos::class, 'delete'], [$photo, ...($photos ?? [])]));

            return $member;
        });
    }

    /** Possible duplicates before adding someone: same name, or the same phone number. @return Collection<int, Member> */
    public function similar(User $by, string $first, string $last, ?string $phone = null, ?string $except = null): Collection
    {
        $digits = $phone ? substr(preg_replace('/\D/', '', $phone), -9) : '';

        return $this->visible($by, 'members.view')->where('status', '!=', 'erased')
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->where(function ($q) use ($first, $last, $digits) {
                $q->where(fn ($n) => $n->whereRaw('lower(first_name) = ?', [mb_strtolower(trim($first))])->whereRaw('lower(last_name) = ?', [mb_strtolower(trim($last))]));
                if (strlen($digits) >= 7) {
                    $q->orWhereRaw("regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g') like ?", ['%'.$digits]);
                }
            })->with('unit')->limit(5)->get();
    }

    /**
     * Check personal details the way a change to them is checked, without saving (the member app asks before the
     * office applies them). Only the fields given are returned.
     */
    public function clean(array $details): array
    {
        return $this->details($details, false, array_keys($details));
    }

    /** Members at the places where the person holds $permission (with the places under them). */
    public function visible(User $by, string $permission = 'members.view'): Builder
    {
        return Member::query()->where('church_id', $by->church_id)->whereIn('unit_id', $this->authz->reach($by, $permission));
    }

    public function mayView(User $by, Member $member): bool
    {
        return $member->church_id === $by->church_id && $this->authz->allows($by, 'members.view', $member->unit);
    }

    public function mayChange(User $by, Member $member): bool
    {
        return $member->church_id === $by->church_id && $member->status !== 'erased' && $this->authz->allows($by, 'members.manage', $member->unit);
    }

    private function milestone(User $by, Member $member, JourneyStage $stage, string $on): void
    {
        $this->recorder->save($by->actor(), new MemberMilestone(['church_id' => $member->church_id, 'member_id' => $member->id,
            'journey_stage_id' => $stage->id, 'reached_on' => $on, 'recorded_by' => $by->id]), 'member.milestone');
    }

    /** Join a household at the same assembly, start one, or leave (id null and no name). */
    private function placeInHousehold(User $by, Member $member, ChurchUnit $assembly, ?array $household): void
    {
        if ($household === null) {
            return;
        }
        $role = $household['role'] ?? null;
        if ($role !== null && ! isset(Member::HOUSEHOLD_ROLES[$role])) {
            throw new MemberException('Choose their place in the household.');
        }
        if (! empty($household['id'])) {
            $found = Household::query()->where('church_id', $by->church_id)->find($household['id']);
            if (! $found || $found->unit_id !== $assembly->id) {
                throw new MemberException('Choose a household at the same assembly.');
            }
            $member->household_id = $found->id;
            $member->household_role = $role ?? 'other';
        } elseif (! empty($household['name'])) {
            $name = trim((string) $household['name']);
            if (mb_strlen($name) > 150) {
                throw new MemberException('Give the household a name of up to 150 characters.');
            }
            $new = $this->recorder->save($by->actor(), new Household(['church_id' => $by->church_id, 'unit_id' => $assembly->id, 'name' => $name,
                'address' => $member->address, 'phone' => $member->phone]), 'household.created');
            $member->household_id = $new->id;
            $member->household_role = $role ?? 'head';
        } else {
            $member->household_id = null;
            $member->household_role = null;
        }
    }

    /**
     * Clean personal details. On add, first and last name are required; on update only the fields given change.
     *
     * @param  list<string>|null  $only
     */
    private function details(array $d, bool $creating, ?array $only = null): array
    {
        $out = [];
        foreach (Member::PERSONAL as $field) {
            if (! $creating && $only !== null && ! in_array($field, $only, true)) {
                continue;
            }
            $value = $d[$field] ?? null;
            $out[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
        }
        foreach (['first_name', 'last_name'] as $f) {
            if (($creating || array_key_exists($f, $out)) && (! $out[$f] || mb_strlen($out[$f]) > 100)) {
                throw new MemberException('Give a first name and a last name, each up to 100 characters.');
            }
        }
        if (isset($out['gender']) && ! isset(self::GENDERS[$out['gender']])) {
            throw new MemberException('Choose female or male, or leave it empty.');
        }
        if (isset($out['marital_status']) && ! isset(self::MARITAL[$out['marital_status']])) {
            throw new MemberException('Choose a marital status from the list, or leave it empty.');
        }
        if (mb_strlen((string) ($out['allergies'] ?? '')) > 255 || mb_strlen((string) ($out['care_notes'] ?? '')) > 1000) {
            throw new MemberException('Keep allergies to 255 characters and care notes to 1,000.');
        }
        if (isset($out['email']) && ! filter_var($out['email'], FILTER_VALIDATE_EMAIL)) {
            throw new MemberException('That e-mail address does not look right.');
        }
        if (isset($out['email'])) {
            $out['email'] = mb_strtolower($out['email']);
        }
        foreach (['date_of_birth', 'first_visit_on'] as $f) {
            if (isset($out[$f])) {
                $out[$f] = $this->day($out[$f]);
                if ($out[$f] > CarbonImmutable::today()->toDateString()) {
                    throw new MemberException('A date of birth or first visit cannot be in the future.');
                }
            }
        }

        return $out;
    }

    private function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            throw new MemberException('That date does not look right.');
        }
    }

    private function openAssembly(ChurchUnit $unit): void
    {
        if ($unit->level !== 'assembly' || ! $unit->is_active) {
            throw new MemberException('Members belong to an open assembly. Choose one.');
        }
    }

    private function openStage(User $by, JourneyStage $stage): void
    {
        if ($stage->church_id !== $by->church_id || ! $stage->is_active) {
            throw new MemberException('Choose an open stage of the journey.');
        }
    }

    private function mustChange(User $by, Member $member): void
    {
        if ($member->status === 'erased') {
            throw new MemberException('This record was erased on the person\'s request and cannot be changed.');
        }
        $this->must($by, 'members.manage', $member->unit);
    }

    private function must(User $by, string $permission, ?ChurchUnit $at): void
    {
        if (! $at || ! $this->authz->allows($by, $permission, $at)) {
            throw new MemberException('You may not do that here.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new MemberException('Give a reason. It is kept in the audit trail.');
        }

        return mb_substr($reason, 0, 255);
    }

    private function optional(?string $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
