<?php

/**
 * Mysql Tx Lock State Nesting Arms.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Database;

use InvalidArgumentException;
use LogicException;
use Phlix\Shared\Database\MysqlTxLockState;
use Phlix\Shared\Database\TxEnd;
use Phlix\Shared\Database\TxRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * shared-036 / S-shared-026 — the `nesting > 1` half of the machine.
 *
 * {@see MysqlTxLockState} keeps a counter, not a flag. Its own verbs can
 * only ever raise it to 1 ({@see MysqlTxLockState::markOpen()} refuses a
 * second open), but every guard it models — the landed server and hub
 * `PhlixMySQLConnection` arms it was extracted from — reads the counter
 * as a DEPTH, with `nesting > 1` branches that end one level and
 * decrement on success. The class docblock says it "preserves both
 * readings so consumer guards stay reachable"; the existing
 * characterization suite pins the 0/1 reading densely and the >1 reading
 * only from the outside (at depth 1, "CLOSE, not NESTED"). The five
 * depth arms — the nested-begin refusal, the open-on-open refusal, the
 * commit and rollback NESTED verdicts and the decrement floor — had never
 * been executed at depth.
 *
 * They are not reachable through the public API, which is the point: they
 * exist for consumers whose counter can be deeper than this machine's own
 * ceremony allows. So this suite drives the counter directly (reflection,
 * the same seam the estate's other ledger tests use) and pins the
 * MACHINERY: what each verdict does to holder, depth and poison when the
 * depth is 2 or more.
 *
 * Three laws the pins below establish, none of which any other test in
 * the package states:
 *
 *  - the ladder ORDER survives depth: on commit, stranger-inert sits
 *    above the poison check and the poison check sits above the depth
 *    check, so a poisoned deep lease refuses once and stays deep;
 *  - the depth check sits above the CLI pass-through on the COMMIT
 *    ladder but the pass-through arm is reached by `cid < 0` regardless
 *    of depth — a CLI end at depth 3 moves nothing, because the ledger
 *    belongs to a coroutine that is not the caller;
 *  - `handOff()` deliberately does NOT lower the counter (the claim
 *    already did, or the caller skipped its own decrement duty). A
 *    hand-off at depth therefore leaves a free holder on a deep ledger,
 *    and the next `markOpen()` refuses it as open-on-open. That stale
 *    depth is the caller's misuse, and it fails loud rather than
 *    silently adopting the orphaned count.
 *
 * Tests-only; zero src/ change, zero cascade.
 *
 * @package Phlix\Shared\Tests\Database
 */
#[CoversClass(MysqlTxLockState::class)]
#[CoversClass(TxEnd::class)]
final class MysqlTxLockStateNestingArmsTest extends TestCase
{
    private const HOLDER = 7;

    private const STRANGER = 8;

    /**
     * Drive the ledger into a deep lease: a real acquire + markOpen (so
     * holder identity and the token bookkeeping are the machine's own,
     * not fabricated), then the depth the consumer guards would carry.
     */
    private function deepLease(int $depth, ?NestingMutexChannel $channel = null): MysqlTxLockState
    {
        $state = new MysqlTxLockState();
        $state->acquire(self::HOLDER, ($channel ?? $this->channel($state))->parkTrue(...));
        $state->markOpen();
        self::setDepth($state, $depth);

        return $state;
    }

    private function channel(MysqlTxLockState $state, int $tokens = 1): NestingMutexChannel
    {
        return new NestingMutexChannel($state, $tokens);
    }

    private static function setDepth(MysqlTxLockState $state, int $depth): void
    {
        $counter = new ReflectionProperty(MysqlTxLockState::class, 'nesting');
        $counter->setValue($state, $depth);
    }

    /**
     * The commit ladder at depth: NESTED, NESTED, CLOSE — and CLOSE is the
     * verdict that moves the flag to 0 in one step, not to 1. The caller
     * owes one vendor end per NESTED plus the closing end, and the pin
     * below is what stops a refactor from "helpfully" decrementing on the
     * claim (the landed code decrements only after the vendor end
     * succeeded, which is why the claim must not touch the counter).
     */
    public function test_the_commit_ladder_walks_one_level_per_decrement_and_closes_last(): void
    {
        $state = $this->deepLease(3);

        self::assertSame(TxEnd::NESTED, $state->claimCommit(self::HOLDER));
        self::assertSame(3, $state->nestingLevel(), 'a NESTED claim never moves the counter');

        $state->decrement();
        self::assertSame(2, $state->nestingLevel());

        self::assertSame(TxEnd::NESTED, $state->claimCommit(self::HOLDER));
        $state->decrement();
        self::assertSame(1, $state->nestingLevel());

        self::assertSame(TxEnd::CLOSE, $state->claimCommit(self::HOLDER));
        self::assertSame(0, $state->nestingLevel(), 'CLOSE is claimed with the flag already at 0');
        self::assertSame(self::HOLDER, $state->holder(), 'the holder stands until the hand-off');
    }

    /**
     * The rollback ladder mirrors the commit ladder at depth — same
     * NESTED verdict, same decrement duty, same single-step CLOSE. Pinned
     * separately because the two ladders differ in ORDER above the depth
     * check (see the poison and CLI rows below) and a copy-paste cure on
     * one must not silently harmonize the other.
     */
    public function test_the_rollback_ladder_walks_the_same_descent(): void
    {
        $state = $this->deepLease(3);

        self::assertSame(TxEnd::NESTED, $state->claimRollback(self::HOLDER));
        self::assertSame(3, $state->nestingLevel());

        $state->decrement();
        $state->decrement();

        self::assertSame(TxEnd::CLOSE, $state->claimRollback(self::HOLDER));
        self::assertSame(0, $state->nestingLevel());
    }

    /**
     * Incident 1.2 at depth: a stranger ending a deep lease is inert
     * success on BOTH ladders and touches nothing — not the depth, not
     * the holder, not the poison budget. The depth is precisely where
     * this matters most: a stranger that could claim NESTED would hand
     * the holder an extra decrement it never earned and flatten the lease
     * early.
     */
    public function test_a_stranger_cannot_end_or_untick_a_deep_lease(): void
    {
        $state = $this->deepLease(4);

        self::assertSame(TxEnd::INERT, $state->claimCommit(self::STRANGER));
        self::assertSame(TxEnd::INERT, $state->claimRollback(self::STRANGER));
        self::assertSame(4, $state->nestingLevel(), 'an inert verdict moves no counter');
        self::assertSame(self::HOLDER, $state->holder(), 'an inert verdict evicts no holder');
        self::assertFalse($state->isPoisoned(), 'an inert verdict spends no poison budget');
    }

    /**
     * Ladder order at depth, commit side: the poison refusal sits ABOVE
     * the depth check, so a poisoned deep lease spends its one-shot mark
     * and stays deep — the refusal is not an end, and the holder still
     * owes every level it opened.
     */
    public function test_the_poison_refusal_sits_above_the_depth_check_on_commit(): void
    {
        $state = $this->deepLease(3);
        $state->markPoisoned();

        self::assertSame(TxEnd::POISON_REFUSED, $state->claimCommit(self::HOLDER));
        self::assertSame(3, $state->nestingLevel(), 'the refusal is not a transaction end');
        self::assertFalse($state->isPoisoned(), 'the one-shot mark was consumed by the refusal');

        // And the ledger is still deep and still held: the normal descent
        // resumes exactly where it left off.
        self::assertSame(TxEnd::NESTED, $state->claimCommit(self::HOLDER));
    }

    /**
     * The rollback ladder has NO poison arm at all (an explicit rollback
     * is the fresh start), so at depth a poisoned lease answers NESTED and
     * the mark survives the claim untouched. Pinned as the contrast with
     * the commit row above: the two ladders are not symmetric, and the
     * asymmetry is the landed behavior.
     */
    public function test_a_deep_rollback_claim_leaves_the_poison_mark_for_the_holder(): void
    {
        $state = $this->deepLease(2);
        $state->markPoisoned();

        self::assertSame(TxEnd::NESTED, $state->claimRollback(self::HOLDER));
        self::assertTrue($state->isPoisoned(), 'the rollback ladder never spends the mark');
        self::assertSame(2, $state->nestingLevel());
    }

    /**
     * A CLI end at depth passes through and moves NOTHING — not the
     * counter, not the holder. This is the arm a resident worker can walk
     * into when a CLI-shaped caller (cid < 0) shares the ledger, and it is
     * why the pass-through sits below the stranger check on commit but
     * above everything on rollback: with no identity, the machine has
     * nothing to bind the end to, so it declines to touch the lease.
     */
    public function test_a_cli_end_at_depth_passes_through_without_moving_the_ledger(): void
    {
        $state = $this->deepLease(3);

        self::assertSame(TxEnd::PASS_THROUGH, $state->claimCommit(-1));
        self::assertSame(3, $state->nestingLevel());
        self::assertSame(self::HOLDER, $state->holder());

        self::assertSame(TxEnd::PASS_THROUGH, $state->claimRollback(-1));
        self::assertSame(3, $state->nestingLevel());
        self::assertSame(self::HOLDER, $state->holder());
    }

    /**
     * A CLI rollback at depth still consumes a poison mark (its documented
     * fresh-start law runs before the identity arms) while leaving the
     * deep lease itself alone — the two effects of that first arm, pinned
     * apart.
     */
    public function test_a_cli_rollback_at_depth_clears_poison_and_still_does_not_end_the_lease(): void
    {
        $state = $this->deepLease(3);
        $state->markPoisoned();

        self::assertSame(TxEnd::PASS_THROUGH, $state->claimRollback(-1));
        self::assertFalse($state->isPoisoned(), 'the CLI rollback is the fresh start');
        self::assertSame(3, $state->nestingLevel(), 'and it is still not an end of a held lease');
    }

    /**
     * The nested-begin refusal at depth 3 rather than depth 1: same vendor
     * wording, and the depth it refuses at must survive the refusal
     * exactly — a caller that catches the refusal and retries its own
     * level still owes the same descent.
     */
    public function test_a_nested_begin_refuses_at_depth_with_the_vendor_message(): void
    {
        $state = $this->deepLease(3);
        $channel = $this->channel($state);

        try {
            $state->acquire(self::HOLDER, $channel->parkTrue(...));
            self::fail('a holder begin on an open lease must refuse at any depth');
        } catch (TxRefusal $e) {
            self::assertSame(MysqlTxLockState::NESTED_BEGIN_MESSAGE, $e->getMessage());
            self::assertSame(TxRefusal::class, $e::class);
        }

        self::assertSame(3, $state->nestingLevel(), 'the refusal leaves the depth alone');
        self::assertSame(0, $channel->pushCount, 'and emits no token');
    }

    /**
     * `markOpen()` guards on `nesting > 0`, not on `nesting === 1`, so the
     * open-on-open refusal is depth-agnostic too. Pinned because the
     * message ("twice for one lease") is the only thing a caller has to
     * diagnose a ceremony it did not write.
     */
    public function test_opening_a_second_transaction_on_a_deep_lease_is_a_loud_misuse(): void
    {
        $state = $this->deepLease(2);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('markOpen() called twice for one lease');
        $state->markOpen();
    }

    /**
     * Abandoning a deep lease flattens the counter WITH the holder in one
     * step (the cleanup arms never walk a descent — the transaction is
     * over, not nested one level shallower), and returns the token exactly
     * once so the next waiter does not wake to two.
     */
    public function test_abandoning_a_deep_lease_flattens_the_counter_with_the_holder(): void
    {
        $state = new MysqlTxLockState();
        $channel = $this->channel($state);
        $state->acquire(self::HOLDER, $channel->parkTrue(...));
        $state->markOpen();
        self::setDepth($state, 3);

        self::assertTrue($state->abandonIfHeld(self::HOLDER, $channel->push(...)));
        self::assertSame(0, $state->nestingLevel(), 'an abandoned lease is flat, not one level down');
        self::assertSame(MysqlTxLockState::FREE_HOLDER, $state->holder());
        self::assertSame(1, $channel->pushCount, 'exactly one token returns');

        // A stranger's abandon at depth is inert, as on the flag line.
        $held = $this->deepLease(2);
        self::assertFalse($held->abandonIfHeld(self::STRANGER, $channel->push(...)));
        self::assertSame(2, $held->nestingLevel());
    }

    /**
     * The hand-off deliberately does not touch the counter — by the time
     * it runs, the CLOSE claim already zeroed it. Handing off WITHOUT the
     * claim (a finally arm firing on a path that skipped its decrement
     * duty) therefore leaves a free holder sitting on a deep ledger, and
     * the next lease's `markOpen()` refuses it as open-on-open rather than
     * silently adopting the orphaned depth. That loud failure is the law
     * pinned here: the machine never repairs a stale counter, because a
     * repair would hide the caller's skipped end.
     */
    public function test_the_hand_off_moves_the_counter_nowhere_and_the_stale_depth_fails_loud(): void
    {
        $state = new MysqlTxLockState();
        $channel = $this->channel($state);
        $state->acquire(self::HOLDER, $channel->parkTrue(...));
        $state->markOpen();
        self::setDepth($state, 3);

        self::assertTrue($state->handOff($channel->push(...), self::HOLDER));
        self::assertSame(MysqlTxLockState::FREE_HOLDER, $state->holder());
        self::assertSame(3, $state->nestingLevel(), 'the hand-off is not a decrement');

        // The next waiter takes the token cleanly — and the machine
        // refuses to open a transaction on the orphaned depth.
        $state->acquire(self::STRANGER, $channel->park(...));
        self::assertSame(self::STRANGER, $state->holder(), 'the lease itself is reusable');

        try {
            $state->markOpen();
            self::fail('a stale depth must not be silently adopted by the next lease');
        } catch (LogicException $e) {
            self::assertSame('markOpen() called twice for one lease', $e->getMessage());
        }

        // Only flattening the ledger (the reconnect door) clears it.
        $state->clearOnReconnect();
        self::assertSame(0, $state->nestingLevel());
        self::assertSame(MysqlTxLockState::FREE_HOLDER, $state->holder());
    }

    /**
     * The decrement floor, arm by arm: the counter never goes below the
     * flag line, and above it each call is exactly one level. `decrement()`
     * is unbound (no cid) — it is bookkeeping the CALLER performs after
     * its own vendor end, not a lease-identity verb — which is why the
     * stranger row above still had to claim INERT rather than decrement.
     *
     * @return array<string, array{int, int}>
     */
    public static function decrementFloorCases(): array
    {
        return [
            'at the free line' => [0, 0],
            'at the flag line' => [1, 1],
            'one level deep' => [2, 1],
            'three levels deep' => [4, 3],
        ];
    }

    #[DataProvider('decrementFloorCases')]
    public function test_decrement_walks_one_level_and_floors_at_the_flag_line(int $from, int $to): void
    {
        $state = new MysqlTxLockState();
        self::setDepth($state, $from);

        $state->decrement();

        self::assertSame($to, $state->nestingLevel());
    }

    /**
     * The query fast-path needs BOTH terms at depth as much as on the flag
     * line: the holder with a deep open lease short-circuits (its writes
     * belong to that transaction), a stranger at the same depth does not.
     * Without the depth term a flat-zero ledger held by a coroutine would
     * read as "open" and park a query behind a transaction that is not
     * running.
     */
    public function test_the_fast_path_holds_at_depth_for_the_holder_only(): void
    {
        $state = $this->deepLease(3);

        self::assertTrue($state->holdingTransactionFor(self::HOLDER));
        self::assertFalse($state->holdingTransactionFor(self::STRANGER));
        self::assertFalse($state->holdingTransactionFor(MysqlTxLockState::FREE_HOLDER));
    }

    /**
     * Reconnect flattening at depth: a socket replacement cannot carry a
     * transaction, so the WHOLE descent is discarded in one call and the
     * next ceremony starts from a flat ledger — the one door that is
     * allowed to reset a depth the machine did not walk down.
     */
    public function test_clearing_on_reconnect_discards_the_whole_descent(): void
    {
        $state = $this->deepLease(5);
        $state->markPoisoned();

        $state->clearOnReconnect();

        self::assertSame(0, $state->nestingLevel());
        self::assertSame(MysqlTxLockState::FREE_HOLDER, $state->holder());
        self::assertFalse($state->isPoisoned());
        self::assertFalse($state->holdingTransactionFor(self::HOLDER));
    }

    /**
     * The full deep ceremony end to end, with the token accounted for:
     * three levels in, three ends out, one hand-off, one push. This is the
     * shape the landed consumer guards produce and the reason the >1 arms
     * are not dead code — and it proves the descent never multiplies or
     * strands the mutex token.
     */
    public function test_a_deep_ceremony_ends_with_exactly_one_token_returned(): void
    {
        $state = new MysqlTxLockState();
        $channel = $this->channel($state);

        $state->acquire(self::HOLDER, $channel->park(...));
        $state->markOpen();
        self::setDepth($state, 3);

        $ends = 0;
        while (true) {
            $verdict = $state->claimCommit(self::HOLDER);
            if ($verdict === TxEnd::NESTED) {
                $ends++;
                $state->decrement();

                continue;
            }

            self::assertSame(TxEnd::CLOSE, $verdict);
            $ends++;

            break;
        }

        $state->handOff($channel->push(...), self::HOLDER);

        self::assertSame(3, $ends, 'three levels in means three vendor ends out');
        self::assertSame(1, $channel->pushCount, 'and exactly one token returns');
        self::assertSame(0, $state->nestingLevel());
        self::assertSame(MysqlTxLockState::FREE_HOLDER, $state->holder());
    }

    /**
     * The negative-cid refusal is depth-agnostic as well: acquire is a
     * coroutine API at any nesting, and a phantom holder equal to the free
     * sentinel is exactly the fork the identity binds exist to prevent.
     */
    public function test_acquiring_a_deep_lease_with_a_non_coroutine_id_still_refuses(): void
    {
        $state = $this->deepLease(2);
        $channel = $this->channel($state);

        $this->expectException(InvalidArgumentException::class);
        $state->acquire(-1, $channel->parkTrue(...));
    }
}

/**
 * In-file double (the tests ruleset allows multiple classes per file): the
 * Swoole Channel stand-in this suite needs, kept next to its only consumer
 * so the file runs standalone — `vendor/bin/phpunit
 * tests/Database/MysqlTxLockStateNestingArmsTest.php` must not depend on
 * another suite having been loaded first.
 */
final class NestingMutexChannel
{
    public int $pushCount = 0;

    /** @var list<array{holder: int, nesting: int, poisoned: bool}> */
    public array $pushObservations = [];

    public function __construct(private readonly MysqlTxLockState $state, private int $tokens = 1)
    {
    }

    public function park(): bool
    {
        return $this->tokens-- > 0;
    }

    public function parkTrue(): bool
    {
        return true;
    }

    public function push(): void
    {
        $this->pushCount++;
        $this->tokens++;
        $this->pushObservations[] = [
            'holder' => $this->state->holder(),
            'nesting' => $this->state->nestingLevel(),
            'poisoned' => $this->state->isPoisoned(),
        ];
    }

    public function tokensLeft(): int
    {
        return $this->tokens;
    }
}
