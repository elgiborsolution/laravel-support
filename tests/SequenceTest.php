<?php

namespace ElgiborSolution\Support\Tests;

use Carbon\CarbonImmutable;
use ElgiborSolution\Support\Exceptions\SequenceOutsideTransactionException;
use ElgiborSolution\Support\Numbering\Sequence;
use ElgiborSolution\Support\Numbering\SequenceGenerator;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ElgiborSolution\Support\Testing\SequenceFake;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Runs on sqlite by default and on MySQL / PostgreSQL with SUPPORT_TEST_DATABASE (CI concurrency job). */
class SequenceTest extends TestCase
{
    use DatabaseMigrations; // no wrapping transaction: next() must see the caller's own

    private const FORMAT = 'INV/{YEAR}/{MONTH}/{SEQ:4}';

    private function date(string $date = '2026-12-27'): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    /** next() in its own committed transaction, like a document posting. */
    private function issue(string $format = self::FORMAT, ?string $tenant = null, ?CarbonImmutable $date = null, array $tokens = []): string
    {
        return DB::transaction(fn () => Sequence::next($format, $tenant, $date ?? $this->date(), $tokens));
    }

    public function test_formats_tokens_and_counts_up_from_one(): void
    {
        $this->assertSame('INV/2026/12/0001', $this->issue());
        $this->assertSame('INV/2026/12/0002', $this->issue());
        $this->assertSame('SO-26-12-27-0001', $this->issue('SO-{YY}-{MONTH}-{DAY}-{SEQ}'));
        $this->assertSame('PO/JKT.01/1', $this->issue('PO/{BRANCH}/{SEQ:1}', tokens: ['BRANCH' => 'JKT.01']));
        $this->assertSame('PO/JKT.01/2', $this->issue('PO/{BRANCH}/{SEQ:1}', tokens: ['BRANCH' => 'JKT.01']));
        $this->assertSame('PO/SBY/1', $this->issue('PO/{BRANCH}/{SEQ:1}', tokens: ['BRANCH' => 'SBY'])); // own counter
    }

    public function test_the_counter_key_resets_by_the_date_tokens_in_the_format(): void
    {
        $this->assertSame('INV/2026/12/0001', $this->issue());
        $this->assertSame('INV/2027/01/0001', $this->issue(date: $this->date('2027-01-02')));   // monthly resets
        $this->assertSame('Y/2026/0001', $this->issue('Y/{YEAR}/{SEQ}', date: $this->date('2026-01-31')));
        $this->assertSame('Y/2026/0002', $this->issue('Y/{YEAR}/{SEQ}', date: $this->date('2026-12-31'))); // yearly does not
        $this->assertSame('Y/2027/0001', $this->issue('Y/{YEAR}/{SEQ}', date: $this->date('2027-01-01')));
    }

    public function test_grows_past_the_padding_instead_of_wrapping(): void
    {
        Sequence::seed(self::FORMAT, 9999, date: $this->date());

        $this->assertSame('INV/2026/12/10000', $this->issue());
    }

    public function test_next_requires_a_transaction_and_a_rollback_releases_the_number(): void
    {
        try {
            Sequence::next(self::FORMAT, date: $this->date());
            $this->fail('expected SequenceOutsideTransactionException');
        } catch (SequenceOutsideTransactionException) {
        }

        DB::beginTransaction();
        $this->assertSame('INV/2026/12/0001', Sequence::next(self::FORMAT, date: $this->date()));
        DB::rollBack();

        $this->assertSame('INV/2026/12/0001', $this->issue());
    }

    public function test_next_with_gaps_runs_its_own_transaction(): void
    {
        $this->assertSame('INV/2026/12/0001', Sequence::nextWithGaps(self::FORMAT, date: $this->date()));
        $this->assertSame('INV/2026/12/0002', Sequence::nextWithGaps(self::FORMAT, date: $this->date()));
    }

    public function test_peek_previews_without_incrementing(): void
    {
        $this->assertSame('INV/2026/12/0001', Sequence::peek(self::FORMAT, date: $this->date()));
        $this->issue();
        $this->assertSame('INV/2026/12/0002', Sequence::peek(self::FORMAT, date: $this->date()));
        $this->assertSame('INV/2026/12/0002', $this->issue());
    }

    public function test_seed_only_raises_the_counter(): void
    {
        Sequence::seed(self::FORMAT, 41, date: $this->date());
        Sequence::seed(self::FORMAT, 7, date: $this->date()); // lowering would reissue numbers

        $this->assertSame('INV/2026/12/0042', $this->issue());
    }

    public function test_tenants_have_their_own_counters(): void
    {
        $this->assertSame('INV/2026/12/0001', $this->issue(tenant: 'tenant-a'));
        $this->assertSame('INV/2026/12/0002', $this->issue(tenant: 'tenant-a'));
        $this->assertSame('INV/2026/12/0001', $this->issue(tenant: 'tenant-b'));
        $this->assertSame('INV/2026/12/0001', $this->issue()); // no tenant = ''

        // Default tenant: TenantResolver::current() (UUID-sized string keys work).
        $uuid = '7f1c1d2e-3a4b-4c5d-8e9f-0a1b2c3d4e5f';
        $this->app->make(TenantResolver::class)->runAs($uuid, function () {
            $this->assertSame('INV/2026/12/0001', $this->issue());
            $this->assertSame('INV/2026/12/0003', $this->app->make(TenantResolver::class)->runAs('tenant-a', fn () => $this->issue()));
        });
        $this->assertSame('INV/2026/12/0002', $this->issue(tenant: $uuid));
        $this->assertSame(2, (int) DB::table('elgibor_sequences')->where('tenant', $uuid)->value('last_value'));
    }

    public function test_one_statement_per_number(): void
    {
        $this->issue(); // the row exists: the update path
        DB::beginTransaction();
        DB::enableQueryLog();
        Sequence::next(self::FORMAT, date: $this->date());
        Sequence::next(self::FORMAT, tenant: 'fresh', date: $this->date()); // the insert path
        $queries = DB::getQueryLog();
        DB::rollBack();

        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $this->assertCount($mysql ? 3 : 2, $queries); // MySQL reads LAST_INSERT_ID() after an update
        $this->assertStringNotContainsStringIgnoringCase('for update', implode(' ', array_column($queries, 'query')));
    }

    public static function invalidInput(): array
    {
        return [
            'path in a token' => ['PO/{BRANCH}/{SEQ}', ['BRANCH' => '../x']],
            'space in a token' => ['PO/{BRANCH}/{SEQ}', ['BRANCH' => 'a b']],
            'empty token' => ['PO/{BRANCH}/{SEQ}', ['BRANCH' => '']],
            'token over 32' => ['PO/{BRANCH}/{SEQ}', ['BRANCH' => str_repeat('a', 33)]],
            'missing token' => ['PO/{BRANCH}/{SEQ}', []],
            'no SEQ' => ['PO/{YEAR}', []],
            'two SEQ' => ['PO/{SEQ}/{SEQ:2}', []],
            'SEQ width 0' => ['PO/{SEQ:0}', []],
            'SEQ width 21' => ['PO/{SEQ:21}', []],
            'width on a date token' => ['PO/{YEAR:2}/{SEQ}', []],
            'custom token shadows a built-in' => ['PO/{YEAR}/{SEQ}', ['YEAR' => '1999']],
            'key over 191' => [str_repeat('x', 190).'{SEQ}', []],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_rejects_invalid_formats_and_token_values(string $format, array $tokens): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->issue($format, date: $this->date(), tokens: $tokens);
    }

    public function test_rejects_a_tenant_key_over_64_chars(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->issue(tenant: str_repeat('t', 65));
    }

    public function test_bound_in_the_container(): void
    {
        $this->assertSame($this->app->make(SequenceGenerator::class), $this->app->make(SequenceGenerator::class));
        $this->assertSame($this->app->make(SequenceGenerator::class), Sequence::getFacadeRoot());
    }

    public function test_fake_counts_in_memory_and_asserts(): void
    {
        $fake = Sequence::fake();

        $this->assertSame('INV/2026/12/0001', Sequence::next(self::FORMAT, date: $this->date())); // no transaction needed
        $this->assertSame('INV/2026/12/0002', Sequence::peek(self::FORMAT, date: $this->date()));
        $fake->assertIssued('INV/2026/12/0001');
        $this->assertSame(0, DB::table('elgibor_sequences')->count());
    }

    public function test_fake_refuses_to_run_outside_the_testing_environment(): void
    {
        $this->app['env'] = 'production';
        try {
            new SequenceFake;
            $this->fail('expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        } finally {
            $this->app['env'] = 'testing'; // DatabaseMigrations' teardown asks for confirmation in production
        }
    }
}
