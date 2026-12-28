<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Contracts\ApiException;
use ElgiborSolution\Support\Lifecycle\Lifecycle;
use ElgiborSolution\Support\Lifecycle\LifecycleException;
use ElgiborSolution\Support\Lifecycle\LifecycleHistory;
use ElgiborSolution\Support\Lifecycle\LifecycleTransitioned;
use ElgiborSolution\Support\Lifecycle\Transition;
use ElgiborSolution\Support\Tests\Fixtures\LifecycleItem;
use ElgiborSolution\Support\Tests\Fixtures\LifecycleUser;
use ElgiborSolution\Support\Tests\Fixtures\SoftLifecycleItem;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Runs on sqlite by default and on MySQL / PostgreSQL / MariaDB with SUPPORT_TEST_DATABASE. */
class LifecycleTest extends TestCase
{
    use DatabaseMigrations; // no wrapping transaction: after-commit events must really fire

    private const ALL = ['DataSales.Salesmen.Idle', 'DataSales.Salesmen.Activate', 'DataSales.Salesmen.Resign'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('lc_items', function ($table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->string('status', 32)->nullable();
            $table->string('name')->default('');
            $table->timestamps();
            $table->softDeletes();
        });
        // Like laravel-auth: a permission is an ability the user holds.
        Gate::before(fn ($user, string $ability) => $user instanceof LifecycleUser && in_array($ability, $user->permissions, true) ? true : null);
    }

    private function item(?string $status = 'active', string $tenant = 't1'): LifecycleItem
    {
        return LifecycleItem::create(['status' => $status, 'tenant_id' => $tenant]);
    }

    private function user(array $permissions = self::ALL, ?string $tenant = 't1'): LifecycleUser
    {
        return LifecycleUser::holding($permissions, $tenant);
    }

    private function assertLifecycleError(int $status, string $code, \Closure $callback): void
    {
        try {
            $callback();
            $this->fail("Expected $code");
        } catch (LifecycleException $e) {
            $this->assertInstanceOf(ApiException::class, $e);
            $this->assertSame($status, $e->status());
            $this->assertSame($status, $e->getStatusCode());
            $this->assertSame($code, $e->errorCode());
        }
    }

    // ---- definition -------------------------------------------------------------------------------------------

    public function test_the_spec_block_maps_onto_from_array_and_equals_the_fluent_definition(): void
    {
        $spec = [
            'field' => 'status',
            'initial' => 'active',
            'transitions' => [
                ['action' => 'Idle', 'from' => ['active'], 'to' => 'idle', 'reason_required' => true],
                ['action' => 'Activate', 'from' => ['idle'], 'to' => 'active'],
                ['action' => 'Resign', 'from' => ['active', 'idle'], 'to' => 'resigned', 'reason_required' => true],
            ],
        ];

        $lifecycle = Lifecycle::fromArray($spec, permissions: 'DataSales.Salesmen');

        $this->assertEquals((new LifecycleItem)->lifecycle(), $lifecycle);
        $this->assertSame('status', $lifecycle->field);
        $this->assertSame('active', $lifecycle->initialState());
        $this->assertSame(['active', 'idle', 'resigned'], $lifecycle->states());
        $this->assertSame(['Idle', 'Activate', 'Resign'], array_keys($lifecycle->transitions()));
        $resign = $lifecycle->find('Resign');
        $this->assertInstanceOf(Transition::class, $resign);
        $this->assertSame(['active', 'idle'], $resign->from);
        $this->assertSame('resigned', $resign->to);
        $this->assertSame('DataSales.Salesmen.Resign', $resign->permission);
        $this->assertTrue($resign->reasonRequired);
        $this->assertFalse($lifecycle->find('Activate')->reasonRequired);
        $this->assertNull($lifecycle->find('Nope'));
    }

    public function test_an_explicit_permission_wins_over_the_prefix_and_from_may_be_a_string(): void
    {
        $lifecycle = Lifecycle::make('status', permissions: 'DataSales.Salesmen')
            ->transition('Close', from: 'open', to: 'closed', permission: 'Other.Things.Close');
        $this->assertSame('Other.Things.Close', $lifecycle->find('Close')->permission);
        $this->assertSame(['open'], $lifecycle->find('Close')->from);

        $this->assertSame('Other.Things.Open', Lifecycle::fromArray(['field' => 'status', 'transitions' => [
            ['action' => 'Open', 'from' => 'closed', 'to' => 'open', 'permission' => 'Other.Things.Open'],
        ]])->find('Open')->permission);
    }

    public static function invalidDefinitions(): array
    {
        return [
            'no permission' => [fn () => Lifecycle::make('status')->transition('Idle', from: 'active', to: 'idle')],
            '2-segment permission' => [fn () => Lifecycle::make('status')->transition('Idle', from: 'active', to: 'idle', permission: 'Sales.Idle')],
            'bad prefix' => [fn () => Lifecycle::make('status', permissions: 'DataSales')],
            'duplicate action' => [fn () => Lifecycle::make('status', permissions: 'A.B')->transition('Idle', 'active', 'idle')->transition('Idle', 'x', 'y')],
            'lowercase action' => [fn () => Lifecycle::make('status', permissions: 'A.B')->transition('idle', 'active', 'idle')],
            'empty from' => [fn () => Lifecycle::make('status', permissions: 'A.B')->transition('Idle', [], 'idle')],
            'bad state' => [fn () => Lifecycle::make('status', permissions: 'A.B')->transition('Idle', 'active', 'i dle')],
            'bad field' => [fn () => Lifecycle::make('status; drop', permissions: 'A.B')],
            'bad initial' => [fn () => Lifecycle::make('status', permissions: 'A.B', initial: '')],
            'unknown array key' => [fn () => Lifecycle::fromArray(['field' => 'status', 'transitions' => [], 'intial' => 'x'])],
            'unknown transition key' => [fn () => Lifecycle::fromArray(['field' => 'status', 'transitions' => [['action' => 'A', 'from' => 'a', 'to' => 'b', 'permision' => 'A.B.C']]], 'A.B')],
        ];
    }

    #[DataProvider('invalidDefinitions')]
    public function test_invalid_definitions_throw(\Closure $define): void
    {
        $this->expectException(InvalidArgumentException::class);
        $define();
    }

    // ---- transition --------------------------------------------------------------------------------------------

    public function test_transition_updates_the_row_writes_history_and_fires_the_event_after_commit(): void
    {
        $item = $this->item();
        $events = [];
        Event::listen(LifecycleTransitioned::class, function (LifecycleTransitioned $e) use (&$events) {
            $events[] = $e;
        });

        DB::transaction(function () use ($item, &$events) {
            $this->assertSame($item, $item->transition('Idle', reason: '  Cuti panjang ', actor: $this->user()));
            $this->assertSame([], $events, 'dispatched before commit');
        });

        $this->assertSame('idle', $item->status);
        $this->assertFalse($item->isDirty());
        $this->assertSame('idle', $item->fresh()->status);

        $history = $item->lifecycleHistory()->get();
        $this->assertCount(1, $history);
        $row = $history->first();
        $this->assertInstanceOf(LifecycleHistory::class, $row);
        $this->assertSame($item->getMorphClass(), $row->subject_type);
        $this->assertSame((string) $item->getKey(), $row->subject_id);
        $this->assertSame('status', $row->field);
        $this->assertSame('Idle', $row->action);
        $this->assertSame('active', $row->from_state);
        $this->assertSame('idle', $row->to_state);
        $this->assertSame('Cuti panjang', $row->reason);
        $this->assertSame((new LifecycleUser)->getMorphClass(), $row->actor_type);
        $this->assertSame('7', $row->actor_id);
        $this->assertSame('t1', $row->tenant);
        $this->assertNotNull($row->created_at);

        $this->assertCount(1, $events);
        $e = $events[0];
        $this->assertSame($item, $e->subject);
        $this->assertSame(['status', 'Idle', 'active', 'idle', 'Cuti panjang', 't1', $row->id], [$e->field, $e->action, $e->from, $e->to, $e->reason, $e->tenant, $e->historyId]);
        $this->assertSame(7, $e->actor->getAuthIdentifier());
    }

    public function test_a_rolled_back_outer_transaction_leaves_no_change_no_history_and_no_event(): void
    {
        $item = $this->item();
        Event::fake([LifecycleTransitioned::class]);
        $fired = false;
        Event::listen(LifecycleTransitioned::class, function () use (&$fired) {
            $fired = true;
        });

        try {
            DB::transaction(function () use ($item) {
                $item->transition('Idle', reason: 'x', actor: $this->user());
                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('active', $item->fresh()->status);
        $this->assertSame(0, LifecycleHistory::count());
        Event::assertNotDispatched(LifecycleTransitioned::class);
    }

    public function test_the_full_cycle_and_history_order(): void
    {
        $item = $this->item();
        $user = $this->user();
        $item->transition('Idle', 'a', $user)->transition('Activate', actor: $user)->transition('Resign', 'b', $user);

        $this->assertSame('resigned', $item->fresh()->status);
        $this->assertSame([['active', 'idle'], ['idle', 'active'], ['active', 'resigned']],
            $item->lifecycleHistory()->get()->map(fn ($h) => [$h->from_state, $h->to_state])->all());
        $this->assertSame(0, $this->item()->lifecycleHistory()->count(), 'history is per subject');
    }

    public function test_without_the_permission_it_is_403_and_nothing_changes(): void
    {
        $item = $this->item();

        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => $item->transition('Idle', 'x', $this->user(['DataSales.Salesmen.Activate'])));
        $this->assertSame('active', $item->fresh()->status);
        $this->assertSame(0, LifecycleHistory::count());
    }

    public function test_an_actor_of_another_tenant_is_403_even_with_the_permission(): void
    {
        $item = $this->item(tenant: 't1');

        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => $item->transition('Idle', 'x', $this->user(tenant: 't2')));
        $this->assertSame('active', $item->fresh()->status);

        // The tenant gate decides when defined (e.g. a central admin).
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $user->tenant_id === 'central' || $user->tenant_id === $tenant);
        $item->transition('Idle', 'x', $this->user(tenant: 'central'));
        $this->assertSame('idle', $item->fresh()->status);
    }

    public function test_authorization_uses_the_locked_row_not_the_in_memory_tenant(): void
    {
        $item = $this->item(tenant: 't2');
        $item->tenant_id = 't1'; // altered in memory (or stale): the t1 actor passes the early check only

        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => $item->transition('Idle', 'x', $this->user(tenant: 't1')));
        $this->assertSame('active', $item->fresh()->status);
        $this->assertSame(0, LifecycleHistory::count());

        // Still 403 (not 422) when the locked row's state would refuse the action too.
        $resigned = $this->item('resigned', 't2');
        $resigned->tenant_id = 't1';
        $resigned->status = 'idle';
        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => $resigned->transition('Activate', actor: $this->user(tenant: 't1')));
    }

    public function test_soft_deleted_rows_cannot_be_transitioned(): void
    {
        $item = SoftLifecycleItem::create(['status' => 'active', 'tenant_id' => 't1']);
        $item->delete();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $item->transition('Idle', 'x', $this->user());
    }

    public function test_a_from_state_not_listed_is_422_not_allowed(): void
    {
        $item = $this->item('resigned');

        $this->assertLifecycleError(422, 'LIFECYCLE_TRANSITION_NOT_ALLOWED', fn () => $item->transition('Activate', actor: $this->user()));
        $this->assertLifecycleError(422, 'LIFECYCLE_TRANSITION_NOT_ALLOWED', fn () => $this->item(null)->transition('Activate', actor: $this->user()));
        $this->assertSame(0, LifecycleHistory::count());
    }

    public function test_an_unknown_action_is_422_not_allowed(): void
    {
        $this->assertLifecycleError(422, 'LIFECYCLE_TRANSITION_NOT_ALLOWED', fn () => $this->item()->transition('Delete', actor: $this->user()));
    }

    public function test_a_required_reason_is_422_when_missing_or_blank(): void
    {
        $item = $this->item();

        $this->assertLifecycleError(422, 'LIFECYCLE_REASON_REQUIRED', fn () => $item->transition('Idle', actor: $this->user()));
        $this->assertLifecycleError(422, 'LIFECYCLE_REASON_REQUIRED', fn () => $item->transition('Idle', reason: " \n ", actor: $this->user()));
        $this->assertSame('active', $item->fresh()->status);

        $item->transition('Idle', reason: 'ok', actor: $this->user())->transition('Activate', reason: '  ', actor: $this->user());
        $this->assertNull($item->lifecycleHistory()->get()->last()->reason); // optional blank reason stored as null
    }

    public function test_authorization_is_checked_before_the_state_so_state_is_not_revealed(): void
    {
        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => $this->item('resigned')->transition('Activate', actor: $this->user([])));
    }

    public function test_a_stale_model_is_rechecked_against_the_locked_row(): void
    {
        $item = $this->item();
        $stale = LifecycleItem::find($item->id);
        $item->transition('Resign', 'gone', $this->user());

        $this->assertSame('active', $stale->status); // in memory
        $this->assertLifecycleError(422, 'LIFECYCLE_TRANSITION_NOT_ALLOWED', fn () => $stale->transition('Idle', 'x', $this->user()));
        $this->assertSame('resigned', $item->fresh()->status);
        $this->assertSame(1, LifecycleHistory::count());
    }

    public function test_unsaved_models_are_refused(): void
    {
        $this->expectException(LogicException::class);
        (new LifecycleItem(['status' => 'active']))->transition('Activate', actor: $this->user());
    }

    // ---- system context ----------------------------------------------------------------------------------------

    public function test_a_null_actor_is_refused_outside_the_system_context(): void
    {
        $item = $this->item();

        try {
            $item->transition('Idle', reason: 'x');
            $this->fail('null actor accepted');
        } catch (LogicException $e) {
            $this->assertStringContainsString('asSystem', $e->getMessage());
        }
        $this->assertSame('active', $item->fresh()->status);
    }

    public function test_as_system_allows_a_null_actor_records_it_and_always_restores(): void
    {
        $item = $this->item();

        $this->assertFalse(Lifecycle::inSystemContext());
        $result = Lifecycle::asSystem(function () use ($item) {
            $this->assertTrue(Lifecycle::inSystemContext());
            $item->transition('Idle', reason: 'scheduled');

            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertFalse(Lifecycle::inSystemContext());

        $row = $item->lifecycleHistory()->first();
        $this->assertNull($row->actor_type);
        $this->assertNull($row->actor_id);

        try {
            Lifecycle::asSystem(fn () => throw new RuntimeException('job failed'));
        } catch (RuntimeException) {
        }
        $this->assertFalse(Lifecycle::inSystemContext());
    }

    public function test_an_actor_given_inside_as_system_is_still_authorized(): void
    {
        $item = $this->item();

        $this->assertLifecycleError(403, 'LIFECYCLE_FORBIDDEN', fn () => Lifecycle::asSystem(fn () => $item->transition('Idle', 'x', $this->user([]))));
    }

    // ---- start -------------------------------------------------------------------------------------------------

    public function test_start_moves_a_new_or_pending_subject_to_the_initial_state_once(): void
    {
        $item = $this->item(null);
        Event::fake([LifecycleTransitioned::class]);

        Lifecycle::asSystem(fn () => $item->startLifecycle());

        $this->assertSame('active', $item->fresh()->status);
        $row = $item->lifecycleHistory()->first();
        $this->assertSame([Lifecycle::START, null, 'active'], [$row->action, $row->from_state, $row->to_state]);
        Event::assertDispatched(LifecycleTransitioned::class, fn ($e) => $e->action === Lifecycle::START && $e->to === 'active');

        $pending = $this->item('pending_approval');
        $pending->startLifecycle($this->user([])); // no permission needed: called from trusted code (approval listener)
        $this->assertSame('active', $pending->fresh()->status);

        $this->assertLifecycleError(422, 'LIFECYCLE_TRANSITION_NOT_ALLOWED', fn () => $item->startLifecycle($this->user()));
        $this->expectException(LogicException::class);
        $this->item(null)->startLifecycle();
    }

    public function test_start_needs_an_initial_state(): void
    {
        $this->expectException(LogicException::class);
        Lifecycle::make('status', permissions: 'A.B')->transition('Go', 'a', 'b')->start($this->item(null), $this->user());
    }

    // ---- query helpers -----------------------------------------------------------------------------------------

    public function test_allowed_transitions_for_a_user_follow_state_permission_and_tenant_without_queries(): void
    {
        $active = $this->item('active');
        $idle = $this->item('idle');
        $resigned = $this->item('resigned');

        DB::enableQueryLog();
        $this->assertSame(['Idle', 'Resign'], $active->allowedTransitions($this->user()));
        $this->assertSame(['Activate', 'Resign'], $idle->allowedTransitions($this->user()));
        $this->assertSame([], $resigned->allowedTransitions($this->user()));
        $this->assertSame(['Resign'], $active->allowedTransitions($this->user(['DataSales.Salesmen.Resign'])));
        $this->assertSame([], $active->allowedTransitions(null));
        $this->assertSame([], $active->allowedTransitions($this->user(tenant: 't2')));
        $this->assertTrue($active->canTransition('Idle', $this->user()));
        $this->assertFalse($active->canTransition('Activate', $this->user()));
        $this->assertFalse($active->canTransition('Nope', $this->user()));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_where_transition_allowed_scope(): void
    {
        $active = $this->item('active');
        $idle = $this->item('idle');
        $this->item('resigned');

        $this->assertSame([$active->id, $idle->id], LifecycleItem::query()->whereTransitionAllowed('Resign')->orderBy('id')->pluck('id')->all());
        $this->assertSame([$idle->id], LifecycleItem::query()->whereTransitionAllowed('Activate')->pluck('id')->all());
        $this->assertSame([], LifecycleItem::query()->whereTransitionAllowed('Nope')->pluck('id')->all());
    }

    public function test_a_transition_takes_a_fixed_small_number_of_queries(): void
    {
        $item = $this->item();
        $user = $this->user();

        DB::enableQueryLog();
        $item->transition('Idle', 'x', $user);
        $queries = array_column(DB::getQueryLog(), 'query');

        // lock-read, update, history insert (begin/commit are not logged).
        $this->assertCount(3, $queries, implode("\n", $queries));
    }
}
