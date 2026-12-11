<?php

namespace App\Domain\Inventory;

use App\Domain\Members\Photos;
use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AssetLoan;
use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\Department;
use App\Models\Member;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Throwable;
use ZionEX\Platform\Audit\Recorder;

/**
 * The property register (part 9a, paid extra `inventory`).
 *  - inventory.view at a place: see its property and that of the places under it. Held for one department, only the
 *    items in that department's care.
 *  - inventory.manage there: add items, change them, say who keeps them, lend them, send them for repair, let them go.
 *  - The member of staff who keeps an item sees it and can say what condition it is in.
 * An item that has been let go stays on the register as it was; nothing is deleted.
 * Nobody holds any of this unless the licence names `inventory`.
 */
final class Property
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    /** Items the person may see: by place or department, and those they keep. */
    public function visible(User $me): Builder
    {
        return app(Reach::class)->limit(Asset::query()->where('church_id', $me->church_id), $me, 'inventory.view', fn ($w) => $w->orWhere('keeper_id', $me->id));
    }

    public function mayManage(User $me, Asset $a): bool
    {
        return $this->authz->allows($me, 'inventory.manage', $this->scope($a));
    }

    /** Whoever manages it, or the member of staff who keeps it. */
    public function mayReport(User $me, Asset $a): bool
    {
        return ($a->keeper_id === $me->id && $me->is_active && Authorizer::licensed('inventory.view')) || $this->mayManage($me, $a);
    }

    /** Places, and departments there, where the person may add items. @return list<array{unit: ChurchUnit, department_id: ?string}> */
    public function placesToAdd(User $me): array
    {
        return app(Reach::class)->placesToAdd($me);
    }

    /** @param array<string, mixed> $d name, kind, description, serial_no, location, keeper_id, bought_on, cost_minor, supplier, condition, department_id */
    public function add(User $by, ChurchUnit $at, array $d): Asset
    {
        if ($at->church_id !== $by->church_id || ! $at->is_active) {
            throw new InventoryException('Choose an open place for the item.');
        }
        $a = new Asset(['church_id' => $by->church_id, 'unit_id' => $at->id, 'created_by' => $by->id,
            'currency' => Church::query()->whereKey($by->church_id)->value('currency') ?: 'GHS', 'department_id' => $this->department($by, $d['department_id'] ?? null)]);
        $a->fill($this->details($by, $d) + ['condition' => $this->condition($d['condition'] ?? 'good')]);
        if (! $this->mayManage($by, $a)) {
            throw new InventoryException('You may not add property there.');
        }
        if (Money::wanted($d) && ! $a->cost_minor) {
            throw new InventoryException('Give its cost to record it as an expense.');
        }

        return $this->recorder->transaction(function () use ($by, $a, $d) {
            if (Money::wanted($d)) {
                // What it cost, paid now: an expense in the accounts, on the day it was bought.
                $a->bought_entry_id = app(Money::class)->record($by, 'expense', $d, (int) $a->cost_minor, $a->bought_on?->toDateString() ?? today()->toDateString(),
                    $a->supplier, $a->serial_no, "Property bought: {$a->name}")->id;
            }
            $this->recorder->save($by->actor(), $a, 'asset.added');
            $this->event($by, $a, 'added', 'Added to the register'.($a->keeper_id ? ', kept by '.$a->keeper?->name : '').'.');

            return $a;
        });
    }

    public function update(User $by, Asset $a, array $d): Asset
    {
        $this->mustManage($by, $a);
        $this->mustBeHeld($a);
        $keeper = $a->keeper_id;
        $a->fill($this->details($by, $d));

        return $this->recorder->transaction(function () use ($by, $a, $keeper) {
            $changed = array_keys(Recorder::diff($a));
            $this->recorder->save($by->actor(), $a, 'asset.updated');
            if ($a->keeper_id !== $keeper) {
                $this->event($by, $a, 'kept_by', $a->keeper_id ? 'Now kept by '.$a->keeper()->value('name').'.' : 'Nobody keeps it now.');
            }
            $other = array_diff($changed, ['keeper_id', 'updated_at', 'version']);
            if ($other !== []) {
                $this->event($by, $a, 'changed', 'Details changed.');
            }

            return $a;
        });
    }

    /** What condition it is in: the keeper or whoever manages it. */
    public function report(User $by, Asset $a, string $condition, ?string $note): Asset
    {
        if (! $this->mayReport($by, $a)) {
            throw new InventoryException('You may not do that here.');
        }
        $this->mustBeHeld($a);
        $condition = $this->condition($condition);
        $note = trim((string) $note) ?: null;
        if ($condition === $a->condition && $note === null) {
            return $a;
        }
        $a->condition = $condition;

        return $this->recorder->transaction(function () use ($by, $a, $note) {
            $this->recorder->save($by->actor(), $a, 'asset.condition', $note);
            $this->event($by, $a, 'condition', Asset::CONDITIONS[$a->condition].($note ? ": {$note}" : '.'));

            return $a;
        });
    }

    // ---- Loans ------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d member_id, borrower_name, phone, out_on, due_on, note */
    public function lend(User $by, Asset $a, array $d): AssetLoan
    {
        $this->mustManage($by, $a);
        if ($a->status !== 'in_use') {
            throw new InventoryException(match ($a->status) {
                'on_loan' => 'It is already lent out.', 'in_repair' => 'It is being repaired.', default => 'It has been let go.',
            });
        }
        $member = filled($d['member_id'] ?? null) ? Member::query()->where('church_id', $by->church_id)->find($d['member_id']) : null;
        if (filled($d['member_id'] ?? null) && ! $member) {
            throw new InventoryException('There is no such member.');
        }
        $name = trim((string) ($d['borrower_name'] ?? '')) ?: null;
        if (! $member && $name === null) {
            throw new InventoryException('Say who is borrowing it.');
        }
        $out = $this->day($d['out_on'] ?? null) ?? today()->toDateString();
        $due = $this->day($d['due_on'] ?? null);
        if ($out > today()->toDateString()) {
            throw new InventoryException('It cannot go out on a day still to come.');
        }
        if ($due !== null && $due < $out) {
            throw new InventoryException('It cannot be due back before it goes out.');
        }
        $loan = new AssetLoan(['church_id' => $a->church_id, 'asset_id' => $a->id, 'member_id' => $member?->id, 'borrower_name' => $member ? null : mb_substr($name, 0, 120),
            'phone' => mb_substr(trim((string) ($d['phone'] ?? '')), 0, 30) ?: null, 'out_on' => $out, 'due_on' => $due,
            'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'lent_by' => $by->id]);
        $a->status = 'on_loan';

        return $this->recorder->transaction(function () use ($by, $a, $loan) {
            $this->recorder->save($by->actor(), $loan, 'asset.lent');
            $this->recorder->save($by->actor(), $a, 'asset.lent');
            $this->event($by, $a, 'lent', 'Lent to '.$loan->borrower().($loan->due_on ? ', due back '.$loan->due_on->format('j M Y') : '').'.');

            return $loan;
        });
    }

    /** It came back: the day, and the condition it came back in. */
    public function giveBack(User $by, Asset $a, string $condition, ?string $on, ?string $note): AssetLoan
    {
        $this->mustManage($by, $a);
        $loan = $a->loans()->whereNull('returned_on')->latest('out_on')->first();
        if ($a->status !== 'on_loan' || ! $loan) {
            throw new InventoryException('It is not lent out.');
        }
        $on = $this->day($on) ?? today()->toDateString();
        if ($on < $loan->out_on->toDateString() || $on > today()->toDateString()) {
            throw new InventoryException('It came back between the day it went out and today.');
        }
        $condition = $this->condition($condition);
        $note = mb_substr(trim((string) $note), 0, 255) ?: null;
        $loan->fill(['returned_on' => $on, 'returned_condition' => $condition, 'received_by' => $by->id]);
        if ($note !== null) {
            $loan->note = trim(($loan->note ? $loan->note.' · ' : '').$note);
            $loan->note = mb_substr($loan->note, 0, 255);
        }
        $a->fill(['status' => 'in_use', 'condition' => $condition]);

        return $this->recorder->transaction(function () use ($by, $a, $loan, $note) {
            $this->recorder->save($by->actor(), $loan, 'asset.returned');
            $this->recorder->save($by->actor(), $a, 'asset.returned');
            $this->event($by, $a, 'returned', 'Back from '.$loan->borrower().' in '.mb_strtolower(Asset::CONDITIONS[$a->condition]).' condition'.($note ? ": {$note}" : '.'));

            return $loan;
        });
    }

    // ---- Repairs and letting go -------------------------------------------------------------------------------------

    public function repair(User $by, Asset $a, ?string $note): Asset
    {
        $this->mustManage($by, $a);
        if ($a->status !== 'in_use') {
            throw new InventoryException($a->status === 'on_loan' ? 'It is lent out; record it back first.' : ($a->status === 'in_repair' ? 'It is already being repaired.' : 'It has been let go.'));
        }
        $note = mb_substr(trim((string) $note), 0, 200) ?: null;
        $a->status = 'in_repair';

        return $this->recorder->transaction(function () use ($by, $a, $note) {
            $this->recorder->save($by->actor(), $a, 'asset.repair', $note);
            $this->event($by, $a, 'repair', 'Sent for repair'.($note ? ": {$note}" : '.'));

            return $a;
        });
    }

    public function repaired(User $by, Asset $a, string $condition, ?string $note): Asset
    {
        $this->mustManage($by, $a);
        if ($a->status !== 'in_repair') {
            throw new InventoryException('It is not being repaired.');
        }
        $note = mb_substr(trim((string) $note), 0, 200) ?: null;
        $a->fill(['status' => 'in_use', 'condition' => $this->condition($condition)]);

        return $this->recorder->transaction(function () use ($by, $a, $note) {
            $this->recorder->save($by->actor(), $a, 'asset.repaired', $note);
            $this->event($by, $a, 'repaired', 'Back from repair in '.mb_strtolower(Asset::CONDITIONS[$a->condition]).' condition'.($note ? ": {$note}" : '.'));

            return $a;
        });
    }

    /** Sold, given away, scrapped, lost or stolen. The item stays on the register, as it was. */
    public function dispose(User $by, Asset $a, array $d): Asset
    {
        $this->mustManage($by, $a);
        if ($a->status === 'disposed') {
            throw new InventoryException('It has already been let go.');
        }
        if ($a->status === 'on_loan') {
            throw new InventoryException('It is lent out; record it back first, or say it was lost.');
        }
        $how = (string) ($d['how'] ?? '');
        if (! array_key_exists($how, Asset::DISPOSALS)) {
            throw new InventoryException('Say how it went: sold, given away, scrapped, lost or stolen.');
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw new InventoryException('Say why, or what happened.');
        }
        $for = $d['amount_minor'] ?? null;
        if ($how === 'sold' && (! is_numeric($for) || (int) $for < 0)) {
            throw new InventoryException('Give what it was sold for.');
        }
        $on = $this->day($d['on'] ?? null) ?? today()->toDateString();
        if ($on > today()->toDateString()) {
            throw new InventoryException('It cannot go on a day still to come.');
        }
        if (Money::wanted($d) && ($how !== 'sold' || (int) $for <= 0)) {
            throw new InventoryException('Only a sale, with what it was sold for, can be recorded as income.');
        }
        $a->fill(['status' => 'disposed', 'disposed_on' => $on, 'disposed_how' => $how, 'disposed_for_minor' => $how === 'sold' ? (int) $for : null,
            'disposed_reason' => mb_substr($reason, 0, 255)]);

        return $this->recorder->transaction(function () use ($by, $a, $d, $on) {
            if (Money::wanted($d)) {
                $a->sold_entry_id = app(Money::class)->record($by, 'income', $d, (int) $a->disposed_for_minor, $on, trim((string) ($d['buyer'] ?? '')) ?: null, $a->number,
                    "Property sold: {$a->name}")->id;
            }
            $this->recorder->save($by->actor(), $a, 'asset.disposed', $a->disposed_reason);
            $this->event($by, $a, 'disposed', Asset::DISPOSALS[$a->disposed_how].($a->disposed_for_minor !== null ? ' for '.$a->currency.' '.number_format($a->disposed_for_minor / 100, 2) : '')
                .": {$a->disposed_reason}");

            return $a;
        });
    }

    /** Staff who can keep an item: anyone with an open account in the church. */
    /**
     * The item moved to another place (or into a department's care there). Written in its history; whoever keeps it
     * still keeps it. The person must look after property at both places.
     */
    public function moveTo(User $by, Asset $a, ChurchUnit $to, ?string $departmentId, ?string $location, ?string $note): Asset
    {
        $this->mustManage($by, $a);
        $this->mustBeHeld($a);
        if ($a->status === 'on_loan') {
            throw new InventoryException('It is lent out; record it back first.');
        }
        if ($to->church_id !== $by->church_id || ! $to->is_active) {
            throw new InventoryException('Choose an open place to move it to.');
        }
        $from = $a->unit?->name;
        $department = $this->department($by, $departmentId);
        if ($to->id === $a->unit_id && $department === $a->department_id) {
            throw new InventoryException('It is already there.');
        }
        $a->fill(['unit_id' => $to->id, 'department_id' => $department, 'location' => mb_substr(trim((string) $location), 0, 120) ?: null]);
        $a->setRelation('unit', $to);
        if (! $this->mayManage($by, $a)) {
            throw new InventoryException("You may not keep property at {$to->name}.");
        }
        $note = trim((string) $note);

        return $this->recorder->transaction(function () use ($by, $a, $from, $to, $note) {
            $this->recorder->save($by->actor(), $a, 'asset.moved', $note ?: null);
            $this->event($by, $a, 'moved', "Moved from {$from} to {$to->name}".($a->location ? " ({$a->location})" : '').($note ? ": {$note}" : '.'));

            return $a;
        });
    }

    public function setPhoto(User $by, Asset $a, UploadedFile $file): Asset
    {
        $this->mustManage($by, $a);
        $this->mustBeHeld($a);
        $old = $a->photo_path;
        $a->photo_path = Photos::store($file, 'property');
        try {
            $this->recorder->transaction(function () use ($by, $a, $old) {
                $this->recorder->save($by->actor(), $a, 'asset.photo_changed');
                $this->event($by, $a, 'photo', $old ? 'Photo changed.' : 'Photo added.');
            });
        } catch (Throwable $e) {
            Photos::delete($a->photo_path);
            throw $e;
        }
        Photos::delete($old);

        return $a;
    }

    public function removePhoto(User $by, Asset $a): Asset
    {
        $this->mustManage($by, $a);
        $this->mustBeHeld($a);
        $old = $a->photo_path;
        if (! $old) {
            return $a;
        }
        $a->photo_path = null;
        $this->recorder->transaction(function () use ($by, $a) {
            $this->recorder->save($by->actor(), $a, 'asset.photo_removed');
            $this->event($by, $a, 'photo', 'Photo removed.');
        });
        Photos::delete($old);

        return $a;
    }

    /**
     * What it is worth on the books: its cost, written down evenly over its working life from the day it was bought
     * (straight line), never below nothing. Without a working life it stays at cost; let go, it is worth nothing.
     */
    public static function bookValue(Asset $a, ?string $on = null): ?int
    {
        if ($a->status === 'disposed') {
            return 0;
        }
        if ($a->cost_minor === null) {
            return null;
        }
        if (! $a->life_years || ! $a->bought_on) {
            return $a->cost_minor;
        }
        $days = max(0, CarbonImmutable::parse($a->bought_on->toDateString())->diffInDays(CarbonImmutable::parse($on ?? today()->toDateString()), false));
        $left = 1 - $days / ($a->life_years * 365.25);

        return (int) max(0, round($a->cost_minor * $left));
    }

    public function staff(User $me): Builder
    {
        return User::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name');
    }

    /** Loans still out and past the day they were due back, at places the person manages. */
    public function lateLoans(User $me): int
    {
        if (! Authorizer::licensed('inventory.manage')) {
            return 0;
        }

        return AssetLoan::query()->where('church_id', $me->church_id)->whereNull('returned_on')->whereDate('due_on', '<', today())
            ->whereHas('asset', fn ($a) => $a->whereIn('unit_id', $this->authz->reach($me, 'inventory.manage')))->count();
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------------

    private function scope(Asset $a): Scope
    {
        return app(Reach::class)->scope($a->unit_id, $a->department_id, $a->unit);
    }

    private function event(User $by, Asset $a, string $what, string $note): void
    {
        AssetEvent::query()->create(['church_id' => $a->church_id, 'asset_id' => $a->id, 'what' => $what, 'note' => mb_substr($note, 0, 255), 'by' => $by->id]);
    }

    private function details(User $by, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new InventoryException('Give the item a name.');
        }
        $kind = (string) ($d['kind'] ?? 'other');
        if (! array_key_exists($kind, Asset::KINDS)) {
            throw new InventoryException('Choose what kind of item it is.');
        }
        $cost = $d['cost_minor'] ?? null;
        if ($cost !== null && (! is_numeric($cost) || (int) $cost < 0)) {
            throw new InventoryException('The cost is an amount from 0, or leave it empty.');
        }
        $bought = $this->day($d['bought_on'] ?? null);
        if ($bought !== null && $bought > today()->toDateString()) {
            throw new InventoryException('It cannot be bought on a day still to come.');
        }
        $keeper = null;
        if (filled($d['keeper_id'] ?? null)) {
            $keeper = User::query()->where('church_id', $by->church_id)->where('is_active', true)->find($d['keeper_id']);
            if (! $keeper) {
                throw new InventoryException('Choose a member of staff to keep it.');
            }
        }
        $life = $d['life_years'] ?? null;
        if ($life !== null && $life !== '' && (! is_numeric($life) || (int) $life < 1 || (int) $life > 100)) {
            throw new InventoryException('The working life is from 1 to 100 years, or leave it empty.');
        }
        $text = fn (string $k, int $max) => mb_substr(trim((string) ($d[$k] ?? '')), 0, $max) ?: null;

        return ['name' => mb_substr($name, 0, 150), 'kind' => $kind, 'description' => trim((string) ($d['description'] ?? '')) ?: null,
            'serial_no' => $text('serial_no', 80), 'location' => $text('location', 120), 'keeper_id' => $keeper?->id, 'bought_on' => $bought,
            'cost_minor' => $cost === null ? null : (int) $cost, 'supplier' => $text('supplier', 120), 'life_years' => $life === null || $life === '' ? null : (int) $life];
    }

    private function condition(string $c): string
    {
        if (! array_key_exists($c, Asset::CONDITIONS)) {
            throw new InventoryException('Choose good, fair, poor or broken.');
        }

        return $c;
    }

    private function department(User $by, ?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $d = Department::query()->where('church_id', $by->church_id)->find($id);
        if (! $d) {
            throw new InventoryException('There is no such department.');
        }

        return $d->id;
    }

    private function day(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v)->toDateString();
        } catch (Throwable) {
            throw new InventoryException('Check the date.');
        }
    }

    private function mustManage(User $by, Asset $a): void
    {
        if (! $this->mayManage($by, $a)) {
            throw new InventoryException('You may not do that here.');
        }
    }

    private function mustBeHeld(Asset $a): void
    {
        if ($a->status === 'disposed') {
            throw new InventoryException('It has been let go; its record stays as it was.');
        }
    }
}
