<?php

namespace Shirahcan\VideoClient;

use Shirahcan\VideoClient\Exceptions\RoomNotFound;
use Shirahcan\VideoClient\Exceptions\VideoServiceException;

/**
 * In-memory stand-in for tests. Rooms behave like the service's (idempotent create per
 * ref, 404 for an unknown name, no URL without a token); anything can be made to fail
 * with {@see failNext()}. Every call is recorded in {@see $calls}.
 */
class FakeVideoClient implements VideoClient
{
    /** @var array<int, array{0: string, 1: array}> */
    public array $calls = [];

    /** @var array<string, VideoRoom> by name */
    public array $rooms = [];

    /** @var array<string, VideoTranscript> by id */
    public array $transcriptsById = [];

    /** @var array<int, array{raw: string, headers: array}> */
    /** @var list<string> call refs forgotten through deleteCall() */
    public array $deletedCalls = [];

    public ?int $transcriptDays = null;

    public ?VideoUsageReport $usageReport = null;

    /** @var array<int, VideoServiceException> */
    private array $failures = [];

    public function __construct(private string $product = 'portify', private string $domain = 'shirah') {}

    /** @var ?int The walk clock the last withClock() carried (a test can assert it was sent). */
    public ?int $clock = null;

    /** @var list<array{room: string, type: string, person: array, at: ?int, error: ?string}> simulated test-call events */
    public array $testEvents = [];

    /** @var list<array{room: string, script: string|array, names: array, transcript_id: string}> */
    public array $testTranscripts = [];

    /** @var list<array{to: int, call_refs: list<string>}> */
    public array $testTicks = [];

    public function withClock(?int $unixSeconds): static
    {
        // The fake shares its state with the copy, so the same object carries the clock.
        $this->clock = $unixSeconds;

        return $this;
    }

    public function testEvent(string $roomName, string $type, array $person = [], ?int $at = null, ?string $error = null): array
    {
        $this->record('testEvent', compact('roomName', 'type', 'person', 'at', 'error'));
        $this->rooms[$roomName] ?? throw new RoomNotFound('No such test room for this product.', 'room_not_found', 404);
        $this->testEvents[] = ['room' => $roomName, 'type' => $type, 'person' => $person, 'at' => $at, 'error' => $error];

        return ['type' => $type, 'duplicate' => false];
    }

    public function testTranscript(string $roomName, string|array $script, array $names = []): array
    {
        $this->record('testTranscript', compact('roomName', 'script', 'names'));
        $this->rooms[$roomName] ?? throw new RoomNotFound('No such test room for this product.', 'room_not_found', 404);
        $id = 'sim-transcript-'.substr(md5($roomName.count($this->testTranscripts)), 0, 12);
        $this->testTranscripts[] = ['room' => $roomName, 'script' => $script, 'names' => $names, 'transcript_id' => $id];

        return ['type' => 'transcript.ready-to-download', 'transcript_id' => $id];
    }

    /** The activity log of each test room, as the service keeps it. @var array<string, list<array<string, mixed>>> */
    public array $testActivityLog = [];

    public function testActivity(string $roomName, string $kind, string $from, ?string $fromName = null, ?string $to = null, array $data = []): array
    {
        $this->record('testActivity', compact('roomName', 'kind', 'from', 'fromName', 'to', 'data'));
        $this->rooms[$roomName] ?? throw new RoomNotFound('No such test room for this product.', 'room_not_found', 404);
        $entry = ['seq' => count($this->testActivityLog[$roomName] ?? []) + 1, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'kind' => $kind,
            'from' => $from, 'from_name' => $fromName, 'to' => $to, 'data' => $data];
        $this->testActivityLog[$roomName][] = $entry;

        return $entry;
    }

    public function testActivityFeed(string $roomName, int $after = 0): array
    {
        $this->record('testActivityFeed', compact('roomName', 'after'));
        $this->rooms[$roomName] ?? throw new RoomNotFound('No such test room for this product.', 'room_not_found', 404);
        $log = $this->testActivityLog[$roomName] ?? [];

        return ['entries' => array_values(array_filter($log, fn ($e) => $e['seq'] > $after)), 'latest' => count($log)];
    }

    public function testTick(int $to, array $callRefs): array
    {
        $this->record('testTick', compact('to', 'callRefs'));
        $this->testTicks[] = ['to' => $to, 'call_refs' => array_values($callRefs)];

        return ['rooms' => count($callRefs), 'calls' => [], 'transcription' => [], 'at' => gmdate('Y-m-d\TH:i:s\Z', $to)];
    }

    /** The next call (of any kind) throws this. Queue several to fail several. */
    public function failNext(VideoServiceException $e): static
    {
        $this->failures[] = $e;

        return $this;
    }

    public function createRoom(string $externalRef, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt, array $options = []): VideoRoom
    {
        $this->record('createRoom', compact('externalRef', 'options'));

        foreach ($this->rooms as $room) {
            if ($room->externalRef === $externalRef && $room->status === 'active') {
                return $room;
            }
        }

        $name = $this->product.'-test-'.substr(md5($externalRef), 0, 12);

        return $this->rooms[$name] = new VideoRoom($name, $externalRef, $this->domain, 'active', $startsAt->format(DATE_ATOM), $endsAt->format(DATE_ATOM));
    }

    public function room(string $name): VideoRoom
    {
        $this->record('room', compact('name'));

        return $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
    }

    public function rescheduleRoom(string $name, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt): VideoRoom
    {
        $this->record('rescheduleRoom', compact('name'));
        $room = $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);

        return $this->rooms[$name] = new VideoRoom($name, $room->externalRef, $room->domain, $room->status, $startsAt->format(DATE_ATOM), $endsAt->format(DATE_ATOM));
    }

    public function setExpiry(string $name, \DateTimeInterface $expiresAt): VideoRoom
    {
        $this->record('setExpiry', ['name' => $name, 'expiresAt' => $expiresAt->format(DATE_ATOM)]);
        $room = $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);

        return $this->rooms[$name] = new VideoRoom($name, $room->externalRef, $room->domain, $room->status, $room->startsAt, $room->endsAt, $expiresAt->format(DATE_ATOM), $room->adopted);
    }

    public function repairRoom(string $name, ?\DateTimeInterface $joinableUntil = null, bool $revive = false, bool $openNow = false, ?string $person = null, ?string $linkId = null): array
    {
        $this->record('repairRoom', compact('name', 'joinableUntil', 'revive', 'openNow', 'person', 'linkId'));
        $room = $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);

        return ['room' => $room, 'issues' => [], 'actions' => []];
    }

    public function deleteRoom(string $name): void
    {
        $this->record('deleteRoom', compact('name'));
        if (isset($this->rooms[$name])) {
            $r = $this->rooms[$name];
            $this->rooms[$name] = new VideoRoom($name, $r->externalRef, $r->domain, 'deleted', $r->startsAt, $r->endsAt);
        }
    }

    public function adoptRoom(string $name, string $externalRef, array $window = []): VideoRoom
    {
        $this->record('adoptRoom', compact('name', 'externalRef'));

        return $this->rooms[$name] ??= new VideoRoom($name, $externalRef, $window['domain'] ?? $this->domain, 'active', $window['starts_at'] ?? null, $window['ends_at'] ?? null, null, true);
    }

    public function endRoom(string $name, ?string $endedBy = null): VideoRoom
    {
        $this->record('endRoom', compact('name', 'endedBy'));
        $r = $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        if ($r->isEnded()) {
            return $r;
        }

        return $this->rooms[$name] = new VideoRoom($name, $r->externalRef, $r->domain, $r->status, $r->startsAt, $r->endsAt, $r->expiresAt, $r->adopted, date(DATE_ATOM));
    }

    /** What endIfIdle() answers by room name; absent = not idle ('recently_left'). @var array<string, bool> */
    public array $idleRooms = [];

    public function endIfIdle(string $name, ?int $idleMinutes = null): array
    {
        $this->record('endIfIdle', compact('name', 'idleMinutes'));
        $r = $this->rooms[$name] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        if ($r->isEnded()) {
            return ['ended' => true, 'reason' => 'already_ended'];
        }
        if (! ($this->idleRooms[$name] ?? false)) {
            return ['ended' => false, 'reason' => 'recently_left'];
        }
        $this->endRoom($name, 'idle');

        return ['ended' => true, 'reason' => 'idle'];
    }

    public function token(string $roomName, ?string $participantId, string $displayName, bool $isOwner, ?\DateTimeInterface $expiresAt = null, bool $autoStartTranscription = false, bool $hidden = false, bool $transcribeCall = false, ?bool $pipUi = null): VideoToken
    {
        $this->record('token', compact('roomName', 'participantId', 'displayName', 'isOwner', 'expiresAt', 'autoStartTranscription', 'hidden', 'transcribeCall', 'pipUi'));
        $room = $this->rooms[$roomName] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        if ($room->isEnded()) {
            throw new Exceptions\VideoRequestRejected('The host has ended this call.', 'room_ended', 409);
        }

        if ($participantId !== null && in_array($participantId, $this->removed[$roomName] ?? [], true)) {
            return new VideoToken('', "https://{$room->domain}.daily.co/{$roomName}", ($expiresAt ?? new \DateTimeImmutable('+2 hours'))->format(DATE_ATOM), null, true);
        }

        $token = 'tok-'.substr(md5($roomName.'|'.$participantId.'|'.(int) $isOwner.'|'.(int) $hidden), 0, 16);

        return new VideoToken($token, "https://{$room->domain}.daily.co/{$roomName}?t={$token}", ($expiresAt ?? new \DateTimeImmutable('+2 hours'))->format(DATE_ATOM));
    }

    public function state(string $roomName): VideoCallState
    {
        $this->record('state', compact('roomName'));
        $room = $this->rooms[$roomName] ?? throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);

        return new VideoCallState(
            $room->status === 'deleted' ? 'cancelled' : ($room->isEnded() ? 'closed' : 'open'),
            null, $room->startsAt, $room->endsAt, $room->expiresAt, date(DATE_ATOM), false,
        );
    }

    /**
     * What attendance() answers, by room name: the participant ids that joined. A room
     * that exists but is absent here was empty.
     *
     * @var array<string, array<int, string>>
     */
    public array $attendanceByRoom = [];

    /**
     * When the last person left, by room name (attendance()'s `lastLeftAt`); a room listed
     * in $ongoingRooms reads as still in a call.
     *
     * @var array<string, string>
     */
    public array $lastLeftByRoom = [];

    /** @var array<int, string> */
    public array $ongoingRooms = [];

    /** What verdict() answers by room name; absent = 'not_yet'. @var array<string, VideoVerdict> */
    public array $verdicts = [];

    public function verdict(string $roomName, array $hosts, array $guests): VideoVerdict
    {
        $this->record('verdict', compact('roomName', 'hosts', 'guests'));

        return $this->verdicts[$roomName] ?? new VideoVerdict(VideoVerdict::NOT_YET);
    }

    /** Heartbeats relayed, as [room, participant]. @var array<int, array{0: string, 1: string}> */
    public array $presence = [];

    public function presence(string $roomName, string $participantId, ?\DateTimeInterface $at = null): void
    {
        $this->record('presence', compact('roomName', 'participantId'));
        $this->presence[] = [$roomName, $participantId];
    }

    /** Call-page signals by ref, as [ref, participant, kind, at]. @var array<int, array{0: string, 1: string, 2: string, 3: string}> */
    public array $callPresence = [];

    /** Verdicts to answer by call ref; unset = judged from $callPresence by the service's rule. @var array<string, VideoVerdict> */
    public array $callVerdicts = [];

    public function callPresence(string $callRef, string $participantId, string $kind = 'heartbeat', ?\DateTimeInterface $at = null): void
    {
        $this->record('callPresence', compact('callRef', 'participantId', 'kind'));
        $this->callPresence[] = [$callRef, $participantId, $kind, ($at ?? new \DateTimeImmutable())->format(DATE_ATOM)];
    }

    /** What the next device signal answers, set by a test. @var array{elsewhere: ?array{since: string}, superseded: bool} */
    public array $deviceAnswer = ['elsewhere' => null, 'superseded' => false];

    public function callPresenceFromDevice(string $callRef, string $participantId, string $kind, string $deviceId, bool $takeOver = false, ?\DateTimeInterface $at = null): array
    {
        $this->record('callPresenceFromDevice', compact('callRef', 'participantId', 'kind', 'deviceId', 'takeOver'));
        if ($kind !== 'check') {
            $this->callPresence[] = [$callRef, $participantId, $kind, ($at ?? new \DateTimeImmutable())->format(DATE_ATOM)];
        }

        return $this->deviceAnswer;
    }

    public function callSummaries(array $callRefs): array
    {
        $this->record('callSummaries', compact('callRefs'));
        $now = new \DateTimeImmutable();
        $out = [];
        foreach (array_values(array_unique(array_map('strval', $callRefs))) as $ref) {
            $rows = array_values(array_filter($this->callPresence, fn ($p) => $p[0] === $ref));
            if ($rows === []) {
                // As the service: a call nobody has joined still names its room when it has one.
                $named = null;
                foreach ($this->rooms as $r) {
                    if ($r->externalRef === $ref) {
                        $named = $r;
                    }
                }
                $out[$ref] = $named === null ? VideoCallSummary::none($ref)
                    : new VideoCallSummary($ref, $named->name, null, null, $named->endedAt ?? null, false, [], []);

                continue;
            }
            $seen = array_filter($rows, fn ($p) => $p[2] !== 'leave');
            $first = $seen === [] ? null : min(array_map(fn ($p) => $p[3], $seen));
            $last = $seen === [] ? null : max(array_map(fn ($p) => $p[3], $seen));
            $live = false;
            $inNow = [];
            foreach (array_unique(array_map(fn ($p) => $p[1], $rows)) as $who) {
                $mine = array_values(array_filter($rows, fn ($p) => $p[1] === $who));
                $latest = end($mine);
                if ($latest[2] !== 'leave' && $now->getTimestamp() - (new \DateTimeImmutable($latest[3]))->getTimestamp() <= 150) {
                    $live = true;
                    $inNow[] = (string) $who;
                }
            }
            $room = null;
            foreach ($this->rooms as $r) {
                if ($r->externalRef === $ref) {
                    $room = $r;
                }
            }
            $ended = ($room?->endedAt ?? null) !== null;
            $out[$ref] = new VideoCallSummary($ref, $room?->name, $first, $last, $room?->endedAt ?? null, $live && ! $ended,
                array_values(array_unique(array_map(fn ($p) => $p[1], $seen))), $ended ? [] : $inNow);
        }

        return $out;
    }

    public function callVerdict(string $callRef, array $hosts, array $guests, \DateTimeInterface $endsAt, bool $together = false): VideoVerdict
    {
        $this->record('callVerdict', compact('callRef', 'hosts', 'guests', 'together'));
        if (isset($this->callVerdicts[$callRef])) {
            return $this->callVerdicts[$callRef];
        }
        // The service's rule (video-service CallState): a call whose room a host ENDED is closed now
        // and judged at once; otherwise it is judged once its room closes (end + after-window).
        $ended = false;
        foreach ($this->rooms as $r) {
            if ($r->externalRef === $callRef && $r->isEnded()) {
                $ended = true;
            }
        }
        if (! $ended && (new \DateTimeImmutable())->getTimestamp() < $endsAt->getTimestamp() + 30 * 60) {
            return new VideoVerdict(VideoVerdict::NOT_YET);
        }
        $present = $this->callSummaries([$callRef])[$callRef]->present;
        $hostCame = array_intersect($hosts, $present) !== [];
        $guestCame = $guests === [] ? $hostCame : array_intersect($guests, $present) !== [];

        if ($together && $hostCame && $guestCame && $guests !== [] && ! $this->overlapped($callRef, $hosts, $guests)) {
            return new VideoVerdict(VideoVerdict::APART, $present);
        }

        return new VideoVerdict(match (true) {
            $hostCame && $guestCame => VideoVerdict::HELD,
            $hostCame => VideoVerdict::GUEST_ABSENT,
            $guestCame => VideoVerdict::HOST_ABSENT,
            default => VideoVerdict::NOBODY,
        }, $present);
    }

    /** Whether a host and a guest were in the call at once, from the signals (each person's first to last). */
    private function overlapped(string $callRef, array $hosts, array $guests): bool
    {
        $span = function (string $who) use ($callRef): ?array {
            $at = array_map(fn ($p) => (new \DateTimeImmutable($p[3]))->getTimestamp(),
                array_filter($this->callPresence, fn ($p) => $p[0] === $callRef && $p[1] === $who));

            return $at === [] ? null : [min($at), max($at)];
        };
        foreach ($hosts as $h) {
            foreach ($guests as $g) {
                [$a, $b] = [$span((string) $h), $span((string) $g)];
                if ($a !== null && $b !== null && $a[0] < $b[1] && $b[0] < $a[1]) {
                    return true;
                }
            }
        }

        return false;
    }

    public function attendance(string $roomName): VideoAttendance
    {
        $this->record('attendance', compact('roomName'));
        if (! isset($this->rooms[$roomName])) {
            throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        }

        $ids = $this->attendanceByRoom[$roomName] ?? [];

        $ongoing = in_array($roomName, $this->ongoingRooms, true);

        return new VideoAttendance($roomName, $ids === [] ? 0 : 1, $ongoing, 0, array_fill_keys(
            $ids,
            ['first_joined_at' => date(DATE_ATOM), 'seconds' => 600],
        ), $ongoing ? null : ($this->lastLeftByRoom[$roomName] ?? null));
    }

    public function transcripts(string $roomName): array
    {
        $this->record('transcripts', compact('roomName'));

        return array_values(array_filter($this->transcriptsById, fn (VideoTranscript $t) => $t->room === $roomName));
    }

    /** What transcriptStatus() answers by room name; absent = not_started. @var array<string, VideoTranscriptStatus> */
    public array $transcriptStatusByRoom = [];

    public function transcriptStatus(string $roomName): VideoTranscriptStatus
    {
        $this->record('transcriptStatus', compact('roomName'));
        if (! isset($this->rooms[$roomName])) {
            throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        }

        return $this->transcriptStatusByRoom[$roomName]
            ?? new VideoTranscriptStatus(VideoTranscriptStatus::NOT_STARTED, true, null, null, [], 60);
    }

    /** What liveTranscription() answers, by room name (default: open, nobody in, not running). @var array<string, VideoLiveTranscription> */
    public array $liveTranscriptionByRoom = [];

    public function liveTranscription(string $roomName): VideoLiveTranscription
    {
        $this->record('liveTranscription', compact('roomName'));
        if (! isset($this->rooms[$roomName])) {
            throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        }

        return $this->liveTranscriptionByRoom[$roomName] ?? new VideoLiveTranscription(true, false, null, null, 0, [], true);
    }

    /** As the service: refused for an empty or closed room, unchanged when running, else running. */
    public function startTranscription(string $roomName): VideoLiveTranscription
    {
        $live = $this->liveTranscription($roomName);
        $this->record('startTranscription', compact('roomName'));
        if ($live->running) {
            return $live;
        }
        if (! $live->open) {
            throw new Exceptions\VideoRequestRejected('This call has closed, so there is nothing to transcribe now.', 'room_closed', 409);
        }
        if ($live->present === []) {
            throw new Exceptions\VideoRequestRejected('Nobody is in the call yet. Transcription starts as soon as someone joins.', 'nobody_in_call', 409);
        }

        return $this->liveTranscriptionByRoom[$roomName] = new VideoLiveTranscription(true, true, date(DATE_ATOM), null, $live->attempts + 1, $live->present, true);
    }

    public function transcript(string $transcriptId): VideoTranscript
    {
        $this->record('transcript', compact('transcriptId'));

        return $this->transcriptsById[$transcriptId] ?? throw new RoomNotFound('No such transcript for this product.', 'transcript_not_found', 404);
    }

    /** Kept transcripts by id (callTranscripts reads these). @var array<string, CallTranscript> */
    public array $callTranscriptsById = [];

    /** Reported join issues, in order. @var array<int, CallJoinIssue> */
    public array $joinIssuesList = [];

    /** Test helper: the service has captured this transcript for a call. */
    public function captured(string $callRef, string $text, array $extra = []): CallTranscript
    {
        $id = (string) (count($this->callTranscriptsById) + 1);
        $t = CallTranscript::fromArray($extra + [
            'id' => $id, 'call_ref' => $callRef, 'source' => CallTranscript::CAPTURED, 'status' => 'ready', 'text' => $text,
            'created_at' => date(DATE_ATOM),
        ]);

        // Kept under its own id, so a test that names one can find and update it.
        return $this->callTranscriptsById[$t->id] = $t;
    }

    public function callTranscripts(string $callRef): array
    {
        $this->record('callTranscripts', compact('callRef'));
        $rows = array_values(array_filter($this->callTranscriptsById, fn (CallTranscript $t) => $t->callRef === $callRef));

        return array_reverse($rows);
    }

    public function supplyTranscript(string $callRef, string $text, ?string $language = null, ?string $suppliedBy = null): CallTranscript
    {
        $this->record('supplyTranscript', compact('callRef', 'text', 'language', 'suppliedBy'));
        if (trim($text) === '') {
            throw new VideoServiceException('The transcript has no text.', 'transcript_empty', 422);
        }
        // A still-failed or unfinished row of the same call is replaced (the service's rule).
        $id = null;
        foreach ($this->callTranscriptsById as $k => $t) {
            if ($t->callRef === $callRef && $t->status !== 'ready') {
                $id = $k;
            }
        }
        $id ??= (string) (count($this->callTranscriptsById) + 1);

        return $this->callTranscriptsById[$id] = CallTranscript::fromArray([
            'id' => $id, 'call_ref' => $callRef, 'source' => CallTranscript::SUPPLIED, 'status' => 'ready', 'text' => trim($text),
            'language' => $language, 'supplied_by' => $suppliedBy, 'supplied_at' => date(DATE_ATOM), 'created_at' => date(DATE_ATOM),
        ]);
    }

    public function importTranscript(string $callRef, array $transcript): CallTranscript
    {
        $this->record('importTranscript', compact('callRef', 'transcript'));
        foreach ($this->callTranscriptsById as $t) {
            if ($t->externalId !== null && $t->externalId === ($transcript['external_id'] ?? null)) {
                return $t;
            }
        }
        $id = (string) (count($this->callTranscriptsById) + 1);

        return $this->callTranscriptsById[$id] = CallTranscript::fromArray(['id' => $id, 'call_ref' => $callRef] + $transcript);
    }

    public function saveCleanText(string $transcriptId, ?string $cleanText): CallTranscript
    {
        $this->record('saveCleanText', compact('transcriptId', 'cleanText'));
        $t = $this->callTranscriptsById[$transcriptId] ?? throw new VideoServiceException('No such transcript for this product.', 'transcript_not_found', 404);

        return $this->callTranscriptsById[$transcriptId] = CallTranscript::fromArray([
            'clean_text' => $cleanText,
            'clean_generated_at' => $cleanText === null ? null : date(DATE_ATOM),
        ] + $t->toArray());
    }

    /** @var array<string, array<int, string>> room name => removed participant ids */
    public array $removed = [];

    public function removeParticipant(string $roomName, string $participantId): void
    {
        $this->record('removeParticipant', compact('roomName', 'participantId'));
        if (! isset($this->rooms[$roomName])) {
            throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        }
        $this->removed[$roomName][] = $participantId;
    }

    public function reportJoinIssue(string $callRef, array $issue): CallJoinIssue
    {
        $this->record('reportJoinIssue', compact('callRef', 'issue'));

        return $this->joinIssuesList[] = CallJoinIssue::fromArray($issue + [
            'id' => (string) (count($this->joinIssuesList) + 1), 'call_ref' => $callRef, 'occurred_at' => date(DATE_ATOM),
        ]);
    }

    public function joinIssues(string $callRef): array
    {
        $this->record('joinIssues', compact('callRef'));

        return array_reverse(array_values(array_filter($this->joinIssuesList, fn (CallJoinIssue $i) => $i->callRef === $callRef)));
    }

    /**
     * What callSessions() answers per call ref: set a payload in the service's shape (`people`, `sessions`, ...).
     * A call with a room but no payload set answers no sessions; a call with no room is RoomNotFound, as the service.
     *
     * @var array<string, array>
     */
    public array $callSessionsByRef = [];

    public function callSessions(string $callRef): VideoCallSessions
    {
        $this->record('callSessions', compact('callRef'));
        if (isset($this->callSessionsByRef[$callRef])) {
            return VideoCallSessions::fromArray($this->callSessionsByRef[$callRef] + ['call_ref' => $callRef]);
        }
        $rooms = array_filter($this->rooms, fn (VideoRoom $r) => $r->externalRef === $callRef);
        if ($rooms === []) {
            throw new RoomNotFound('No such room for this product.', 'room_not_found', 404);
        }

        return VideoCallSessions::fromArray(['call_ref' => $callRef, 'rooms' => count($rooms), 'is_test' => (bool) array_filter($rooms, fn (VideoRoom $r) => $r->isTest)]);
    }

    /** Every join link ever made, by id (active or not). @var array<string, JoinLink> */
    public array $joinLinksById = [];

    public function joinLinks(string $callRef): array
    {
        $this->record('joinLinks', compact('callRef'));

        return array_values(array_filter($this->joinLinksById, fn (JoinLink $l) => $l->callRef === $callRef && $l->active));
    }

    public function issueJoinLinks(string $callRef, array $audiences): array
    {
        $this->record('issueJoinLinks', compact('callRef', 'audiences'));
        $out = [];
        foreach ($audiences as $a) {
            $active = $this->activeLink($callRef, $a['audience'], $a);
            $out[] = $active ?? $this->mintLink($callRef, $a['audience'], $a['person'] ?? null, $a['seat_name'] ?? null, $a['seat_label'] ?? null);
        }

        return $out;
    }

    public function rotateJoinLinks(string $callRef, array $audiences): array
    {
        $this->record('rotateJoinLinks', compact('callRef', 'audiences'));
        $out = [];
        foreach ($audiences as $a) {
            $old = $this->activeLink($callRef, $a['audience'], $a);
            $new = $this->mintLink($callRef, $a['audience'], $a['person'] ?? null, $a['seat_name'] ?? $old?->seatName, $a['seat_label'] ?? $old?->seatLabel);
            if ($old !== null) {
                $this->joinLinksById[$old->id] = JoinLink::fromArray(['active' => false, 'revoked_reason' => 'rescheduled', 'superseded_by' => $new->id, 'revoked_at' => date(DATE_ATOM)] + $old->toArray());
            }
            $out[] = $new;
        }

        return $out;
    }

    public function revokeJoinLinks(string $callRef, string $reason = 'manual'): int
    {
        $this->record('revokeJoinLinks', compact('callRef', 'reason'));
        $n = 0;
        foreach ($this->joinLinksById as $id => $l) {
            if ($l->callRef === $callRef && $l->active) {
                $this->joinLinksById[$id] = JoinLink::fromArray(['active' => false, 'revoked_reason' => $reason, 'revoked_at' => date(DATE_ATOM)] + $l->toArray());
                $n++;
            }
        }

        return $n;
    }

    public function resolveJoinLink(string $token): ?JoinLink
    {
        $this->record('resolveJoinLink', ['token' => '***']);
        foreach ($this->joinLinksById as $l) {
            if (hash_equals($l->token, $token)) {
                return $l;
            }
        }

        return null;
    }

    public function importJoinLink(string $callRef, array $link): JoinLink
    {
        $this->record('importJoinLink', compact('callRef'));
        $held = $this->resolveJoinLink((string) ($link['token'] ?? ''));

        return $held ?? $this->joinLinksById[$id = 'jl-'.(count($this->joinLinksById) + 1)] = JoinLink::fromArray([
            'id' => $id, 'call_ref' => $callRef, 'active' => empty($link['revoked_at']),
        ] + $link);
    }

    /** Every join request, by id. @var array<string, JoinRequest> */
    public array $joinRequestsById = [];

    public function askToJoin(string $token, string $name): ?JoinRequest
    {
        $this->record('askToJoin', ['token' => '***', 'name' => $name]);
        $link = $this->resolveJoinLink($token);
        if ($link === null || ! $link->active) {
            return null;
        }
        $id = 'jr-'.(count($this->joinRequestsById) + 1);

        return $this->joinRequestsById[$id] = new JoinRequest($id, $link->callRef, trim($name), JoinRequest::WAITING, new \DateTimeImmutable());
    }

    public function joinRequest(string $id): ?JoinRequest
    {
        $this->record('joinRequest', compact('id'));

        return $this->joinRequestsById[$id] ?? null;
    }

    public function joinRequests(string $callRef): array
    {
        $this->record('joinRequests', compact('callRef'));

        return array_values(array_filter($this->joinRequestsById, fn (JoinRequest $r) => $r->callRef === $callRef && $r->status === JoinRequest::WAITING));
    }

    public function decideJoinRequest(string $id, bool $admit, ?string $actor = null): JoinRequest
    {
        $this->record('decideJoinRequest', compact('id', 'admit', 'actor'));
        $r = $this->joinRequestsById[$id] ?? throw new Exceptions\RoomNotFound('No such join request for this product.', 'request_not_found', 404);
        if ($r->status !== JoinRequest::WAITING) {
            throw new Exceptions\VideoRequestRejected('This request was already answered or has expired.', 'request_settled', 409);
        }

        return $this->joinRequestsById[$id] = new JoinRequest($r->id, $r->callRef, $r->name, $admit ? JoinRequest::ADMITTED : JoinRequest::DECLINED, $r->createdAt, new \DateTimeImmutable());
    }

    public function roomForCall(string $callRef): ?VideoRoom
    {
        $this->record('roomForCall', compact('callRef'));
        foreach ($this->rooms as $room) {
            if ($room->externalRef === $callRef) {
                return $room;
            }
        }

        return null;
    }

    public function rekeyCall(string $fromRef, string $toRef): array
    {
        $this->record('rekeyCall', compact('fromRef', 'toRef'));
        $moved = ['rooms' => 0, 'transcripts' => 0, 'issues' => 0, 'links' => 0];
        foreach ($this->rooms as $name => $room) {
            if ($room->externalRef === $fromRef) {
                $this->rooms[$name] = new VideoRoom($room->name, $toRef, $room->domain, $room->status, $room->startsAt, $room->endsAt, $room->expiresAt, $room->adopted, $room->endedAt);
                $moved['rooms']++;
            }
        }
        foreach ($this->callTranscriptsById as $id => $t) {
            if ($t->callRef === $fromRef) {
                $this->callTranscriptsById[$id] = CallTranscript::fromArray(['call_ref' => $toRef] + $t->toArray());
                $moved['transcripts']++;
            }
        }
        foreach ($this->joinIssuesList as $i => $issue) {
            if ($issue->callRef === $fromRef) {
                $this->joinIssuesList[$i] = CallJoinIssue::fromArray(['call_ref' => $toRef] + $issue->toArray());
                $moved['issues']++;
            }
        }
        foreach ($this->joinLinksById as $id => $l) {
            if ($l->callRef === $fromRef) {
                $this->joinLinksById[$id] = JoinLink::fromArray(['call_ref' => $toRef] + $l->toArray());
                $moved['links']++;
            }
        }

        return $moved;
    }

    /** As the service: by audience, or by audience and person when the entry is per_person. */
    private function activeLink(string $callRef, string $audience, ?array $entry = null): ?JoinLink
    {
        $perPerson = ! empty($entry['per_person']);
        foreach ($this->joinLinksById as $l) {
            if ($l->callRef === $callRef && $l->audience === $audience && $l->active
                && (! $perPerson || $l->person === ($entry['person'] ?? null))) {
                return $l;
            }
        }

        return null;
    }

    private function mintLink(string $callRef, string $audience, ?string $person, ?string $seatName = null, ?string $seatLabel = null): JoinLink
    {
        $id = 'jl-'.(count($this->joinLinksById) + 1);

        return $this->joinLinksById[$id] = new JoinLink($id, $callRef, $audience, $person, bin2hex(random_bytes(24)), seatName: $seatName, seatLabel: $seatLabel);
    }

    public function usage(?string $month = null): VideoUsageReport
    {
        $this->record('usage', compact('month'));

        return $this->usageReport ?? new VideoUsageReport(['month' => $month ?? date('Y-m'), 'caller' => $this->product, 'estate' => ['minutes' => ['call' => 0, 'transcription' => 0, 'recording' => 0], 'cost_usd' => 0.0], 'products' => []]);
    }

    /** @var array<int, VideoUsageSession> what usageSessions() answers */
    public array $usageSessions = [];

    public function usageSessions(?\DateTimeInterface $since = null, int $limit = 200): array
    {
        $this->record('usageSessions', ['since' => $since?->format(DATE_ATOM), 'limit' => $limit]);

        return array_slice($this->usageSessions, 0, $limit);
    }

    /** What policy() answers; null = the service's defaults. */
    public ?VideoPolicy $policyAnswer = null;

    public function policy(): VideoPolicy
    {
        $this->record('policy', []);

        return $this->policyAnswer ?? VideoPolicy::fromArray([]);
    }

    public function roomHealth(): array
    {
        $this->record('roomHealth', []);

        return ['audited' => count($this->rooms), 'findings' => []];
    }

    public function deleteTranscripts(string $callRef): int
    {
        $this->record('deleteTranscripts', [$callRef]);
        $n = 0;
        foreach ($this->callTranscriptsById as $id => $t) {
            if ($t->callRef === $callRef) {
                unset($this->callTranscriptsById[$id]);
                $n++;
            }
        }

        return $n;
    }

    public function deleteCall(string $callRef): array
    {
        $this->record('deleteCall', [$callRef]);
        $this->deletedCalls[] = $callRef;
        $rooms = 0;
        foreach ($this->rooms as $name => $room) {
            if (($room->externalRef ?? null) === $callRef) {
                unset($this->rooms[$name]);
                $rooms++;
            }
        }

        return ['transcripts' => 0, 'presence' => 0, 'join_links' => 0, 'join_issues' => 0, 'events' => 0, 'rooms' => $rooms];
    }

    public function retentionPolicy(): array
    {
        $this->record('retentionPolicy', []);

        return ['transcript_days' => $this->transcriptDays, 'max_days' => 3650, 'updated_by' => null, 'updated_at' => null];
    }

    public function setRetentionPolicy(?int $transcriptDays, ?string $updatedBy = null): array
    {
        $this->record('setRetentionPolicy', [$transcriptDays, $updatedBy]);
        $this->transcriptDays = $transcriptDays;

        return ['transcript_days' => $transcriptDays, 'max_days' => 3650, 'updated_by' => $updatedBy, 'updated_at' => null];
    }

    /** How many times a method was called. */
    public function callCount(string $method): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $method));
    }

    private function record(string $method, array $args): void
    {
        $this->calls[] = [$method, $args];

        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }
    }
}
