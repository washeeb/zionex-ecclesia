<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use ZionEX\Platform\Audit\AuditVerifier;

/** The audit trail (church-wide audit.view): newest first, with filters, and a check that nothing was altered. */
final class AuditController
{
    use Concerns;

    public function index(Request $request): JsonResponse
    {
        $this->must($request, 'audit.view');
        $f = $request->validate(['action' => 'nullable|string|max:100', 'actor_id' => 'nullable|uuid', 'subject_id' => 'nullable|uuid',
            'from' => 'nullable|date', 'to' => 'nullable|date', 'before_seq' => 'nullable|integer|min:1']);
        $rows = DB::table('audit_events')->where('tenant_id', $this->me($request)->church_id)
            ->when($f['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', str_replace(['%', '_'], ['\%', '\_'], $v).'%'))
            ->when($f['actor_id'] ?? null, fn ($q, $v) => $q->where('actor_id', $v))
            ->when($f['subject_id'] ?? null, fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('occurred_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('occurred_at', '<', date('Y-m-d', strtotime($v.' +1 day'))))
            ->when($f['before_seq'] ?? null, fn ($q, $v) => $q->where('seq', '<', $v))
            ->orderByDesc('seq')->limit(51)
            ->get(['seq', 'actor_id', 'actor_name', 'source', 'action', 'subject_type', 'subject_id', 'changes', 'reason', 'ip', 'occurred_at']);

        return response()->json([
            'events' => $rows->take(50)->map(fn ($r) => ['changes' => json_decode($r->changes, true)] + (array) $r)->values(),
            'next_before_seq' => $rows->count() > 50 ? $rows[49]->seq : null,
        ]);
    }

    public function verify(Request $request, AuditVerifier $verifier): JsonResponse
    {
        $this->must($request, 'audit.view');

        return response()->json($verifier->verify($this->me($request)->church_id));
    }
}
