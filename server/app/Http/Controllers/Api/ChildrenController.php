<?php

namespace App\Http\Controllers\Api;

use App\Domain\Attendance\Children;
use App\Domain\Attendance\Services;
use App\Models\ChildCheckin;
use App\Models\ChildCollector;
use App\Models\ChildRoom;
use App\Models\Member;
use App\Models\Service;
use App\Security\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Children's check-in (part 2b): rooms, finding a family at the desk, checking children in with one pick-up code,
 * labels, collecting with the code and the photo check, and who may collect each child.
 */
final class ChildrenController
{
    use Concerns;

    /** Children are under 18 by date of birth, or children in their household when no date is known. */
    public const CHILD_AGE = 18;

    public function rooms(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $authz = app(Authorizer::class);
        $reach = array_values(array_unique([...$authz->reach($me, 'attendance.view'), ...$authz->reach($me, 'attendance.record')]));
        $record = $authz->reach($me, 'attendance.record');
        $f = $request->validate(['unit_id' => 'nullable|uuid']);

        return response()->json(ChildRoom::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)
            ->when($f['unit_id'] ?? null, fn ($q, $v) => $q->where('unit_id', $v))->with('unit')->orderBy('min_age')->orderBy('name')->get()
            ->map(fn (ChildRoom $r) => ['id' => $r->id, 'name' => $r->name, 'min_age' => $r->min_age, 'max_age' => $r->max_age, 'capacity' => $r->capacity,
                'is_active' => $r->is_active, 'unit' => ['id' => $r->unit->id, 'name' => $r->unit->name], 'can_change' => in_array($r->unit_id, $record, true)]));
    }

    public function storeRoom(Request $request, Children $children): JsonResponse
    {
        $d = $this->roomData($request, true);
        $r = $children->addRoom($this->me($request), $this->unit($request, $d['unit_id']), $d['name'], $d['min_age'] ?? null, $d['max_age'] ?? null, $d['capacity'] ?? null);

        return response()->json(['id' => $r->id], 201);
    }

    public function updateRoom(Request $request, Children $children, string $id): JsonResponse
    {
        $d = $this->roomData($request, false);
        $children->updateRoom($this->me($request), $this->room($request, $id), $d['name'], $d['min_age'] ?? null, $d['max_age'] ?? null, $d['capacity'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function closeRoom(Request $request, Children $children, string $id): JsonResponse
    {
        $children->setRoomActive($this->me($request), $this->room($request, $id), false, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function reopenRoom(Request $request, Children $children, string $id): JsonResponse
    {
        $children->setRoomActive($this->me($request), $this->room($request, $id), true, (string) $request->validate(['reason' => 'required|string|max:255'])['reason']);

        return response()->json(['ok' => true]);
    }

    /**
     * At the desk: children whose name matches, or whose household has someone whose name or phone matches (the parent
     * says their own name). Each child with the room that suits their age and the adults of their household.
     */
    public function families(Request $request, Children $children, string $id): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => 'required|string|min:2|max:100'])['q']);
        $me = $this->me($request);
        $service = $this->service($request, $id);
        $reach = app(Authorizer::class)->reach($me, 'attendance.record');
        $matched = Member::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->where('status', 'active');
        MemberController::searchWords($matched, $q);
        $matched = $matched->limit(50)->get();
        $households = $matched->pluck('household_id')->filter()->unique();
        $kids = Member::query()->where('church_id', $me->church_id)->where('status', 'active')
            ->where(fn ($w) => $w->whereIn('id', $matched->pluck('id'))->orWhereIn('household_id', $households))
            ->where(fn ($w) => $w->whereDate('date_of_birth', '>', now()->subYears(self::CHILD_AGE))->orWhere(fn ($x) => $x->whereNull('date_of_birth')->where('household_role', 'child')))
            ->with('household', 'unit')->orderBy('last_name')->orderBy('first_name')->limit(30)->get();
        $in = $service->childCheckins()->where('status', 'in')->pluck('child_id')->flip();
        $adults = Member::query()->whereIn('household_id', $kids->pluck('household_id')->filter()->unique())->where('status', 'active')
            ->where(fn ($w) => $w->whereNull('date_of_birth')->where(fn ($x) => $x->whereNull('household_role')->orWhere('household_role', '!=', 'child'))
                ->orWhereDate('date_of_birth', '<=', now()->subYears(self::CHILD_AGE)))->get()->groupBy('household_id');

        return response()->json($kids->map(fn (Member $c) => [
            'id' => $c->id, 'name' => $c->name(), 'first_name' => $c->first_name, 'reference' => $c->reference(), 'age' => $c->age(), 'unit' => $c->unit->name,
            'allergies' => $c->allergies, 'care_notes' => $c->care_notes, 'has_photo' => (bool) $c->photo_path, 'checked_in' => isset($in[$c->id]),
            'household' => $c->household?->name, 'suggested_room' => $children->suggestRoom($c, $service->unit_id)?->id,
            'adults' => ($adults[$c->household_id] ?? collect())->map(fn (Member $a) => ['id' => $a->id, 'name' => $a->name(), 'email' => $a->email !== null])->values(),
        ])->values());
    }

    public function checkIn(Request $request, Children $children, string $id): JsonResponse
    {
        $d = $request->validate(['children' => 'required|array|min:1|max:12', 'children.*.member_id' => 'required|uuid', 'children.*.room_id' => 'required|uuid',
            'brought_by_member_id' => 'nullable|uuid', 'brought_by_name' => 'nullable|string|max:150', 'email_code' => 'nullable|boolean']);
        $me = $this->me($request);
        $service = $this->service($request, $id);
        $reach = app(Authorizer::class)->reach($me, 'attendance.record');
        $list = collect($d['children'])->map(fn ($row) => [
            'child' => Member::query()->where('church_id', $me->church_id)->whereIn('unit_id', $reach)->findOrFail($row['member_id']),
            'room' => ChildRoom::query()->where('church_id', $me->church_id)->findOrFail($row['room_id']),
        ])->all();
        $brought = ($d['brought_by_member_id'] ?? null) ? Member::query()->where('church_id', $me->church_id)->findOrFail($d['brought_by_member_id']) : null;
        $r = $children->checkIn($me, $service, $list, $brought, $d['brought_by_name'] ?? null, (bool) ($d['email_code'] ?? false));
        $r['checkins']->each->load('child', 'room', 'broughtBy');

        return response()->json(['code' => $r['code'], 'emailed_to' => $r['emailed_to'], 'email_error' => $r['email_error'],
            'labels' => self::labels($service, $r['checkins'])], 201);
    }

    /** The labels again (the printer jammed): for the children still in with that code. */
    public function labelsFor(Request $request, Children $children, string $id): JsonResponse
    {
        $code = (string) $request->validate(['code' => 'required|string|max:8'])['code'];
        $service = $this->service($request, $id);

        return response()->json(['code' => strtoupper($code), 'labels' => self::labels($service, $children->withCode($this->me($request), $service, $code))]);
    }

    /** At pick-up: the children with this code, their photos, and who may collect them (with photos). */
    public function pickup(Request $request, Children $children, string $id): JsonResponse
    {
        $code = (string) $request->validate(['code' => 'required|string|max:8'])['code'];
        $service = $this->service($request, $id);
        $found = $children->withCode($this->me($request), $service, $code);
        abort_if($found->isEmpty(), 422, 'No child still in has that code. Check the tag, or find the child under Still in.');

        return response()->json(self::checkinRows($found, true));
    }

    public function collect(Request $request, Children $children, string $id): JsonResponse
    {
        $d = $request->validate(['code' => 'nullable|string|max:8', 'collector' => 'nullable|string|max:40', 'other_name' => 'nullable|string|max:150', 'reason' => 'nullable|string|max:255']);
        $checkin = ChildCheckin::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->service($request, $checkin->service_id);
        $children->collect($this->me($request), $checkin, $d['code'] ?? null, $d['collector'] ?? null, $d['other_name'] ?? null, $d['reason'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Children still in rooms (one service, or every service the person records at). */
    public function stillIn(Request $request, Children $children): JsonResponse
    {
        $f = $request->validate(['service_id' => 'nullable|uuid']);
        $service = ($f['service_id'] ?? null) ? $this->service($request, $f['service_id']) : null;

        return response()->json(self::checkinRows($children->stillIn($this->me($request), $service), true));
    }

    public function collectors(Request $request, Children $children, string $id): JsonResponse
    {
        $child = $this->child($request, $id);

        return response()->json(['can_change' => $children->mayKeepCollectors($this->me($request), $child), 'rows' => self::collectorRows($child)]);
    }

    public function addCollector(Request $request, Children $children, string $id): JsonResponse
    {
        $d = $request->validate(['member_id' => 'nullable|uuid', 'name' => 'nullable|string|max:150', 'phone' => 'nullable|string|max:30',
            'relationship' => 'required|string|max:50', 'photo' => 'nullable|file|max:2048', 'photo_agreed' => 'nullable|boolean']);
        $child = $this->child($request, $id);
        $member = ($d['member_id'] ?? null) ? Member::query()->where('church_id', $child->church_id)->findOrFail($d['member_id']) : null;
        $children->addCollector($this->me($request), $child, $member, $d['name'] ?? null, $d['phone'] ?? null, $d['relationship'], $request->file('photo'), (bool) ($d['photo_agreed'] ?? false));

        return response()->json(['rows' => self::collectorRows($child)], 201);
    }

    public function removeCollector(Request $request, Children $children, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $c = ChildCollector::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $child = $this->child($request, $c->child_id);
        $children->removeCollector($this->me($request), $c, $reason);

        return response()->json(['rows' => self::collectorRows($child)]);
    }

    public function collectorPhoto(Request $request, string $id): Response
    {
        $c = ChildCollector::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
        $this->child($request, $c->child_id);
        abort_unless($c->photo_path && Storage::disk('local')->exists($c->photo_path), 404);

        return self::photo($c->photo_path);
    }

    /** A private photo: never cached by the browser or a proxy. */
    public static function photo(string $path): Response
    {
        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return list<array<string, mixed>> */
    public static function collectorRows(Member $child): array
    {
        return $child->collectors()->where('is_active', true)->with('member')->orderBy('created_at')->get()->map(fn (ChildCollector $c) => [
            'id' => $c->id, 'name' => $c->displayName(), 'relationship' => $c->relationship, 'phone' => $c->member?->phone ?? $c->phone,
            'member_id' => $c->collector_member_id,
            'photo' => $c->collector_member_id ? ($c->member?->photo_path ? "/api/members/{$c->collector_member_id}/photo" : null)
                : ($c->photo_path ? "/api/child-collectors/{$c->id}/photo" : null),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, ChildCheckin>  $rows
     * @return list<array<string, mixed>>
     */
    public static function checkinRows(Collection $rows, bool $withCollectors = false): array
    {
        return $rows->map(fn (ChildCheckin $c) => [
            'id' => $c->id, 'status' => $c->status, 'at' => $c->checked_in_at->toIso8601String(), 'collected_at' => $c->collected_at?->toIso8601String(),
            'child' => ['id' => $c->child->id, 'name' => $c->child->name(), 'first_name' => $c->child->first_name, 'age' => $c->child->age(),
                'allergies' => $c->child->allergies, 'care_notes' => $c->child->care_notes, 'photo' => $c->child->photo_path ? "/api/members/{$c->child->id}/photo" : null],
            'room' => $c->room->name, 'brought_by' => $c->broughtBy?->name() ?? $c->brought_by_name,
            'brought_by_photo' => $c->broughtBy?->photo_path ? "/api/members/{$c->broughtBy->id}/photo" : null,
            'collected_by_name' => $c->collector?->displayName() ?? $c->collector_name, 'code_matched' => $c->code_matched, 'wrong_codes' => $c->wrong_codes,
            'service' => $c->relationLoaded('service') ? ['id' => $c->service->id, 'label' => $c->service->label()] : null,
        ] + ($withCollectors ? ['collectors' => self::collectorRows($c->child)] : []))->values()->all();
    }

    /**
     * What the labels print: each child's (name, room, code, allergies) and one parent's tag (code and the children).
     *
     * @param  Collection<int, ChildCheckin>  $rows
     */
    private static function labels(Service $service, Collection $rows): array
    {
        return ['service' => $service->label(), 'assembly' => $service->unit->name,
            'children' => $rows->map(fn (ChildCheckin $c) => ['name' => $c->child->name(), 'room' => $c->room->name, 'code' => $c->code, 'allergies' => $c->child->allergies,
                'at' => $c->checked_in_at->format('H:i')])->values(),
            'parent' => ['code' => $rows->first()?->code, 'brought_by' => $rows->first()?->broughtBy?->name() ?? $rows->first()?->brought_by_name,
                'children' => $rows->map(fn (ChildCheckin $c) => $c->child->first_name)->values()]];
    }

    /** @return array<string, mixed> */
    private function roomData(Request $request, bool $creating): array
    {
        return $request->validate(($creating ? ['unit_id' => 'required|uuid'] : []) + ['name' => 'required|string|max:100', 'min_age' => 'nullable|integer|min:0|max:18',
            'max_age' => 'nullable|integer|min:0|max:18', 'capacity' => 'nullable|integer|min:1|max:1000']);
    }

    private function room(Request $request, string $id): ChildRoom
    {
        return ChildRoom::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }

    /** A child the person may see (members.view, or attendance.record for the desk), or 404. */
    private function child(Request $request, string $id): Member
    {
        $me = $this->me($request);
        $child = Member::query()->where('church_id', $me->church_id)->find($id);
        $authz = app(Authorizer::class);
        abort_unless($child && ($authz->allows($me, 'members.view', $child->unit) || $authz->allows($me, 'attendance.record', $child->unit)), 404);

        return $child;
    }

    private function service(Request $request, string $id): Service
    {
        $service = Service::query()->where('church_id', $this->me($request)->church_id)->find($id);
        abort_unless($service && app(Services::class)->mayView($this->me($request), $service), 404);

        return $service;
    }
}
