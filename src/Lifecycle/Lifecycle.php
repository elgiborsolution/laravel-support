<?php

namespace ElgiborSolution\Support\Lifecycle;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use LogicException;

/**
 * A status lifecycle for one model column: states and permissioned transitions. Returned by the model's
 * lifecycle() method (trait HasLifecycle), which calls apply() / start() / allowed().
 *
 *     Lifecycle::make('status', permissions: 'DataSales.Salesmen', initial: 'active')
 *         ->transition('Idle', from: ['active'], to: 'idle', reasonRequired: true)   // permission DataSales.Salesmen.Idle
 *
 * Every transition locks the row (SELECT ... FOR UPDATE), re-checks the current state, updates it, writes
 * `elgibor_lifecycle_history` and dispatches LifecycleTransitioned after commit.
 */
final class Lifecycle
{
    /** History/event action of start(); lowercase, so it never collides with a (StudlyCase) declared action. */
    public const START = 'start';

    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/';

    private const ACTION = '/^[A-Z][A-Za-z0-9]{0,63}\z/';

    private const STATE = '/^[A-Za-z0-9_.-]{1,64}\z/';

    private const SEGMENT = '[A-Za-z0-9_-]+';

    private static int $system = 0;

    /** @var array<string, Transition> */
    private array $transitions = [];

    private function __construct(
        public readonly string $field,
        private readonly ?string $permissions,
        private readonly ?string $initial,
        public readonly string $tenantAttribute,
    ) {}

    /**
     * @param  string  $field  the status column
     * @param  string|null  $permissions  'Module.Resource': a transition without its own permission uses 'Module.Resource.<Action>'
     * @param  string|null  $initial  the state start() sets
     * @param  string  $tenantAttribute  model attribute holding the tenant key (history + actor tenant check)
     *
     * @throws InvalidArgumentException
     */
    public static function make(string $field, ?string $permissions = null, ?string $initial = null, string $tenantAttribute = 'tenant_id'): self
    {
        self::check($field, self::NAME, 'field');
        self::check($tenantAttribute, self::NAME, 'tenant attribute');
        if ($permissions !== null) {
            self::check($permissions, '/^'.self::SEGMENT.'\.'.self::SEGMENT.'\z/', 'permission prefix (Module.Resource)');
        }
        if ($initial !== null) {
            self::check($initial, self::STATE, 'state');
        }

        return new self($field, $permissions, $initial, $tenantAttribute);
    }

    /**
     * The module spec's `lifecycle:` block: {field, initial?, tenant_attribute?, transitions: [{action, from, to,
     * permission?, reason_required?}]}. Unknown keys throw.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $config, ?string $permissions = null): self
    {
        self::keys($config, ['field', 'initial', 'tenant_attribute', 'transitions'], 'lifecycle');
        $lifecycle = self::make(self::string($config['field'] ?? null, 'field'), $permissions,
            isset($config['initial']) ? self::string($config['initial'], 'initial') : null,
            isset($config['tenant_attribute']) ? self::string($config['tenant_attribute'], 'tenant_attribute') : 'tenant_id');
        $transitions = $config['transitions'] ?? null;
        if (! is_array($transitions)) {
            throw new InvalidArgumentException('Lifecycle transitions must be a list.');
        }
        foreach ($transitions as $t) {
            if (! is_array($t)) {
                throw new InvalidArgumentException('Lifecycle transition must be a map.');
            }
            self::keys($t, ['action', 'from', 'to', 'permission', 'reason_required'], 'lifecycle transition');
            $from = $t['from'] ?? null;
            $lifecycle->transition(
                self::string($t['action'] ?? null, 'action'),
                is_array($from) ? array_map(fn ($s) => self::string($s, 'from'), array_values($from)) : self::string($from, 'from'),
                self::string($t['to'] ?? null, 'to'),
                isset($t['permission']) ? self::string($t['permission'], 'permission') : null,
                (bool) ($t['reason_required'] ?? false),
            );
        }

        return $lifecycle;
    }

    /**
     * Declare a transition. $permission defaults to '<permissions prefix>.<action>'; one of them is required.
     *
     * @param  string|list<string>  $from
     *
     * @throws InvalidArgumentException
     */
    public function transition(string $action, string|array $from, string $to, ?string $permission = null, bool $reasonRequired = false): self
    {
        self::check($action, self::ACTION, 'action (StudlyCase)');
        if (isset($this->transitions[$action])) {
            throw new InvalidArgumentException("Lifecycle action [$action] is declared twice.");
        }
        $from = is_array($from) ? array_values(array_unique($from)) : [$from];
        if ($from === []) {
            throw new InvalidArgumentException("Lifecycle action [$action] needs at least one from state.");
        }
        foreach ([...$from, $to] as $state) {
            self::check($state, self::STATE, 'state');
        }
        $permission ??= $this->permissions === null ? null : $this->permissions.'.'.$action;
        if ($permission === null) {
            throw new InvalidArgumentException("Lifecycle action [$action] needs a permission (or pass permissions: 'Module.Resource').");
        }
        self::check($permission, '/^'.self::SEGMENT.'\.'.self::SEGMENT.'\.'.self::SEGMENT.'\z/', 'permission (Module.Resource.Action)');

        $this->transitions[$action] = new Transition($action, $from, $to, $permission, $reasonRequired);

        return $this;
    }

    /** @return array<string, Transition> by action, in declaration order */
    public function transitions(): array
    {
        return $this->transitions;
    }

    public function find(string $action): ?Transition
    {
        return $this->transitions[$action] ?? null;
    }

    public function initialState(): ?string
    {
        return $this->initial;
    }

    /** @return list<string> every state: initial, then in order of first appearance */
    public function states(): array
    {
        $states = $this->initial === null ? [] : [$this->initial];
        foreach ($this->transitions as $t) {
            array_push($states, ...$t->from, ...[$t->to]);
        }

        return array_values(array_unique($states));
    }

    /**
     * Run $callback as the system: transitions inside it may pass a null actor (queued jobs, schedules, listeners).
     * A non-null actor is still authorized. Nested calls stack; always restored.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function asSystem(Closure $callback): mixed
    {
        self::$system++;
        try {
            return $callback();
        } finally {
            self::$system--;
        }
    }

    public static function inSystemContext(): bool
    {
        return self::$system > 0;
    }

    /**
     * Perform $action on $model. Order: action exists (422), actor authorized (403), reason (422), then inside a
     * transaction: lock the row, current state allowed (422), update, history, event after commit.
     *
     * @throws LifecycleException
     * @throws LogicException null actor outside asSystem(), unsaved model
     */
    public function apply(Model $model, string $action, ?string $reason = null, ?Authenticatable $actor = null): void
    {
        $transition = $this->transitions[$action] ?? throw LifecycleException::notAllowed('This lifecycle action does not exist.');
        $this->authorize($model, $actor, $transition->permission);
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        if ($transition->reasonRequired && $reason === null) {
            throw LifecycleException::reasonRequired();
        }

        $this->write($model, $action, $reason, $actor, $transition->permission, fn (?string $current) => $transition->allowsFrom($current)
            ? $transition->to
            : throw LifecycleException::notAllowed("Action [$action] is not allowed from state [".($current ?? 'none').'].'));
    }

    /**
     * Enter the initial state from null or any state outside this lifecycle (e.g. after approval). Checks no
     * permission: call it from trusted code (the approval listener), not straight from a request.
     *
     * @throws LifecycleException already in a lifecycle state (422 LIFECYCLE_TRANSITION_NOT_ALLOWED)
     * @throws LogicException no initial state, null actor outside asSystem(), unsaved model
     */
    public function start(Model $model, ?Authenticatable $actor = null): void
    {
        $initial = $this->initial ?? throw new LogicException('This lifecycle has no initial state.');
        $this->authorize($model, $actor, null);
        $states = $this->states();

        $this->write($model, self::START, null, $actor, null, fn (?string $current) => $current === null || ! in_array($current, $states, true)
            ? $initial
            : throw LifecycleException::notAllowed("The lifecycle has already started (state [$current])."));
    }

    /**
     * The transitions $user may perform now: allowed from the model's in-memory state, permission and tenant
     * granted. No queries of its own (the gate may query).
     *
     * @return list<Transition>
     */
    public function allowed(Model $model, ?Authenticatable $user): array
    {
        if ($user === null || ! $this->tenantAllows($model, $user)) {
            return [];
        }
        $state = self::raw($model->getAttributes()[$this->field] ?? null);

        return array_values(array_filter($this->transitions, fn (Transition $t) => $t->allowsFrom($state)
            && $user instanceof Authorizable && $user->can($t->permission, $model)));
    }

    private function authorize(Model $model, ?Authenticatable $actor, ?string $permission): void
    {
        if ($actor === null) {
            if (! self::inSystemContext()) {
                throw new LogicException('Lifecycle transitions need an actor; run system work (jobs, listeners) inside Lifecycle::asSystem().');
            }

            return;
        }
        if (($permission !== null && ! ($actor instanceof Authorizable && $actor->can($permission, $model))) || ! $this->tenantAllows($model, $actor)) {
            throw LifecycleException::forbidden();
        }
    }

    /** An actor may only act on rows of a tenant it may access (TenantResolver::allows: gate, else own tenant). */
    private function tenantAllows(Model $model, Authenticatable $actor): bool
    {
        $tenant = self::raw($model->getAttributes()[$this->tenantAttribute] ?? null);

        return $tenant === null || $tenant === '' || app(TenantResolver::class)->allows($actor, $tenant);
    }

    /** @param Closure(?string): string $next the new state for the locked current state, or throw */
    private function write(Model $model, string $action, ?string $reason, ?Authenticatable $actor, ?string $permission, Closure $next): void
    {
        if (! $model->exists) {
            throw new LogicException('Lifecycle transitions need a saved model.');
        }
        $db = $model->getConnection();
        $field = $this->field;

        [$from, $to, $locked, $tenant, $historyId] = $db->transaction(function () use ($db, $model, $field, $action, $reason, $actor, $permission, $next) {
            // Other global scopes (e.g. an app tenant scope) are dropped: the tenant is checked below. Trashed rows stay out.
            $query = $model->newQueryWithoutScopes()->whereKey($model->getKey());
            if (method_exists($model, 'getQualifiedDeletedAtColumn')) {
                $query->whereNull($model->getQualifiedDeletedAtColumn());
            }
            $locked = $query->lockForUpdate()->first();
            if (! $locked instanceof Model) {
                throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
            }
            // Authorize again against the locked row (the caller's instance may be stale or altered), before the state.
            $this->authorize($locked, $actor, $permission);
            $from = self::raw($locked->getRawOriginal($field));
            $to = $next($from);
            $locked->forceFill([$field => $to])->save();

            $tenant = self::raw($locked->getAttributes()[$this->tenantAttribute] ?? null) ?? app(TenantResolver::class)->current() ?? '';
            $historyId = (int) $db->table(LifecycleHistory::TABLE)->insertGetId([
                'tenant' => $tenant,
                'subject_type' => $model->getMorphClass(),
                'subject_id' => (string) $model->getKey(),
                'field' => $field,
                'action' => $action,
                'from_state' => $from,
                'to_state' => $to,
                'reason' => $reason,
                'actor_type' => $actor === null ? null : ($actor instanceof Model ? $actor->getMorphClass() : $actor::class),
                'actor_id' => $actor === null ? null : self::raw($actor->getAuthIdentifier()),
                'created_at' => now(),
            ]);

            return [$from, $to, $locked, $tenant, $historyId];
        }, 3);

        // The caller's instance now matches the row (only the status and updated_at are touched).
        $synced = array_intersect_key($locked->getAttributes(), array_flip([$field, $model->getUpdatedAtColumn() ?? $field]));
        $model->setRawAttributes(array_replace($model->getAttributes(), $synced));
        $model->syncOriginalAttributes(array_keys($synced));

        event(new LifecycleTransitioned($model, $field, $action, $from, $to, $reason, $actor, $tenant, $historyId));
    }

    private static function raw(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof \BackedEnum => (string) $value->value,
            is_scalar($value) => (string) $value,
            default => throw new LogicException('Lifecycle values must be scalars.'),
        };
    }

    private static function check(string $value, string $pattern, string $what): void
    {
        if (! preg_match($pattern, $value)) {
            throw new InvalidArgumentException("Invalid lifecycle $what [$value].");
        }
    }

    private static function string(mixed $value, string $what): string
    {
        return is_string($value) ? $value : throw new InvalidArgumentException("Lifecycle $what must be a string.");
    }

    /**
     * @param  array<mixed>  $config
     * @param  list<string>  $allowed
     */
    private static function keys(array $config, array $allowed, string $what): void
    {
        if ($unknown = array_diff(array_keys($config), $allowed)) {
            throw new InvalidArgumentException("Unknown $what key(s): ".implode(', ', $unknown).'.');
        }
    }
}
