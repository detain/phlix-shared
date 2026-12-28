<?php

/**
 * Tx Refusal Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Database;

use PDOException;
use Phlix\Shared\Database\MysqlTxLockState;
use Phlix\Shared\Database\TxRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins for the published refusal type of the transaction-mutex machine
 * (phlix-shared-031a / S-shared-022): the catch-compatibility half (the
 * class EXTENDS PDOException, so every landed estate
 * `catch (PDOException)` keeps catching), the published-constants half
 * (a consumer tells the two refusal arms apart by constant, never by a
 * re-spelled literal), and the message-only shape the machine's arms
 * carry. The behavior arms that THROW this class live in
 * {@see MysqlTxLockStateTest} and {@see TxLeaseTest}; this file pins
 * the type itself.
 *
 * @package Phlix\Shared\Tests\Database
 */
#[CoversClass(TxRefusal::class)]
final class TxRefusalTest extends TestCase
{
    public function test_it_extends_the_vendor_pdoexception(): void
    {
        // Catch-shape parity is the whole contract: a retype OFF the
        // vendor hierarchy would silently miss the landed server/hub
        // catch-sites around the begin ceremony. Asserted through
        // reflection rather than is_subclass_of(), which the analysers
        // (correctly) convict as always-true on a declared subclass.
        $parent = (new \ReflectionClass(TxRefusal::class))->getParentClass();

        $this->assertNotFalse($parent, 'TxRefusal must declare a parent — the vendor type it rides');
        $this->assertSame(
            PDOException::class,
            $parent->getName(),
            'the parent must be PDOException itself, so estate `catch (PDOException)` sites keep catching'
        );

        $refusal = new TxRefusal(MysqlTxLockState::NESTED_BEGIN_MESSAGE);
        $this->assertInstanceOf(PDOException::class, $refusal);
    }

    public function test_the_published_constants_are_the_machines_verbatim(): void
    {
        // Constant ALIASES, not copies: the state machine stays the
        // canonical home of the wording (consumers already reference
        // MysqlTxLockState::POISONED_COMMIT_MESSAGE for their own
        // rethrows) and the suite pins the delegation, so the two
        // surfaces cannot drift apart.
        $this->assertSame(
            MysqlTxLockState::NESTED_BEGIN_MESSAGE,
            TxRefusal::NESTED_BEGIN_MESSAGE,
            'the published nested-begin text must be the machine text byte-identically'
        );
        $this->assertSame(
            MysqlTxLockState::CANCELLED_ACQUIRE_MESSAGE,
            TxRefusal::CANCELLED_ACQUIRE_MESSAGE,
            'the published cancellation text must be the machine text byte-identically'
        );
        $this->assertSame(
            MysqlTxLockState::POISONED_COMMIT_MESSAGE,
            TxRefusal::POISONED_COMMIT_MESSAGE,
            'the published poisoned-commit text must be the machine text byte-identically'
        );
    }

    public function test_the_refusal_is_message_only(): void
    {
        // No driver evidence rides a mutex refusal: code stays 0 and
        // errorInfo stays null, exactly the shape of the bare
        // PDOExceptions the landed estate arms throw beside it.
        $refusal = new TxRefusal(TxRefusal::CANCELLED_ACQUIRE_MESSAGE);

        $this->assertSame(MysqlTxLockState::CANCELLED_ACQUIRE_MESSAGE, $refusal->getMessage());
        $this->assertSame(0, $refusal->getCode());
        $this->assertNull($refusal->errorInfo);
    }

    public function test_a_caught_vendor_catch_carries_the_refusal_subclass(): void
    {
        // The consumer-facing idiom the finding prescribes: catch the
        // vendor type (landed code does this today), discriminate with
        // the published class — no string matching needed.
        $state = new MysqlTxLockState();

        try {
            $state->acquire(3, static fn (): bool => false);
            $this->fail('a cancelled park must refuse the acquire');
        } catch (PDOException $e) {
            $this->assertInstanceOf(TxRefusal::class, $e, 'the vendor catch receives the published subclass');
            $this->assertSame(TxRefusal::CANCELLED_ACQUIRE_MESSAGE, $e->getMessage());
        }
    }
}
