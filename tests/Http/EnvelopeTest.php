<?php

declare(strict_types=1);

namespace Phlix\Shared\Tests\Http;

use Phlix\Shared\Http\Envelope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Envelope Test.
 *
 * Characterization pins for the parse-side envelope law, lifted verbatim from
 * phlix-console-client `src/Api/ApiClient.php::decode()` in its hardened era
 * (console-api-012 non-array `data` fails closed; CON-6 fail-closed posture;
 * console-api-013/-017 JSON/scalar triage intentionally excluded — those arms
 * stay consumer-side and are named in the class-header boundary note). The
 * table below is the differential: when the console consumer flip lands it
 * must reproduce these verdicts exactly; the raw-message and whole-body
 * payload arms are the byte-check the flip is measured against.
 *
 * Adoption truth (mirroring the ErrorEnvelope INERT precedent): these pins
 * characterize the LAW the console decodes by today inside its private
 * method, not host consumption of the kernel — no repo imports
 * `Phlix\Shared\Http\Envelope` yet (phlix-console-client has no
 * `detain/phlix-shared` pin at this writing; verified at this pass).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
#[CoversClass(Envelope::class)]
#[CoversClass(\Phlix\Shared\Http\EnvelopeVerdict::class)]
final class EnvelopeTest extends TestCase
{
    public function testKindConstantsAreTheParseVocabularyLiterals(): void
    {
        // Internal PHP vocabulary — these strings never cross the wire (the
        // estate "no new wire codes" law; see the class-header boundary note).
        self::assertSame('unwrap', Envelope::KIND_UNWRAP);
        self::assertSame('bare', Envelope::KIND_BARE);
        self::assertSame('error', Envelope::KIND_ERROR);
        self::assertSame('invalid_data', Envelope::KIND_INVALID_DATA);
    }

    public function testVerdictShapeKeysAreExact(): void
    {
        $verdicts = [
            Envelope::classify(200, ['success' => true, 'data' => []]),
            Envelope::classify(200, ['id' => 1]),
            Envelope::classify(500, ['error' => 'boom']),
            Envelope::classify(200, ['success' => true, 'data' => 'scalar']),
        ];

        foreach ($verdicts as $verdict) {
            self::assertSame(['kind', 'message', 'payload'], array_keys($verdict));
        }
    }

    public function testUnwrapReturnsTheDataMemberAsPayload(): void
    {
        $body = ['success' => true, 'data' => ['id' => 7, 'name' => 'x']];

        $verdict = Envelope::classify(200, $body);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
        self::assertNull($verdict['message']);
        self::assertSame(['id' => 7, 'name' => 'x'], $verdict['payload']);
    }

    public function testUnwrapPassesListDataThroughUnchanged(): void
    {
        $verdict = Envelope::classify(200, ['success' => true, 'data' => [1, 2, 3]]);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
        self::assertSame([1, 2, 3], $verdict['payload']);
    }

    public function testUnwrapAcceptsEmptyArrayData(): void
    {
        // The console law is `is_array`, not "non-empty": an empty array is a
        // legitimate (empty) payload, not a contract break.
        $verdict = Envelope::classify(200, ['success' => true, 'data' => []]);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
        self::assertSame([], $verdict['payload']);
    }

    public function testUnwrapNeverNominatesAMessageEvenWhenPresent(): void
    {
        $verdict = Envelope::classify(200, [
            'success' => true,
            'data' => ['a' => 1],
            'message' => 'ignored on the success path',
        ]);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
        self::assertNull($verdict['message']);
    }

    public function testUnwrapParsesTopLevelOnly(): void
    {
        // A nested body that itself looks like an error envelope is still a
        // successful payload the moment it rides `data` — no recursion, the
        // console `return $data` law verbatim.
        $verdict = Envelope::classify(200, [
            'success' => true,
            'data' => ['success' => false, 'error' => 'deep'],
        ]);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
        self::assertSame(['success' => false, 'error' => 'deep'], $verdict['payload']);
    }

    #[DataProvider('nonArrayDataMemberProvider')]
    public function testSuccessTrueWithNonArrayDataIsInvalidData(mixed $data): void
    {
        $body = ['success' => true, 'data' => $data];

        $verdict = Envelope::classify(200, $body);

        // console-api-012: a server that wraps a scalar in `data` is a
        // contract break, not a payload. Payload is the WHOLE body so the
        // caller can attach it to its typed failure.
        self::assertSame(Envelope::KIND_INVALID_DATA, $verdict['kind']);
        self::assertNull($verdict['message']);
        self::assertSame($body, $verdict['payload']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonArrayDataMemberProvider(): array
    {
        return [
            'string' => ['oops'],
            'integer' => [42],
            'float' => [1.5],
            'true' => [true],
            'false' => [false],
            'null' => [null],
        ];
    }

    public function testBareWhenNoSuccessMember(): void
    {
        $verdict = Envelope::classify(200, ['id' => 1, 'name' => 'x']);

        self::assertSame(Envelope::KIND_BARE, $verdict['kind']);
        self::assertNull($verdict['message']);
        self::assertSame(['id' => 1, 'name' => 'x'], $verdict['payload']);
    }

    public function testBareWhenListBody(): void
    {
        $verdict = Envelope::classify(200, [7, 8]);

        self::assertSame(Envelope::KIND_BARE, $verdict['kind']);
        self::assertSame([7, 8], $verdict['payload']);
    }

    public function testBareWhenSuccessTrueWithoutData(): void
    {
        $verdict = Envelope::classify(200, ['success' => true]);

        self::assertSame(Envelope::KIND_BARE, $verdict['kind']);
        self::assertSame(['success' => true], $verdict['payload']);
    }

    #[DataProvider('nonBooleanSuccessMemberProvider')]
    public function testBareWhenSuccessIsNotABoolean(mixed $success): void
    {
        // The console law is strict `=== false` / `=== true`: a truthy or
        // falsy non-boolean is neither verdict and falls through to bare.
        $body = ['success' => $success, 'data' => ['a' => 1]];

        $verdict = Envelope::classify(200, $body);

        self::assertSame(Envelope::KIND_BARE, $verdict['kind']);
        self::assertSame($body, $verdict['payload']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonBooleanSuccessMemberProvider(): array
    {
        return [
            'string-true' => ['true'],
            'string-caps' => ['TRUE'],
            'one' => [1],
            'zero' => [0],
            'null' => [null],
            'empty-array' => [[]],
        ];
    }

    public function testSuccessFalseNominatesMessageBeforeError(): void
    {
        $verdict = Envelope::classify(200, ['success' => false, 'message' => 'M', 'error' => 'E']);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertSame('M', $verdict['message']);
    }

    public function testSuccessFalseFallsBackToErrorMember(): void
    {
        $verdict = Envelope::classify(200, ['success' => false, 'error' => 'E']);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertSame('E', $verdict['message']);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    #[DataProvider('messageMemberQualificationProvider')]
    public function testSuccessFalseMessageSelectionIsStringStrict(array $body, ?string $expected): void
    {
        self::assertSame($expected, Envelope::classify(200, $body)['message']);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string|null}>
     */
    public static function messageMemberQualificationProvider(): array
    {
        return [
            'both-strings' => [['success' => false, 'message' => 'M', 'error' => 'E'], 'M'],
            'message-null-error-string' => [['success' => false, 'message' => null, 'error' => 'E'], 'E'],
            'message-int-error-string' => [['success' => false, 'message' => 5, 'error' => 'E'], 'E'],
            'message-array-error-string' => [['success' => false, 'message' => ['M'], 'error' => 'E'], 'E'],
            'message-string-error-null' => [['success' => false, 'message' => 'M', 'error' => null], 'M'],
            'message-string-error-int' => [['success' => false, 'message' => 'M', 'error' => 9], 'M'],
            'neither-qualifies' => [['success' => false, 'message' => null, 'error' => null], null],
            'empty-message-string-still-a-string' => [['success' => false, 'message' => '', 'error' => 'E'], ''],
        ];
    }

    public function testSuccessFalseWithoutAnyErrorMemberStillNominatesMessage(): void
    {
        $verdict = Envelope::classify(200, ['success' => false, 'message' => 'M']);

        self::assertSame('M', $verdict['message']);
    }

    public function testErrorPayloadCarriesTheWholeBody(): void
    {
        $body = ['success' => false, 'message' => 'M', 'code' => 'x.y'];

        $verdict = Envelope::classify(200, $body);

        self::assertSame($body, $verdict['payload']);
    }

    public function testNon2xxNominatesErrorMemberOnly(): void
    {
        $verdict = Envelope::classify(500, ['error' => 'boom']);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertSame('boom', $verdict['message']);
        self::assertSame(['error' => 'boom'], $verdict['payload']);
    }

    public function testNon2xxIgnoresMessageAndSuccessShape(): void
    {
        // The console non-2xx arm reads `error` and nothing else — even a
        // `{success:false, message}` body on 401 nominates null (the consumer
        // supplies its own status-band copy; typed-mapping and fallback prose
        // are consumer policy by the class-header boundary note).
        $verdict = Envelope::classify(401, ['success' => false, 'message' => 'M']);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertNull($verdict['message']);

        $successShaped = Envelope::classify(404, ['success' => true, 'data' => ['a' => 1], 'error' => 'gone']);

        self::assertSame(Envelope::KIND_ERROR, $successShaped['kind']);
        self::assertSame('gone', $successShaped['message']);
    }

    public function testNon2xxWithoutErrorMemberNominatesNull(): void
    {
        $verdict = Envelope::classify(500, []);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertNull($verdict['message']);
        self::assertSame([], $verdict['payload']);
    }

    #[DataProvider('outsideTwoHundredBandProvider')]
    public function testStatusesOutsideTheTwoHundredBandAreError(int $status): void
    {
        $body = ['success' => true, 'data' => ['a' => 1], 'error' => 'forced'];

        $verdict = Envelope::classify($status, $body);

        self::assertSame(Envelope::KIND_ERROR, $verdict['kind']);
        self::assertSame('forced', $verdict['message']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function outsideTwoHundredBandProvider(): array
    {
        return [
            'informational' => [100],
            'band-floor-minus-one' => [199],
            'band-ceiling' => [300],
            'redirect' => [302],
            'bad-request' => [400],
            'unauthorized' => [401],
            'forbidden' => [403],
            'rate-limited' => [429],
            'server-error' => [500],
            'unassigned-high' => [599],
        ];
    }

    #[DataProvider('insideTwoHundredBandProvider')]
    public function testStatusesInsideTheTwoHundredBandUseTheEnvelopeLaw(int $status): void
    {
        $verdict = Envelope::classify($status, ['success' => true, 'data' => ['a' => 1]]);

        self::assertSame(Envelope::KIND_UNWRAP, $verdict['kind']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function insideTwoHundredBandProvider(): array
    {
        return [
            'ok' => [200],
            'created' => [201],
            'no-content' => [204],
            'band-ceiling-minus-one' => [299],
        ];
    }

    public function testMessageIsReturnedRawNotSanitized(): void
    {
        // Display-boundary policy stays consumer-side (class-header boundary
        // note): the kernel does not trim, escape, or filter.
        $dirty = '  <script>alert("x")</script> & tail  ';

        $verdict = Envelope::classify(200, ['success' => false, 'message' => $dirty]);

        self::assertSame($dirty, $verdict['message']);
    }

    public function testClassifyIsPureAndDeterministic(): void
    {
        $body = ['success' => false, 'message' => 'M', 'data' => ['a' => 1]];
        $original = $body;

        $first = Envelope::classify(200, $body);
        $second = Envelope::classify(200, $body);

        self::assertSame($first, $second);
        self::assertSame($original, $body);
    }

    /**
     * S-shared-022 (phlix-shared-031c) BC law: the shaped verdict is the
     * SAME decision, not a second table. classifyVerdict() must agree with
     * classify() on every arm of the decision table — kind, message and
     * payload — and EnvelopeVerdict::toArray() must reproduce the legacy
     * array key-for-key and in key order, so a consumer can adopt the
     * object without rewriting the code that reads the array.
     *
     * @return array<string, array{int, array<array-key, mixed>}>
     */
    public static function verdictTableProvider(): array
    {
        return [
            'unwrap' => [200, ['success' => true, 'data' => ['id' => 7]]],
            'unwrap empty data' => [200, ['success' => true, 'data' => []]],
            'unwrap list data' => [200, ['success' => true, 'data' => [1, 2, 3]]],
            'invalid data' => [200, ['success' => true, 'data' => 'scalar']],
            'success false with message' => [200, ['success' => false, 'message' => 'M', 'error' => 'E']],
            'success false error only' => [200, ['success' => false, 'error' => 'E']],
            'success false bare' => [200, ['success' => false]],
            'bare no success' => [200, ['id' => 1]],
            'bare list body' => [200, [1, 2]],
            'bare success not boolean' => [200, ['success' => 'yes', 'data' => []]],
            'bare success true no data' => [200, ['success' => true]],
            'error non-2xx' => [500, ['error' => 'boom', 'message' => 'ignored']],
            'error non-2xx no member' => [404, ['detail' => 'x']],
            'error 199 edge' => [199, ['error' => 'e']],
            'error 300 edge' => [300, ['error' => 'e']],
        ];
    }

    /**
     * @param int                     $status the response status of the arm
     * @param array<array-key, mixed> $body   a decoded body hitting one arm
     */
    #[DataProvider('verdictTableProvider')]
    public function testClassifyVerdictAgreesWithClassifyOnEveryArm(int $status, array $body): void
    {
        $legacy = Envelope::classify($status, $body);
        $verdict = Envelope::classifyVerdict($status, $body);

        self::assertSame($legacy, $verdict->toArray(), 'the shaped verdict must bridge back byte-identically');
        self::assertSame(array_keys($legacy), array_keys($verdict->toArray()), 'key ORDER is part of the legacy shape');
        self::assertSame($legacy['kind'], $verdict->kind);
        self::assertSame($legacy['message'], $verdict->message);
        self::assertSame($legacy['payload'], $verdict->payload);
    }

    public function testClassifyVerdictPredicatesCoverTheWholeVocabulary(): void
    {
        self::assertTrue(Envelope::classifyVerdict(200, ['success' => true, 'data' => []])->isUnwrap());
        self::assertTrue(Envelope::classifyVerdict(200, ['id' => 1])->isBare());
        self::assertTrue(Envelope::classifyVerdict(500, ['error' => 'boom'])->isError());
        self::assertTrue(
            Envelope::classifyVerdict(200, ['success' => true, 'data' => 'scalar'])->isInvalidData()
        );

        // Exactly one predicate answers true per arm — the four kinds are
        // total and disjoint, the same law classify() is pinned to.
        $unwrapped = Envelope::classifyVerdict(200, ['success' => true, 'data' => []]);
        self::assertFalse($unwrapped->isBare());
        self::assertFalse($unwrapped->isError());
        self::assertFalse($unwrapped->isInvalidData());
    }
}
