<?php

namespace App\Http\Controllers\Api;

use App\Domain\Inventory\Money;
use App\Domain\Inventory\Property;
use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AssetLoan;
use App\Models\Church;
use App\Models\Department;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** The property register (part 9a): the list, one item with its loans and history, and the items lent out. */
final class PropertyController
{
    use Concerns;

    public function index(Request $request, Property $property): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:held,in_use,on_loan,in_repair,disposed,all', 'kind' => 'nullable|string|max:12',
            'condition' => 'nullable|string|max:8', 'q' => 'nullable|string|max:100', 'unit_id' => 'nullable|uuid', 'mine' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:200', 'all' => 'nullable|boolean']);
        $status = $f['status'] ?? 'held';
        $query = $property->visible($me)
            ->when($status === 'held', fn ($q) => $q->where('status', '!=', 'disposed'))
            ->when(! in_array($status, ['held', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['condition'] ?? null, fn ($q, $v) => $q->where('condition', $v))
            ->when($f['mine'] ?? false, fn ($q) => $q->where('keeper_id', $me->id))
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->whereIn('unit_id', MemberController::placesUnder($this->unit($request, $v))))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('number', 'ilike', $like)->orWhere('serial_no', 'ilike', $like)
                    ->orWhere('location', 'ilike', $like)->orWhere('description', 'ilike', $like));
            });
        $total = (clone $query)->count();
        $value = (int) (clone $query)->sum('cost_minor');
        // Book value of the whole list (its cost written down over each item's working life).
        $book = (int) (clone $query)->get(['id', 'cost_minor', 'life_years', 'bought_on', 'status'])->sum(fn (Asset $a) => Property::bookValue($a) ?? 0);
        $per = ($f['all'] ?? false) ? 5000 : ($f['per_page'] ?? 50);
        $page = ($f['all'] ?? false) ? 1 : ($f['page'] ?? 1);
        $rows = $query->with(['unit:id,name', 'department:id,name', 'keeper:id,name', 'loans' => fn ($l) => $l->whereNull('returned_on')->with('member:id,first_name,last_name')])
            ->orderBy('name')->orderBy('number')->offset(($page - 1) * $per)->limit($per)->get();

        return response()->json(['rows' => $rows->map(fn (Asset $a) => self::row($a)), 'total' => $total, 'value_minor' => $value, 'book_minor' => $book, 'page' => $page, 'per_page' => $per,
            'currency' => Church::query()->whereKey($me->church_id)->value('currency') ?: 'GHS', 'can_add' => $property->placesToAdd($me) !== [],
            'kinds' => Asset::KINDS, 'statuses' => Asset::STATUSES, 'conditions' => Asset::CONDITIONS]);
    }

    /** Where the person may add items, the departments, and the staff who can keep them. */
    public function options(Request $request, Property $property): JsonResponse
    {
        $me = $this->me($request);
        $places = collect($property->placesToAdd($me));
        abort_if($places->isEmpty(), 403, 'You may not do that here.');
        $departments = Department::query()->where('church_id', $me->church_id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->keyBy('id');

        return response()->json([
            'places' => $places->map(fn ($x) => ['unit_id' => $x['unit']->id, 'name' => $x['unit']->name, 'department_id' => $x['department_id'],
                'department' => $x['department_id'] ? $departments[$x['department_id']]?->name : null])->sortBy('name')->values(),
            'kinds' => Asset::KINDS, 'conditions' => Asset::CONDITIONS, 'disposals' => Asset::DISPOSALS,
            'currency' => Church::query()->whereKey($me->church_id)->value('currency') ?: 'GHS',
            'staff' => $property->staff($me)->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
            'money' => app(Money::class)->options($me),
        ]);
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        $d = $this->rules($request) + $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid', 'condition' => 'nullable|string|max:8',
            'money_account_id' => 'nullable|uuid', 'category_id' => 'nullable|uuid']);
        $a = $property->add($this->me($request), $this->unit($request, $d['unit_id']), $d);

        return response()->json(['id' => $a->id, 'number' => $a->number], 201);
    }

    public function show(Request $request, Property $property, string $id): JsonResponse
    {
        $me = $this->me($request);
        $a = $this->asset($request, $property, $id);
        $manage = $property->mayManage($me, $a);
        $loans = $a->loans()->with('member:id,first_name,last_name', 'lender:id,name', 'receiver:id,name')->latest('out_on')->latest()->limit(100)->get();
        $events = $a->events()->with('doer:id,name')->latest('created_at')->orderByDesc('id')->limit(200)->get(); // ids are time-ordered (UUIDv7)

        return response()->json(self::row($a->load(['unit:id,name', 'department:id,name', 'keeper:id,name',
            'loans' => fn ($l) => $l->whereNull('returned_on')->with('member:id,first_name,last_name')])) + [
                'description' => $a->description, 'supplier' => $a->supplier, 'disposed_on' => $a->disposed_on?->toDateString(), 'disposed_how' => $a->disposed_how,
                'disposed_for_minor' => $a->disposed_for_minor, 'disposed_reason' => $a->disposed_reason,
                'loans' => $loans->map(fn (AssetLoan $l) => self::loanRow($l) + ['lent_by' => $l->lender?->name, 'received_by' => $l->receiver?->name]),
                'history' => $events->map(fn (AssetEvent $e) => ['what' => $e->what, 'note' => $e->note, 'by' => $e->doer?->name, 'at' => $e->created_at->toIso8601String()]),
                'kinds' => Asset::KINDS, 'statuses' => Asset::STATUSES, 'conditions' => Asset::CONDITIONS, 'disposals' => Asset::DISPOSALS,
                'life_years' => $a->life_years, 'photo' => $a->photo_path ? "/api/property/{$a->id}/photo" : null,
                'bought_in_accounts' => $a->bought_entry_id !== null, 'sold_in_accounts' => $a->sold_entry_id !== null,
                'money' => $manage && $a->status !== 'disposed' ? app(Money::class)->options($me) : null,
                'can' => ['manage' => $manage, 'report' => $property->mayReport($me, $a)],
            ]);
    }

    public function update(Request $request, Property $property, string $id): JsonResponse
    {
        $property->update($this->me($request), $this->asset($request, $property, $id), $this->rules($request));

        return response()->json(['ok' => true]);
    }

    public function report(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['condition' => 'required|string|max:8', 'note' => 'nullable|string|max:200']);
        $property->report($this->me($request), $this->asset($request, $property, $id), $d['condition'], $d['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function lend(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['member_id' => 'nullable|uuid', 'borrower_name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:30',
            'out_on' => 'nullable|date', 'due_on' => 'nullable|date', 'note' => 'nullable|string|max:255']);
        $l = $property->lend($this->me($request), $this->asset($request, $property, $id), $d);

        return response()->json(['id' => $l->id], 201);
    }

    public function giveBack(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['condition' => 'required|string|max:8', 'on' => 'nullable|date', 'note' => 'nullable|string|max:255']);
        $property->giveBack($this->me($request), $this->asset($request, $property, $id), $d['condition'], $d['on'] ?? null, $d['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function repair(Request $request, Property $property, string $id): JsonResponse
    {
        $property->repair($this->me($request), $this->asset($request, $property, $id), $request->validate(['note' => 'nullable|string|max:200'])['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function repaired(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['condition' => 'required|string|max:8', 'note' => 'nullable|string|max:200']);
        $property->repaired($this->me($request), $this->asset($request, $property, $id), $d['condition'], $d['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function dispose(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['how' => 'required|string|max:10', 'reason' => 'required|string|max:255', 'amount_minor' => 'nullable|integer|min:0', 'on' => 'nullable|date',
            'buyer' => 'nullable|string|max:120', 'money_account_id' => 'nullable|uuid', 'category_id' => 'nullable|uuid']);
        $property->dispose($this->me($request), $this->asset($request, $property, $id), $d);

        return response()->json(['ok' => true]);
    }

    /** Moved to another place, or into a department's care there. */
    public function move(Request $request, Property $property, string $id): JsonResponse
    {
        $d = $request->validate(['unit_id' => 'required|uuid', 'department_id' => 'nullable|uuid', 'location' => 'nullable|string|max:120', 'note' => 'nullable|string|max:200']);
        $property->moveTo($this->me($request), $this->asset($request, $property, $id), $this->unit($request, $d['unit_id']), $d['department_id'] ?? null,
            $d['location'] ?? null, $d['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function photo(Request $request, Property $property, string $id): Response
    {
        $a = $this->asset($request, $property, $id);
        abort_unless($a->photo_path && Storage::disk('local')->exists($a->photo_path), 404);

        return ChildrenController::photo($a->photo_path);
    }

    public function setPhoto(Request $request, Property $property, string $id): JsonResponse
    {
        $request->validate(['photo' => 'required|file|max:2048']);
        $a = $property->setPhoto($this->me($request), $this->asset($request, $property, $id), $request->file('photo'));

        return response()->json(['photo' => "/api/property/{$a->id}/photo"]);
    }

    public function removePhoto(Request $request, Property $property, string $id): JsonResponse
    {
        $property->removePhoto($this->me($request), $this->asset($request, $property, $id));

        return response()->json(['photo' => null]);
    }

    /** Items lent out (still out, or all loans), at the places the person sees. */
    public function loans(Request $request, Property $property): JsonResponse
    {
        $me = $this->me($request);
        $f = $request->validate(['status' => 'nullable|in:out,late,all', 'all' => 'nullable|boolean']);
        $status = $f['status'] ?? 'out';
        $rows = AssetLoan::query()->where('church_id', $me->church_id)->whereIn('asset_id', $property->visible($me)->select('id'))
            ->when($status !== 'all', fn ($q) => $q->whereNull('returned_on'))
            ->when($status === 'late', fn ($q) => $q->whereDate('due_on', '<', today()))
            ->with('asset:id,number,name,unit_id', 'asset.unit:id,name', 'member:id,first_name,last_name', 'lender:id,name', 'receiver:id,name')
            ->orderByRaw('returned_on is not null')->orderByRaw('due_on is null')->orderBy('due_on')->latest('out_on')
            ->limit(($f['all'] ?? false) ? 5000 : 500)->get();

        return response()->json(['rows' => $rows->map(fn (AssetLoan $l) => self::loanRow($l) + [
            'asset' => ['id' => $l->asset_id, 'number' => $l->asset->number, 'name' => $l->asset->name, 'place' => $l->asset->unit?->name],
            'lent_by' => $l->lender?->name, 'received_by' => $l->receiver?->name])]);
    }

    private function asset(Request $request, Property $property, string $id): Asset
    {
        return $property->visible($this->me($request))->findOrFail($id);
    }

    private function rules(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:150', 'kind' => 'required|string|max:12', 'description' => 'nullable|string|max:2000',
            'serial_no' => 'nullable|string|max:80', 'location' => 'nullable|string|max:120', 'keeper_id' => 'nullable|uuid', 'bought_on' => 'nullable|date',
            'cost_minor' => 'nullable|integer|min:0', 'supplier' => 'nullable|string|max:120', 'life_years' => 'nullable|integer|min:1|max:100']);
    }

    private static function row(Asset $a): array
    {
        $loan = $a->relationLoaded('loans') ? $a->loans->first() : null;

        return ['id' => $a->id, 'number' => $a->number, 'name' => $a->name, 'kind' => $a->kind, 'status' => $a->status, 'condition' => $a->condition,
            'unit' => ['id' => $a->unit_id, 'name' => $a->unit?->name], 'department' => $a->department ? ['id' => $a->department_id, 'name' => $a->department->name] : null,
            'keeper' => $a->keeper ? ['id' => $a->keeper_id, 'name' => $a->keeper->name] : null, 'serial_no' => $a->serial_no, 'location' => $a->location,
            'bought_on' => $a->bought_on?->toDateString(), 'cost_minor' => $a->cost_minor, 'book_minor' => Property::bookValue($a), 'currency' => $a->currency,
            'loan' => $loan ? ['borrower' => $loan->borrower(), 'due_on' => $loan->due_on?->toDateString(), 'late' => $loan->isLate()] : null];
    }

    private static function loanRow(AssetLoan $l): array
    {
        return ['id' => $l->id, 'borrower' => $l->borrower(), 'member_id' => $l->member_id, 'phone' => $l->phone, 'out_on' => $l->out_on->toDateString(),
            'due_on' => $l->due_on?->toDateString(), 'returned_on' => $l->returned_on?->toDateString(), 'returned_condition' => $l->returned_condition,
            'note' => $l->note, 'late' => $l->isLate()];
    }
}
