<?php

/**
 * Tx Refusal.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Database;

use PDOException;

/**
 * The published refusal type of the transaction-mutex machine.
 *
 * {@see MysqlTxLockState::acquire()} refuses two things: a nested begin
 * by the current holder and a cancelled park on the mutex. Until
 * S-shared-022 (finding phlix-shared-031a) both arms threw the bare
 * vendor `PDOException`, which forced consumers to string-match the
 * message to tell a refusal apart from a real driver fault. This class
 * is the cure: it EXTENDS PDOException, so every landed estate
 * `catch (PDOException)` around the begin ceremony keeps catching —
 * the type is additive to the hierarchy, never a retype off it — while
 * a consumer that wants to distinguish can catch this class or compare
 * `$e::class`.
 *
 * The three refusal texts are published here as public constants so the
 * match needs no literals at the call site. They are constant aliases
 * of the {@see MysqlTxLockState} definitions, not copies: the state
 * machine stays the canonical home of the wording (server and hub
 * already reference `MysqlTxLockState::POISONED_COMMIT_MESSAGE` for
 * their own rethrows, and reading a constant off the machine must not
 * start loading a PDO-parented class on a PDO-less runtime), while this
 * surface carries the same bytes for the catch-and-match idiom. The
 * suite pins the delegation byte-identically.
 *
 * The refusals stay message-only: code 0, `errorInfo` null. The machine
 * performs no I/O, so a refusal has no driver evidence to carry, and
 * the landed arms it is caught beside are equally bare.
 *
 * PDO-less posture (unchanged, disclosed): ext-pdo stays a composer
 * `suggest` because the machine itself performs no I/O; the honest limit
 * is that tripping a refusal arm on a runtime without ext-pdo fails on
 * the missing `PDOException` parent. A runtime without ext-pdo has no
 * MySQL layer whose refusal this could be — reach acquire() only
 * through a park closure that answers true, and treat a nested begin as
 * the caller misuse it is.
 *
 * @see MysqlTxLockState the machine whose acquire() throws this class
 *
 * @package Phlix\Shared\Database
 * @since S-shared-022 (phlix-shared-031 — published refusal type for the
 *        transaction-mutex machine; ships in the next coordinated release)
 */
final class TxRefusal extends PDOException
{
    /**
     * Nested-begin refusal text (alias of the machine's canonical
     * {@see MysqlTxLockState::NESTED_BEGIN_MESSAGE}).
     */
    public const string NESTED_BEGIN_MESSAGE = MysqlTxLockState::NESTED_BEGIN_MESSAGE;

    /**
     * Cancelled-park refusal text (alias of the machine's canonical
     * {@see MysqlTxLockState::CANCELLED_ACQUIRE_MESSAGE}).
     */
    public const string CANCELLED_ACQUIRE_MESSAGE = MysqlTxLockState::CANCELLED_ACQUIRE_MESSAGE;

    /**
     * One-shot poisoned-commit refusal wording (alias of the machine's
     * canonical {@see MysqlTxLockState::POISONED_COMMIT_MESSAGE}; the
     * consumers throw this text themselves after
     * {@see MysqlTxLockState::claimCommit()} answers POISON_REFUSED, so
     * it is published here for the match, not thrown from this class).
     */
    public const string POISONED_COMMIT_MESSAGE = MysqlTxLockState::POISONED_COMMIT_MESSAGE;
}
