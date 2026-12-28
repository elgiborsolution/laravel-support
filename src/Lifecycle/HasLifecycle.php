<?php

namespace ElgiborSolution\Support\Lifecycle;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A status lifecycle on an Eloquent model. Implement lifecycle():
 *
 *     public function lifecycle(): Lifecycle
 *     {
 *         return Lifecycle::make('status', permissions: 'DataSales.Salesmen', initial: 'active')
 *             ->transition('Idle', from: ['active'], to: 'idle', reasonRequired: true);
 *     }
 *
 *     $salesman->transition('Idle', reason: 'Cuti', actor: $request->user());
 *     Lifecycle::asSystem(fn () => $salesman->startLifecycle());   // e.g. in the approval listener
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait HasLifecycle
{
    abstract public function lifecycle(): Lifecycle;

    /**
     * Perform a declared action (row lock, history, LifecycleTransitioned after commit). $actor null only inside
     * Lifecycle::asSystem().
     *
     * @throws LifecycleException 403 LIFECYCLE_FORBIDDEN, 422 LIFECYCLE_TRANSITION_NOT_ALLOWED / LIFECYCLE_REASON_REQUIRED
     */
    public function transition(string $action, ?string $reason = null, ?Authenticatable $actor = null): static
    {
        $this->lifecycle()->apply($this, $action, $reason, $actor);

        return $this;
    }

    /** Enter the initial state (from null or a state outside the lifecycle). No permission check: trusted code only. */
    public function startLifecycle(?Authenticatable $actor = null): static
    {
        $this->lifecycle()->start($this, $actor);

        return $this;
    }

    /** @return list<string> the actions $user may perform now (in-memory state, permission, tenant) */
    public function allowedTransitions(?Authenticatable $user): array
    {
        return array_map(fn (Transition $t) => $t->action, $this->lifecycle()->allowed($this, $user));
    }

    public function canTransition(string $action, ?Authenticatable $user): bool
    {
        return in_array($action, $this->allowedTransitions($user), true);
    }

    /** @return Builder<LifecycleHistory> this record's history, oldest first */
    public function lifecycleHistory(): Builder
    {
        return LifecycleHistory::on($this->getConnectionName())
            ->where('subject_type', $this->getMorphClass())
            ->where('subject_id', (string) $this->getKey())
            ->orderBy('id');
    }

    /**
     * Rows whose state allows $action (e.g. a bulk "Resign" list). Unknown action: no rows.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWhereTransitionAllowed(Builder $query, string $action): void
    {
        $query->whereIn($this->qualifyColumn($this->lifecycle()->field), $this->lifecycle()->find($action)->from ?? []);
    }
}
