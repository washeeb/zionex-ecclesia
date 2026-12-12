<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\Care\Prayers;
use App\Domain\Media\Media;
use App\Domain\Media\MediaFiles;
use App\Domain\Media\Player;
use App\Http\Controllers\Controller;
use App\Models\DepartmentMember;
use App\Models\GroupMember;
use App\Models\LiveStream;
use App\Models\MemberAccount;
use App\Models\PrayerRequest;
use App\Models\Sermon;
use App\Models\SermonSeries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prayer requests, the member's own groups, sermons and the live service in the member app (part 11c). Prayer requests are
 * the member's own (what they sent from the app); groups are the ones they are in; sermons and live services are the
 * church's published ones, as on the public pages, but open to signed-in members even when those pages are shut.
 */
final class MemberCommunityController extends Controller
{
    public function __construct(private readonly Prayers $prayers, private readonly Media $media) {}

    public function prayers(): JsonResponse
    {
        $rows = $this->prayers->sentBy($this->me()->member)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return response()->json(['requests' => $rows->map(fn (PrayerRequest $p) => $this->prayer($p))->values()]);
    }

    public function pray(Request $request): JsonResponse
    {
        $d = $request->validate(['request' => 'required|string|max:3000', 'sharing' => 'required|in:pastors,church', 'anonymous' => 'boolean']);

        return response()->json($this->prayer($this->prayers->recordForMember($this->me(), $d['request'], $d['sharing'], (bool) ($d['anonymous'] ?? false))), 201);
    }

    public function answered(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['testimony' => 'nullable|string|max:3000']);

        return response()->json($this->prayer($this->prayers->answeredByMember($this->me(), $this->mine($id), $d['testimony'] ?? null)));
    }

    public function withdraw(string $id): JsonResponse
    {
        return response()->json($this->prayer($this->prayers->withdrawByMember($this->me(), $this->mine($id))));
    }

    /** The groups and departments the member is in now, with who leads them. Names only: no one's phone or e-mail. */
    public function groups(): JsonResponse
    {
        $member = $this->me()->member;
        $groups = GroupMember::query()->where('member_id', $member->id)->whereNull('left_on')
            ->whereHas('group', fn ($q) => $q->where('is_active', true))
            ->with(['group.unit:id,name', 'group.meetings' => fn ($q) => $q->orderByDesc('held_on')->limit(1)])->get();
        $leaders = GroupMember::query()->whereIn('group_id', $groups->pluck('group_id'))->whereNull('left_on')->whereIn('role', ['leader', 'assistant'])
            ->with('member:id,first_name,last_name')->get()->groupBy('group_id');
        $departments = DepartmentMember::query()->where('member_id', $member->id)->whereNull('left_on')
            ->whereHas('department', fn ($q) => $q->where('is_active', true))->with('department:id,name', 'unit:id,name')->get();

        return response()->json([
            'groups' => $groups->map(fn (GroupMember $m) => ['id' => $m->group_id, 'name' => $m->group->name, 'kind' => $m->group->kind,
                'place' => $m->group->unit?->name, 'role' => $m->role, 'since' => $m->joined_on?->toDateString(),
                'leaders' => ($leaders[$m->group_id] ?? collect())->filter(fn (GroupMember $l) => $l->member)
                    ->map(fn (GroupMember $l) => ['name' => $l->member->name(), 'role' => $l->role])->values(),
                'last_met' => $m->group->meetings->first()?->held_on?->toDateString()])->values(),
            'departments' => $departments->map(fn (DepartmentMember $m) => ['id' => $m->department_id, 'name' => $m->department->name,
                'place' => $m->unit?->name, 'role' => $m->role, 'since' => $m->joined_on?->toDateString()])->values(),
        ]);
    }

    /** What is live now and coming up, with the player address, and the live audio when there is one. */
    public function live(): JsonResponse
    {
        if (! Media::on()) {
            return response()->json(['open' => false, 'live' => [], 'next' => [], 'listen_url' => null]);
        }
        $church = $this->me()->church_id;
        $s = $this->media->settings($church);
        $row = fn (LiveStream $l) => ['id' => $l->id, 'title' => $l->title, 'place' => $l->unit?->name, 'starts_at' => $l->starts_at->toIso8601String(),
            'player' => $l->status === 'live' ? Player::embed($l->provider, $l->source_ref, $s->cloudflare_code, $s->ownPlayer()) : null,
            'live_cast' => (bool) $l->live_cast];
        $live = LiveStream::query()->where('church_id', $church)->where('status', 'live')->with('unit:id,name')->orderByDesc('went_live_at')->get();
        $next = LiveStream::query()->where('church_id', $church)->where('status', 'scheduled')->where('starts_at', '>=', now()->subHours(3))
            ->with('unit:id,name')->orderBy('starts_at')->limit(5)->get();

        return response()->json(['open' => true, 'live' => $live->map($row)->values(), 'next' => $next->map($row)->values(), 'listen_url' => $s->listen_url]);
    }

    public function sermons(Request $request): JsonResponse
    {
        if (! Media::on()) {
            return response()->json(['open' => false, 'rows' => [], 'series' => [], 'more' => false]);
        }
        $f = $request->validate(['series' => 'nullable|uuid', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:1000']);
        $church = $this->me()->church_id;
        $page = (int) ($f['page'] ?? 1);
        $query = Sermon::query()->where('church_id', $church)->where('is_published', true)
            ->when($f['series'] ?? null, fn ($q, $v) => $q->where('series_id', $v))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('speaker', 'ilike', $like)->orWhere('scripture', 'ilike', $like));
            });
        $rows = $query->with('series:id,name')->orderByDesc('preached_on')->orderByDesc('created_at')->offset(($page - 1) * 20)->limit(21)->get();
        $series = SermonSeries::query()->where('church_id', $church)->where('is_active', true)
            ->whereHas('sermons', fn ($q) => $q->where('is_published', true))->orderBy('name')->get(['id', 'name']);

        return response()->json(['open' => true, 'more' => $rows->count() > 20, 'series' => $series,
            'rows' => $rows->take(20)->map(fn (Sermon $s) => ['id' => $s->id, 'title' => $s->title, 'speaker' => $s->speaker,
                'preached_on' => $s->preached_on->toDateString(), 'scripture' => $s->scripture, 'series' => $s->series?->name])->values()]);
    }

    public function sermon(string $id): JsonResponse
    {
        $s = $this->published($id)->load('series:id,name', 'unit:id,name');
        $code = $this->media->settings($s->church_id)->cloudflare_code;

        return response()->json(['id' => $s->id, 'title' => $s->title, 'speaker' => $s->speaker, 'preached_on' => $s->preached_on->toDateString(),
            'scripture' => $s->scripture, 'series' => $s->series?->name, 'place' => $s->unit?->name, 'summary' => $s->summary, 'notes' => $s->notes,
            'player' => $s->video_provider === 'own' ? null : Player::embed($s->video_provider, $s->video_ref, $code),
            'video' => $s->video_provider === 'own' && $s->recording_path ? url('/my-api/sermons/'.$s->id.'/video.mp4') : null,
            'recording_coming' => $s->video_provider === 'own' && ! $s->recording_path]);
    }

    /** A recording on the church's own media server, with byte ranges (seeking needs them). */
    public function video(MediaFiles $files, string $id): Response
    {
        $s = $this->published($id);
        abort_unless((bool) $s->recording_path, 404);

        return $files->serve($s->church_id, $s->recording_in_cloud, 'media', $s->recording_path, 'video/mp4', 'private, max-age=86400');
    }

    private function published(string $id): Sermon
    {
        abort_unless(Media::on(), 404);

        return Sermon::query()->where('church_id', $this->me()->church_id)->where('is_published', true)->findOrFail($id);
    }

    private function mine(string $id): PrayerRequest
    {
        return $this->prayers->sentBy($this->me()->member)->findOrFail($id);
    }

    private function prayer(PrayerRequest $p): array
    {
        return ['id' => $p->id, 'request' => $p->request, 'sharing' => $p->sharing, 'anonymous' => $p->anonymous, 'status' => $p->status,
            'testimony' => $p->testimony, 'sent_on' => $p->created_at->toDateString(), 'answered_on' => $p->answered_at?->toDateString()];
    }

    private function me(): MemberAccount
    {
        /** @var MemberAccount */
        return Auth::guard('member')->user();
    }
}
