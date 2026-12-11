<?php

namespace App\Models;

use App\Domain\Numbers;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A building project or church programme at a place (and maybe one department there), led by a member of staff. */
class Project extends Model
{
    use HasUuids;

    public const KINDS = ['building' => 'Building or repairs', 'programme' => 'Programme', 'outreach' => 'Outreach or mission', 'other' => 'Other'];

    public const STATUSES = ['planned' => 'Planned', 'active' => 'Under way', 'on_hold' => 'On hold', 'done' => 'Done', 'cancelled' => 'Cancelled'];

    /** Still being worked on (or about to be). */
    public const OPEN = ['planned', 'active', 'on_hold'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'planned', 'kind' => 'other', 'give_online' => false];

    /** Its number from the church's counter (COP-PJ000001), taken inside the save's transaction. */
    protected static function booted(): void
    {
        static::creating(function (self $p) {
            $p->number ??= Numbers::next($p->church_id, 'project', 'PJ');
        });
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'finished_on' => 'date:Y-m-d', 'budget_minor' => 'integer', 'give_online' => 'boolean'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }

    public function updates(): HasMany
    {
        return $this->hasMany(ProjectUpdate::class);
    }

    /** @return array{done: int, total: int, percent: int|null} tasks done of those not dropped */
    public function progress(): array
    {
        $counts = $this->tasks()->where('status', '!=', 'dropped')->selectRaw("count(*) as total, count(*) filter (where status = 'done') as done")->first();
        $total = (int) $counts->total;

        return ['done' => (int) $counts->done, 'total' => $total, 'percent' => $total > 0 ? intdiv(100 * (int) $counts->done, $total) : null];
    }
}
