<?php

namespace Shirahcan\VideoClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\VideoClient\CallTranscript;
use Shirahcan\VideoClient\FakeVideoClient;
use Shirahcan\VideoClient\VideoServiceClient;

/** A call's kept transcripts and join issues (owner 2026-10-09), by the product's call reference. */
class CallRecordsTest extends TestCase
{
    /** @var array<int, array> */
    private array $history = [];

    private function client(Response ...$responses): VideoServiceClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new VideoServiceClient('http://127.0.0.1:8008', 'test-key', 15,
            new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8008/']));
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_transcripts_are_read_by_the_call(): void
    {
        $list = $this->client($this->json(200, ['success' => true, 'data' => ['transcripts' => [
            ['id' => '7', 'call_ref' => 'booking-1', 'source' => 'captured', 'status' => 'ready', 'text' => 'Maria: hi', 'clean_text' => 'Maria said hi.'],
        ]]]))->callTranscripts('booking-1');

        $this->assertSame('/api/v1/calls/booking-1/transcripts', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame('Maria said hi.', $list[0]->bestText());
        $this->assertTrue($list[0]->isReady());
    }

    public function test_cleaned_text_is_always_sent_even_when_clearing(): void
    {
        $this->client($this->json(200, ['success' => true, 'data' => ['id' => '7', 'call_ref' => 'b', 'source' => 'captured', 'status' => 'ready']]))
            ->saveCleanText('7', null);

        $request = $this->history[0]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame(['clean_text' => null], json_decode((string) $request->getBody(), true));
    }

    public function test_a_join_issue_is_posted_without_empty_fields(): void
    {
        $issue = $this->client($this->json(201, ['success' => true, 'data' => ['id' => '1', 'call_ref' => 'booking-1', 'category' => 'device', 'kind' => 'in-use']]))
            ->reportJoinIssue('booking-1', ['category' => 'device', 'kind' => 'in-use', 'device' => null]);

        $this->assertSame('in-use', $issue->kind);
        $this->assertSame(['category' => 'device', 'kind' => 'in-use'], json_decode((string) $this->history[0]['request']->getBody(), true));
    }

    public function test_a_calls_sessions_are_read_by_the_call_and_a_person_found_by_user_id(): void
    {
        $sessions = $this->client($this->json(200, ['success' => true, 'data' => [
            'call_ref' => 'm-7', 'is_test' => false, 'rooms' => 1,
            'sessions' => [['id' => 's-1', 'started_at' => '2027-01-15T08:00:00+00:00', 'ongoing' => false, 'measured' => true]],
            'people' => [['user_id' => 'client-9', 'name' => null, 'rejoins' => 1, 'worst_quality' => 'poor', 'visits' => []]],
        ]]))->callSessions('m-7');

        $this->assertSame('/api/v1/calls/m-7/sessions', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame('GET', $this->history[0]['request']->getMethod());
        $this->assertSame(1, $sessions->person('client-9')['rejoins']);
        $this->assertNull($sessions->person('nobody'));
        $this->assertTrue($sessions->sessions[0]['measured']);
    }

    public function test_the_fake_answers_sessions_for_a_call_with_a_room_and_refuses_one_without(): void
    {
        $fake = new FakeVideoClient();
        $fake->createRoom('m-1', new \DateTimeImmutable('+1 hour'), new \DateTimeImmutable('+2 hours'));
        $this->assertSame([], $fake->callSessions('m-1')->people);

        $fake->callSessionsByRef['m-1'] = ['people' => [['user_id' => 'u-1', 'rejoins' => 2]]];
        $this->assertSame(2, $fake->callSessions('m-1')->person('u-1')['rejoins']);

        $this->expectException(\Shirahcan\VideoClient\Exceptions\RoomNotFound::class);
        $fake->callSessions('nope');
    }

    public function test_a_per_person_audience_keeps_a_link_for_each_person(): void
    {
        $fake = new FakeVideoClient();
        $a = $fake->issueJoinLinks('m-1', [['audience' => 'participant', 'person' => 'p-1', 'per_person' => true]]);
        $b = $fake->issueJoinLinks('m-1', [['audience' => 'participant', 'person' => 'p-2', 'per_person' => true]]);
        $this->assertNotSame($a[0]->token, $b[0]->token);
        $this->assertSame($a[0]->token, $fake->issueJoinLinks('m-1', [['audience' => 'participant', 'person' => 'p-1', 'per_person' => true]])[0]->token);
    }

    public function test_join_links_are_issued_once_rotated_resolved_and_follow_a_rekey(): void
    {
        $fake = new FakeVideoClient();
        $first = $fake->issueJoinLinks('m-1', [['audience' => 'client', 'person' => 'u-1'], ['audience' => 'consultant', 'person' => 'u-2']]);
        $again = $fake->issueJoinLinks('m-1', [['audience' => 'client', 'person' => 'u-1']]);
        $this->assertSame($first[0]->token, $again[0]->token);

        $rotated = $fake->rotateJoinLinks('m-1', [['audience' => 'client', 'person' => 'u-1']]);
        $this->assertFalse($fake->resolveJoinLink($first[0]->token)->active);
        $this->assertSame($rotated[0]->id, $fake->resolveJoinLink($first[0]->token)->supersededBy);

        $fake->rekeyCall('m-1', 'booking-1');
        $this->assertCount(2, $fake->joinLinks('booking-1'));
        $this->assertSame(2, $fake->revokeJoinLinks('booking-1', 'cancelled'));
        $this->assertNull($fake->resolveJoinLink('nope'));
    }

    public function test_the_client_reads_a_missing_room_as_null(): void
    {
        $client = $this->client($this->json(404, ['success' => false, 'error' => 'room_not_found', 'message' => 'No such room']));
        $this->assertNull($client->roomForCall('m-9'));
    }

    public function test_the_fake_keeps_one_record_per_call_and_replaces_a_failed_one(): void
    {
        $fake = new FakeVideoClient();
        $fake->captured('booking-1', 'Maria: hi', ['status' => 'error', 'text' => null]);
        $supplied = $fake->supplyTranscript('booking-1', 'We spoke by phone.', null, 'user-1');

        $this->assertCount(1, $fake->callTranscripts('booking-1'));
        $this->assertSame(CallTranscript::SUPPLIED, $supplied->source);
        $this->assertSame('Tidy.', $fake->saveCleanText($supplied->id, 'Tidy.')->cleanText);

        $moved = ['external_id' => 'tr-old', 'source' => 'captured', 'status' => 'ready', 'text' => 'old'];
        $this->assertSame($fake->importTranscript('booking-9', $moved)->id, $fake->importTranscript('booking-9', $moved)->id);

        $fake->reportJoinIssue('booking-1', ['category' => 'call', 'kind' => 'network']);
        $this->assertSame('network', $fake->joinIssues('booking-1')[0]->kind);
        $this->assertSame([], $fake->joinIssues('booking-2'));
    }

    public function test_a_seat_link_carries_its_person_and_label_through_issue_and_rotate(): void
    {
        $fake = new \Shirahcan\VideoClient\FakeVideoClient();
        $seat = ['audience' => 'seat', 'person' => 's-1', 'per_person' => true, 'seat_name' => 'Amara Obi', 'seat_label' => 'Interpreter'];
        $link = $fake->issueJoinLinks('m-1', [$seat])[0];
        $this->assertSame('Amara Obi', $link->seatName);
        $this->assertSame('Interpreter', $link->seatLabel);

        $rotated = $fake->rotateJoinLinks('m-1', [['audience' => 'seat', 'person' => 's-1', 'per_person' => true]])[0];
        $this->assertSame('Interpreter', $rotated->seatLabel);

        $round = \Shirahcan\VideoClient\JoinLink::fromArray($link->toArray());
        $this->assertSame('Amara Obi', $round->seatName);
        $this->assertNull(\Shirahcan\VideoClient\JoinLink::fromArray(['token' => 't'])->seatName);
    }
}
