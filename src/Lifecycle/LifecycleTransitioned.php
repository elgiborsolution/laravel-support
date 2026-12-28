<?php

namespace ElgiborSolution\Support\Lifecycle;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;

/**
 * A lifecycle transition (or start(), action Lifecycle::START) was committed. Dispatched after the outermost
 * transaction commits; never on rollback. $actor is null for system transitions (Lifecycle::asSystem()).
 */
class LifecycleTransitioned implements ShouldDispatchAfterCommit
{
    use SerializesModels;

    public function __construct(
        public Model $subject,
        public string $field,
        public string $action,
        public ?string $from,
        public string $to,
        public ?string $reason,
        public ?Authenticatable $actor,
        public string $tenant,
        public int $historyId,
    ) {}
}
