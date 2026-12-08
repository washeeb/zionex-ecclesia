<?php

namespace App\Http\Controllers\Api;

use App\Models\ChurchUnit;
use App\Models\User;
use App\Security\Authorizer;
use App\Security\Scope;
use Illuminate\Http\Request;

/** Small helpers the back-office API controllers share. */
trait Concerns
{
    protected function me(Request $request): User
    {
        return $request->user();
    }

    /** 403 unless the person holds the permission there (church-wide when no place is given). */
    protected function must(Request $request, string $permission, ChurchUnit|Scope|null $at = null): void
    {
        abort_unless(app(Authorizer::class)->allows($this->me($request), $permission, $at), 403, 'You may not do that here.');
    }

    /** A place of the person's own church, or 404. */
    protected function unit(Request $request, ?string $id): ChurchUnit
    {
        return ChurchUnit::query()->where('church_id', $this->me($request)->church_id)->findOrFail($id);
    }
}
