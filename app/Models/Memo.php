<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasAuditedFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A memo from HR to every staff member. With `needs_stamp` on, each person has to stamp the
 * current `version`; any change to the wording or the documents raises the version, so older
 * stamps stay on file but no longer count. Without it, opening the memo is enough.
 *
 * Who a memo is for is written twice on purpose: isFor()/isDoneBy() for one memo against many
 * people (HR's tick boxes) and scopeWaitingFor() for one person against many memos (the menu
 * dot, which runs on every page). Change them together.
 *
 * @property ?Carbon $reminded_at
 */
class Memo extends Model implements HasAuditedFields
{
    use AuditsChanges, BelongsToTenant, SoftDeletes;

    /** Five files of 8 MB stay under the server's 50 MB limit for one request. */
    public const MAX_FILES = 5;

    protected $guarded = [];

    protected $attributes = ['needs_stamp' => false, 'version' => 1];

    protected function casts(): array
    {
        return ['needs_stamp' => 'boolean', 'version' => 'integer', 'reminded_at' => 'datetime'];
    }

    /** @return list<string> */
    public function audited(): array
    {
        return ['title', 'body', 'needs_stamp'];
    }

    /** @return BelongsTo<Employee, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /** @return HasMany<MemoAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(MemoAttachment::class)->orderBy('id');
    }

    /** @return HasMany<MemoRead, $this> */
    public function reads(): HasMany
    {
        return $this->hasMany(MemoRead::class);
    }

    /**
     * Everyone who can receive a memo: current staff with a login.
     *
     * @return Collection<int, Employee>
     */
    public static function roster(): Collection
    {
        return Employee::active()->whereNotNull('user_id')->orderBy('name')->get();
    }

    /**
     * @param  Collection<int, Employee>  $roster
     * @return Collection<int, Employee>
     */
    public function recipientsFrom(Collection $roster): Collection
    {
        return $roster->filter(fn (Employee $e): bool => $this->isFor($e))->values();
    }

    /**
     * Not the author, and not someone who joined after a plain announcement went out. Memos
     * that need a stamp are usually policies, so new joiners do owe those.
     */
    public function isFor(Employee $employee): bool
    {
        return $employee->id !== $this->employee_id
            && ($this->needs_stamp || $employee->created_at === null || $employee->created_at <= $this->created_at);
    }

    public function isDoneBy(Employee $employee): bool
    {
        return $this->doneRead($employee) !== null;
    }

    /** The row that settles this memo for a person, or null while they still owe it. */
    public function doneRead(Employee $employee): ?MemoRead
    {
        return $this->reads->first(fn (MemoRead $r): bool => $r->employee_id === $employee->id
            && (! $this->needs_stamp || ($r->stamped_at !== null && $r->version === $this->version)));
    }

    /**
     * Memos this person still has to open or stamp.
     *
     * @param  Builder<Memo>  $query
     * @return Builder<Memo>
     */
    public function scopeWaitingFor(Builder $query, Employee $employee): Builder
    {
        $mine = fn (Builder $r) => $r->where('employee_id', $employee->id);

        return $query
            ->where(fn (Builder $q) => $q->whereNull('memos.employee_id')->orWhere('memos.employee_id', '!=', $employee->id))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $stamp) => $stamp
                    ->where('needs_stamp', true)
                    ->whereDoesntHave('reads', fn (Builder $r) => $mine($r)
                        ->whereNotNull('stamped_at')
                        ->whereColumn('memo_reads.version', 'memos.version')))
                ->orWhere(fn (Builder $plain) => $plain
                    ->where('needs_stamp', false)
                    ->when($employee->created_at, fn (Builder $p) => $p->where('memos.created_at', '>=', $employee->created_at))
                    ->whereDoesntHave('reads', $mine)));
    }
}
