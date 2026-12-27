<?php

/**
 * Relay Frame Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Relay;

use InvalidArgumentException;
use Phlix\Shared\Relay\FrameCodec;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(\Phlix\Shared\Relay\RelayFrame::class)]
final class RelayFrameTest extends TestCase
{
    public function test_constructor_stores_properties(): void
    {
        $frame = new RelayFrame(RelayFrameType::DATA, 42, 'hello');

        $this->assertSame(RelayFrameType::DATA, $frame->type);
        $this->assertSame(42, $frame->seq);
        $this->assertSame('hello', $frame->payload);
    }

    public function test_empty_payload_is_allowed(): void
    {
        $frame = new RelayFrame(RelayFrameType::HEARTBEAT, 0, '');

        $this->assertSame('', $frame->payload);
        $this->assertSame(0, $frame->seq);
    }

    public function test_seq_accepts_uint32_bounds(): void
    {
        $this->assertSame(0, (new RelayFrame(RelayFrameType::DATA, 0, ''))->seq);
        $this->assertSame(0xFFFFFFFF, (new RelayFrame(RelayFrameType::HTTP_REQUEST, 0xFFFFFFFF, ''))->seq);
        $this->assertSame(0x80000000, (new RelayFrame(RelayFrameType::HTTP_RESPONSE, 0x80000000, ''))->seq);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function provide_out_of_range_seq(): array
    {
        return [
            'minus one' => [-1],
            'int min' => [PHP_INT_MIN],
            'uint32 max + 1' => [0x100000000],
            'int max' => [PHP_INT_MAX],
        ];
    }

    #[DataProvider('provide_out_of_range_seq')]
    public function test_seq_outside_uint32_range_throws(int $seq): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayFrame: "seq" must be a uint32 (0..0xFFFFFFFF), got ' . $seq . '.');

        new RelayFrame(RelayFrameType::DATA, $seq, '');
    }

    /**
     * The uint16 wire cap is enforced at construction (S-shared-037), not
     * deferred to encode(): a payload that could never be encoded can never
     * be held in a frame either. One law, one number — the cap is
     * {@see FrameCodec::MAX_PAYLOAD_LENGTH}, not a second constant.
     */
    public function test_payload_at_wire_cap_is_accepted_and_encodes_byte_identically(): void
    {
        $payload = str_repeat('A', FrameCodec::MAX_PAYLOAD_LENGTH);
        $frame = new RelayFrame(RelayFrameType::DATA, 0xABCD, $payload);

        $this->assertSame(65535, strlen($frame->payload));

        // Peers observe identical bytes: the cap-sized frame constructed via
        // the ctor encodes to exactly the pinned wire shape (same golden as
        // the FrameCodec max-size test — the ctor guard must not shift it).
        $encoded = FrameCodec::encode($frame->type, $frame->seq, $frame->payload);
        $this->assertSame(7 + 65535, strlen($encoded));
        $this->assertSame("\x00\x00\xAB\xCD\x05\xFF\xFF", substr($encoded, 0, 7));
        $this->assertSame($payload, substr($encoded, 7));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function provide_oversized_payload(): array
    {
        return [
            'cap + 1' => [65536],
            '100 KB' => [100 * 1024],
        ];
    }

    #[DataProvider('provide_oversized_payload')]
    public function test_oversized_payload_throws_at_construction_not_encode(int $size): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayFrame: "payload" must not exceed 65535 bytes, got ' . $size . '.');

        new RelayFrame(RelayFrameType::DATA, 1, str_repeat('A', $size));
    }

    public function test_channel_id_aliases_seq_for_client_scoped_frames(): void
    {
        // For client-scoped frames the leading field IS the channel id.
        $data = new RelayFrame(RelayFrameType::DATA, 7, 'payload');
        $this->assertSame(7, $data->channelId());
        $this->assertSame($data->seq, $data->channelId());

        $connect = new RelayFrame(RelayFrameType::CLIENT_CONNECT, 3, '{"client_id":"c"}');
        $this->assertSame(3, $connect->channelId());

        $disconnect = new RelayFrame(RelayFrameType::CLIENT_DISCONNECT, 3, '{"client_id":"c"}');
        $this->assertSame(3, $disconnect->channelId());
    }

    public function test_channel_id_is_zero_for_tunnel_scoped_frames(): void
    {
        $this->assertSame(0, (new RelayFrame(RelayFrameType::HEARTBEAT, 0, ''))->channelId());
        $this->assertSame(0, (new RelayFrame(RelayFrameType::DISCONNECTED, 0, '{}'))->channelId());
        $this->assertSame(0, (new RelayFrame(RelayFrameType::ERROR, 0, '{}'))->channelId());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_type_check_methods(): array
    {
        return [
            [RelayFrameType::DATA, true],
            [RelayFrameType::HEARTBEAT, false],
            [RelayFrameType::CLIENT_CONNECT, false],
            [RelayFrameType::CLIENT_DISCONNECT, false],
            [RelayFrameType::DISCONNECTED, false],
            [RelayFrameType::ERROR, false],
            [RelayFrameType::HELLO, false],
            [RelayFrameType::HELLO_ACK, false],
        ];
    }

    #[DataProvider('provide_type_check_methods')]
    public function test_is_data(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isData());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_heartbeat_cases(): array
    {
        return [
            [RelayFrameType::HEARTBEAT, true],
            [RelayFrameType::DATA, false],
            [RelayFrameType::CLIENT_CONNECT, false],
        ];
    }

    #[DataProvider('provide_heartbeat_cases')]
    public function test_is_heartbeat(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isHeartbeat());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_client_connect_cases(): array
    {
        return [
            [RelayFrameType::CLIENT_CONNECT, true],
            [RelayFrameType::CLIENT_DISCONNECT, false],
            [RelayFrameType::DATA, false],
        ];
    }

    #[DataProvider('provide_client_connect_cases')]
    public function test_is_client_connect(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isClientConnect());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_client_disconnect_cases(): array
    {
        return [
            [RelayFrameType::CLIENT_DISCONNECT, true],
            [RelayFrameType::CLIENT_CONNECT, false],
            [RelayFrameType::DATA, false],
        ];
    }

    #[DataProvider('provide_client_disconnect_cases')]
    public function test_is_client_disconnect(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isClientDisconnect());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_disconnected_cases(): array
    {
        return [
            [RelayFrameType::DISCONNECTED, true],
            [RelayFrameType::DATA, false],
            [RelayFrameType::ERROR, false],
        ];
    }

    #[DataProvider('provide_disconnected_cases')]
    public function test_is_disconnected(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isDisconnected());
    }

    /**
     * @return array<array{RelayFrameType::*, bool}>
     */
    public static function provide_error_cases(): array
    {
        return [
            [RelayFrameType::ERROR, true],
            [RelayFrameType::DATA, false],
            [RelayFrameType::DISCONNECTED, false],
        ];
    }

    #[DataProvider('provide_error_cases')]
    public function test_is_error(RelayFrameType $type, bool $expected): void
    {
        $frame = new RelayFrame($type, 0, '');
        $this->assertSame($expected, $frame->isError());
    }

    public function test_to_string_returns_debug_representation(): void
    {
        $frame = new RelayFrame(RelayFrameType::DATA, 123, 'hello');
        $str = (string) $frame;

        $this->assertStringContainsString('RelayFrame', $str);
        $this->assertStringContainsString('DATA', $str);
        $this->assertStringContainsString('seq=123', $str);
        $this->assertStringContainsString('payload_len=5', $str);
    }

    public function test_to_string_with_empty_payload(): void
    {
        $frame = new RelayFrame(RelayFrameType::HEARTBEAT, 0, '');
        $str = (string) $frame;

        $this->assertStringContainsString('HEARTBEAT', $str);
        $this->assertStringContainsString('payload_len=0', $str);
    }
}
