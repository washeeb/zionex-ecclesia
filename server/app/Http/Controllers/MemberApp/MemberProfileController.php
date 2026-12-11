<?php

namespace App\Http\Controllers\MemberApp;

use App\Domain\MemberApp\MemberProfile;
use App\Domain\MemberApp\MemberPush;
use App\Models\MemberAccount;
use App\Models\MemberChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** A signed-in member's own details, family, change requests and phone notifications (part 11a). */
final class MemberProfileController
{
    public function show(MemberProfile $profile): JsonResponse
    {
        return response()->json($profile->view($this->me()));
    }

    public function ask(Request $request, MemberProfile $profile): JsonResponse
    {
        $data = $request->validate(['member_id' => 'required|uuid', 'details' => 'required|array']);
        $change = $profile->ask($this->me(), $data['member_id'], $data['details']);

        return response()->json(['id' => $change->id, 'status' => $change->status,
            'message' => 'Sent to the church office. Your details change once they approve it.'], 201);
    }

    public function withdraw(MemberProfile $profile, string $id): JsonResponse
    {
        $change = $profile->withdraw($this->me(), MemberChange::query()->where('church_id', $this->me()->church_id)->findOrFail($id));

        return response()->json(['id' => $change->id, 'status' => $change->status]);
    }

    public function pushKey(MemberPush $push): JsonResponse
    {
        return response()->json(['key' => $push->publicKey($this->me()->church_id)]);
    }

    public function subscribe(Request $request, MemberPush $push): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000', 'keys.p256dh' => 'required|string|max:200',
            'keys.auth' => 'required|string|max:100']);
        try {
            $push->subscribe($this->me(), $data['endpoint'], $data['keys']['p256dh'], $data['keys']['auth'], $request->userAgent());
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'This browser cannot show notifications.'], 422);
        }

        return response()->json(['subscribed' => true], 201);
    }

    public function unsubscribe(Request $request, MemberPush $push): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000']);
        $push->unsubscribe($this->me(), $data['endpoint']);

        return response()->json(['subscribed' => false]);
    }

    private function me(): MemberAccount
    {
        /** @var MemberAccount */
        return Auth::guard('member')->user();
    }
}
