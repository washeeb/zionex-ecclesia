<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A piece of a project's work, given to a member of staff, due on a day. Dropped rather than deleted. */
class ProjectTask extends Model
{
    use HasUuids;

    public const STATUSES = ['todo' => 'To do', 'doing' => 'Being done', 'done' => 'Done', 'dropped' => 'Dropped'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'todo', 'sort' => 0];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'done_at' => 'datetime', 'sort' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function finisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['todo', 'doing'], true);
    }
}
