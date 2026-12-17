<?php

namespace Shirahcan\VideoClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\VideoClient\Exceptions\RoomNotFound;
use Shirahcan\VideoClient\FakeVideoClient;
use Shirahcan\VideoClient\VideoServiceClient;

/** The test-walk calls (Portify plan simulated-calendar-video-2026-12-07, phase 09). */
class TestWalksTest extends TestCase
{
    private array $history = [];

    private function client(int $n): VideoServiceClient
    {
        $ok = fn () => new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => ['name' => 'portify-test-m-1', 'status' => 'active']]));
        $stack = HandlerStack::create(new MockHandler(array_map(fn () => $ok(), range(1, $n))));
        $stack->push(Middleware::history($this->history));

        return new VideoServiceClient('http://127.0.0.1:8008', 'test-key', 15, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8008/']));
    }

    private function body(int $i): array
    {
        return (array) json_decode((string) $this->history[$i]['request']->getBody(), true);
    }

    public function test_a_test_room_is_asked_for_and_a_clocked_copy_sends_the_walk_clock(): void
    {
        $client = $this->client(2);
        $client->withClock(1_800_000_000)->createRoom('m-1', new \DateTimeImmutable('2026-11-05T15:00Z'), new \DateTimeImmutable('2026-11-05T15:30Z'), ['is_test' => true]);
        $client->createRoom('m-2', new \DateTimeImmutable('2026-11-05T15:00Z'), new \DateTimeImmutable('2026-11-05T15:30Z'));

        $this->assertSame('1800000000', $this->history[0]['request']->getHeaderLine('X-Qa-Clock'));
        $this->assertTrue($this->body(0)['is_test']);
        $this->assertFalse($this->history[1]['request']->hasHeader('X-Qa-Clock'));
        $this->assertArrayNotHasKey('is_test', $this->body(1));
    }

    public function test_a_test_room_carries_its_simulation_and_a_real_room_none(): void
    {
        $sim = ['visits' => [['name' => 'Maria', 'joined_at' => '2026-11-02T15:01:00+00:00', 'left_at' => null]], 'ended_by' => 'u-1'];
        $test = \Shirahcan\VideoClient\VideoRoom::fromArray(['name' => 'r', 'is_test' => true, 'simulation' => $sim]);
        $real = \Shirahcan\VideoClient\VideoRoom::fromArray(['name' => 'r']);

        $this->assertTrue($test->isTest);
        $this->assertSame('Maria', $test->simulation['visits'][0]['name']);
        $this->assertFalse($real->isTest);
        $this->assertNull($real->simulation);
    }

    public function test_the_test_endpoints_are_called_as_the_service_expects(): void
    {
        $client = $this->client(4);
        $client->testEvent('portify-test-m-1', 'joined', ['participant_id' => 'client-1', 'name' => 'Maria', 'is_owner' => false], 1_800_000_000);
        $client->testTranscript('portify-test-m-1', 'consultation');
        $client->testTranscript('portify-test-m-1', [['speaker' => 'host', 'text' => 'Hello']], ['guest' => 'Maria']);
        $client->testTick(1_800_000_000, ['m-1']);

        $this->assertSame('/api/v1/test/rooms/portify-test-m-1/events', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame(['type' => 'joined', 'person' => ['participant_id' => 'client-1', 'name' => 'Maria', 'is_owner' => false], 'at' => 1_800_000_000], $this->body(0));
        $this->assertSame(['type' => 'transcript_ready', 'script' => 'consultation'], $this->body(1));
        $this->assertSame(['type' => 'transcript_ready', 'lines' => [['speaker' => 'host', 'text' => 'Hello']], 'names' => ['guest' => 'Maria']], $this->body(2));
        $this->assertSame('/api/v1/test/tick', $this->history[3]['request']->getUri()->getPath());
        $this->assertSame(['to' => 1_800_000_000, 'call_refs' => ['m-1']], $this->body(3));
    }

    public function test_a_test_calls_activity_is_sent_and_read_as_the_service_expects(): void
    {
        $client = $this->client(2);
        $client->testActivity('portify-test-m-1', 'chat', 'client-1', 'Maria', null, ['text' => 'Hello!']);
        $client->testActivityFeed('portify-test-m-1', 3);

        $this->assertSame('/api/v1/test/rooms/portify-test-m-1/activity', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame(['kind' => 'chat', 'from' => 'client-1', 'from_name' => 'Maria', 'data' => ['text' => 'Hello!']], $this->body(0));
        $this->assertSame('GET', $this->history[1]['request']->getMethod());
        $this->assertSame('after=3', $this->history[1]['request']->getUri()->getQuery());
    }

    public function test_the_fake_keeps_each_test_rooms_activity_in_order(): void
    {
        $fake = new FakeVideoClient;
        $room = $fake->createRoom('m-1', new \DateTimeImmutable('2026-11-05T15:00Z'), new \DateTimeImmutable('2026-11-05T15:30Z'), ['is_test' => true]);
        $fake->testActivity($room->name, 'hand_up', 'client-1');
        $fake->testActivity($room->name, 'reaction', 'client-1', null, null, ['emoji' => '👍']);

        $feed = $fake->testActivityFeed($room->name, 1);
        $this->assertSame(2, $feed['latest']);
        $this->assertSame(['reaction'], array_column($feed['entries'], 'kind'));
    }

    public function test_the_fake_records_simulated_events_for_its_own_rooms_only(): void
    {
        $fake = new FakeVideoClient;
        $room = $fake->createRoom('m-1', new \DateTimeImmutable('2026-11-05T15:00Z'), new \DateTimeImmutable('2026-11-05T15:30Z'), ['is_test' => true]);
        $fake->testEvent($room->name, 'joined', ['participant_id' => 'c-1']);
        $id = $fake->testTranscript($room->name, 'short-call')['transcript_id'];

        $this->assertSame('joined', $fake->testEvents[0]['type']);
        $this->assertStringStartsWith('sim-transcript-', $id);
        $this->expectException(RoomNotFound::class);
        $fake->testEvent('nobody', 'joined');
    }
}
