<?php

namespace Shirahcan\VideoClient;

/**
 * What a product may ask video-service. Type-hint THIS, so tests can bind
 * {@see FakeVideoClient} without touching a socket.
 */
interface VideoClient
{
    /** Create (or get back) the room for one of this product's things. Idempotent per ref. */
    public function createRoom(string $externalRef, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt, array $options = []): VideoRoom;

    public function room(string $name): VideoRoom;

    public function rescheduleRoom(string $name, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt): VideoRoom;

    /** Set the room's expiry to an exact moment (a host's extension, or closing it now). */
    public function setExpiry(string $name, \DateTimeInterface $expiresAt): VideoRoom;

    /**
     * Heal one room before (or while) someone enters it: rebuild under the same name if Daily
     * lost it, move an exp that ends too early, restore knocking. `$joinableUntil` is the
     * product's own close (host extension included) so a repair never shortens the call;
     * `$revive` rebuilds a room deleted by a cancel the product has undone. Any change drops
     * the room's cached tokens, so the next token() mints afresh. `$openNow` is the product's
     * word that someone should be able to enter NOW (a room Daily still holds shut is opened).
     *
     * @return array{room: VideoRoom, issues: array<int, string>, actions: array<int, string>}
     */
    public function repairRoom(string $name, ?\DateTimeInterface $joinableUntil = null, bool $revive = false, bool $openNow = false, ?string $person = null, ?string $linkId = null): array;

    /**
     * The host ENDED the call: everyone in it is removed now and the room admits nobody again
     * (no token, no repair). Idempotent. `$endedBy` is the product's id for who ended it.
     */
    public function endRoom(string $name, ?string $endedBy = null): VideoRoom;

    /**
     * The shared idle rule: end a HELD call (2+ identified people joined) that everyone left
     * at least `$idleMinutes` ago. Null = the service's own number (the same for every
     * product, config video-service.idle_end). The product decides when to ask.
     *
     * @return array{ended: bool, reason: string}
     */
    public function endIfIdle(string $name, ?int $idleMinutes = null): array;

    /** Where this call's transcript is (not transcribed, in the call, preparing, ready, overdue). */
    public function transcriptStatus(string $roomName): VideoTranscriptStatus;

    /** Whether the call is being transcribed NOW, and who is in it (0.24.0). */
    public function liveTranscription(string $roomName): VideoLiveTranscription;

    /**
     * A person (an admin, the host) starts the call's transcription now (0.24.0). Throws
     * VideoRequestRejected with the service's reason (`nobody_in_call`, `room_closed`,
     * `daily_rejected`) when it cannot; a running transcription is returned unchanged.
     */
    public function startTranscription(string $roomName): VideoLiveTranscription;

    /** Idempotent: deleting an already-deleted room succeeds. */
    public function deleteRoom(string $name): void;

    /** Register a room that already exists on Daily (cutover backfill). */
    public function adoptRoom(string $name, string $externalRef, array $window = []): VideoRoom;

    /**
     * The ONLY way to get a joinable URL: always carries its token. `$transcribeCall` says this
     * CALL is to be transcribed whoever joins (any participant's token may carry it): the service
     * then starts transcription on the first join instead of waiting for the host (0.23.0).
     * `$pipUi`: show (true) or hide (false) Daily Prebuilt's float button in the room; null leaves
     * the room as it is. A room property, applied by the service only when it differs (0.26.0).
     */
    public function token(string $roomName, ?string $participantId, string $displayName, bool $isOwner, ?\DateTimeInterface $expiresAt = null, bool $autoStartTranscription = false, bool $hidden = false, bool $transcribeCall = false, ?bool $pipUi = null): VideoToken;

    /**
     * A host removed this participant from the call (the product has ejected them from Daily). From
     * now on `token()` answers them with `knock`: the bare room, so they can only ask to join.
     */
    public function removeParticipant(string $roomName, string $participantId): void;

    /** The call-state contract (V16). No Daily call behind it: safe to poll. */
    public function state(string $roomName): VideoCallState;

    /** Who joined, from Daily's session record. Throws when Daily cannot answer. */
    public function attendance(string $roomName): VideoAttendance;

    /**
     * Was the call held: the shared rule, judged from the SERVICE'S own evidence (Daily's
     * record, Daily's participant webhooks, relayed heartbeats). The product only says who is
     * on which side.
     *
     * @param  array<int, string>  $hosts
     * @param  array<int, string>  $guests
     */
    public function verdict(string $roomName, array $hosts, array $guests): VideoVerdict;

    /**
     * Relay one in-call heartbeat from the product's call page (the browser cannot reach the
     * service). The service keeps it as its own witness for the verdict.
     */
    public function presence(string $roomName, string $participantId, ?\DateTimeInterface $at = null): void;

    /**
     * What a call page saw, by the call's ref, with or without a room on the service (an own Zoom
     * or Meet link has none). A leave is kept, so the service can say whether the call is live.
     *
     * @param 'join'|'heartbeat'|'leave' $kind
     */
    public function callPresence(string $callRef, string $participantId, string $kind = 'heartbeat', ?\DateTimeInterface $at = null): void;

    /**
     * The same signal from ONE device (call continuity), answering what that device should know:
     * `elsewhere` (this person is in the call on another device, since when) and `superseded` (another
     * device took the call from this one). `check` records nothing; `$takeOver` on a join moves the call here.
     *
     * @param 'join'|'heartbeat'|'leave'|'check' $kind
     * @return array{elsewhere: ?array{since: string}, superseded: bool}
     */
    public function callPresenceFromDevice(string $callRef, string $participantId, string $kind, string $deviceId, bool $takeOver = false, ?\DateTimeInterface $at = null): array;

    /**
     * What the service saw of each call: first joined, last seen, ended, live now, who.
     *
     * @param array<int, string> $callRefs
     * @return array<string, VideoCallSummary> by ref (a ref nobody was seen in is a summary with nothing)
     */
    public function callSummaries(array $callRefs): array;

    /**
     * Was the call held, by its ref: the room's verdict when it has one, else judged on the ref's
     * presence once `$endsAt` plus the after-window has passed. The same rule either way. With
     * `$together`, a call both sides came to but never at the same time is VideoVerdict::APART.
     *
     * @param array<int, string> $hosts
     * @param array<int, string> $guests
     */
    public function callVerdict(string $callRef, array $hosts, array $guests, \DateTimeInterface $endsAt, bool $together = false): VideoVerdict;

    /** @return array<int, VideoTranscript> */
    public function transcripts(string $roomName): array;

    public function transcript(string $transcriptId): VideoTranscript;

    /**
     * A call's transcripts as the service KEEPS them (owner 2026-10-09), newest first. The call
     * reference is the product's booking id, or its own reference for a call never booked.
     *
     * @return array<int, CallTranscript>
     */
    public function callTranscripts(string $callRef): array;

    /** A person's transcript for a call (held elsewhere, or whose capture failed). */
    public function supplyTranscript(string $callRef, string $text, ?string $language = null, ?string $suppliedBy = null): CallTranscript;

    /**
     * Move a transcript the product already held into the service, as it was. `$transcript`:
     * external_id (required, the idempotency key), source, status, and optionally session_id,
     * language, duration_seconds, text, vtt, clean_text, clean_generated_at, supplied_by,
     * supplied_at, created_at.
     */
    public function importTranscript(string $callRef, array $transcript): CallTranscript;

    /** Save (or clear, with null) the product's cleaned text on a kept transcript. */
    public function saveCleanText(string $transcriptId, ?string $cleanText): CallTranscript;

    /** Delete every transcript of a call, here and on Daily (the call itself stays). Returns how many. */
    public function deleteTranscripts(string $callRef): int;

    /**
     * Report that somebody could not get into a call. `$issue`: category (call|device), kind,
     * and optionally device, outcome, browser, message, person, link_id, occurred_at.
     */
    public function reportJoinIssue(string $callRef, array $issue): CallJoinIssue;

    /** @return array<int, CallJoinIssue> newest first */
    public function joinIssues(string $callRef): array;

    /**
     * What the call went through, person by person: visits, rejoins, and Daily's measurements of each visit. Read on
     * demand (an admin asked); throws RoomNotFound for a call with no room, and a service error when Daily cannot
     * list the visits (never "nobody came").
     */
    public function callSessions(string $callRef): VideoCallSessions;

    /**
     * The call's active join links (plan C1a), one per audience.
     *
     * @return array<int, JoinLink>
     */
    public function joinLinks(string $callRef): array;

    /**
     * Make sure each audience has an active link; an existing one is kept (idempotent).
     * `per_person: true` keeps one link per (audience, person), for several invited people.
     *
     * @param  array<int, array{audience: string, person?: ?string, per_person?: bool, seat_name?: ?string, seat_label?: ?string}>  $audiences (a seat: one named person with no account, and what they are to the call)
     * @return array<int, JoinLink>
     */
    public function issueJoinLinks(string $callRef, array $audiences): array;

    /**
     * A fresh link per audience; the one replaced is revoked as rescheduled and points at it.
     *
     * @param  array<int, array{audience: string, person?: ?string}>  $audiences
     * @return array<int, JoinLink>
     */
    public function rotateJoinLinks(string $callRef, array $audiences): array;

    /** Every active link of the call stops working. Returns how many were revoked. */
    public function revokeJoinLinks(string $callRef, string $reason = 'manual'): int;

    /** Which call and side a link opens; null when it is not this product's link. */
    public function resolveJoinLink(string $token): ?JoinLink;

    /** Move a link the product already emailed, with the same token (idempotent). */
    public function importJoinLink(string $callRef, array $link): JoinLink;

    /**
     * Ask to join by an active join link, under the name typed (plan M7j). Null when the link
     * does not open a call any more.
     */
    public function askToJoin(string $token, string $name): ?JoinRequest;

    /** Where a request stands; null when it is not this product's. */
    public function joinRequest(string $id): ?JoinRequest;

    /** @return array<int, JoinRequest> who is waiting on the call now, oldest first */
    public function joinRequests(string $callRef): array;

    /** The host's answer. Throws VideoRequestRejected when it was already answered or expired. */
    public function decideJoinRequest(string $id, bool $admit, ?string $actor = null): JoinRequest;

    /** The call's room, asked for by the call; null while it has none. */
    public function roomForCall(string $callRef): ?VideoRoom;

    /**
     * Rename a call: its room, transcripts, join issues and links move together.
     *
     * @return array{rooms: int, transcripts: int, issues: int, links: int}
     */
    public function rekeyCall(string $fromRef, string $toRef): array;

    public function usage(?string $month = null): VideoUsageReport;

    /**
     * The calling product's own billed sessions and transcripts since a moment, newest first.
     *
     * @return array<int, VideoUsageSession>
     */
    public function usageSessions(?\DateTimeInterface $since = null, int $limit = 200): array;

    /** The call rules' numbers (window, idle end, extension, transcript wait), shared by every product. */
    public function policy(): VideoPolicy;

    /** @return array{audited: int, findings: array<int, array>} */
    public function roomHealth(): array;

    /**
     * Forget everything the service holds about one of this product's calls: transcripts (on Daily
     * too), rooms, presence, join links, join issues and raw events. Idempotent.
     *
     * @return array<string, int> what was removed, by kind
     */
    public function deleteCall(string $callRef): array;

    /** @return array{transcript_days: ?int, max_days: int, updated_by: ?string, updated_at: ?string} */
    public function retentionPolicy(): array;

    /**
     * How long this product's call transcripts are kept (null = keep). The product's admin decides.
     *
     * @return array{transcript_days: ?int, max_days: int, updated_by: ?string, updated_at: ?string}
     */
    public function setRetentionPolicy(?int $transcriptDays, ?string $updatedBy = null): array;

    // Test walks. A room created with `is_test => true` in createRoom's options is simulated by the service (no
    // Daily call); these act on such rooms only, and only where the service allows testing.

    /**
     * A copy of this client whose calls carry a test walk's clock (`X-Qa-Clock`). The service honours it for a
     * request about one of your test rooms; null is real time.
     */
    public function withClock(?int $unixSeconds): static;

    /**
     * Simulate what happened in a test call, through the service's real webhook handling.
     *
     * @param  'joined'|'left'|'ended'|'transcription_started'|'transcription_failed'  $type
     * @param  array{participant_id?: string, name?: string, is_owner?: bool}  $person  who joined or left
     * @param  ?int  $at  unix seconds; default the walk's (or real) now
     */
    public function testEvent(string $roomName, string $type, array $person = [], ?int $at = null, ?string $error = null): array;

    /**
     * A test call's transcript, scripted with no AI: a library script by name (consultation, short-call, one-sided,
     * empty, long) or your own lines `[{speaker: 'host'|'guest'|<a name>, text, at?}]`.
     *
     * @param  array{host?: string, guest?: string}  $names  who host and guest are, when nobody joined
     * @return array{type: string, transcript_id: string}
     */
    public function testTranscript(string $roomName, string|array $script, array $names = []): array;

    /**
     * Something a person did inside a TEST call (owner 2026-12-17): `chat` (data.text), `reaction` (data.emoji),
     * `hand_up`, `hand_down`, `mute`, `unmute`, `doc_ask` / `doc_received` (data.id, data.title). Kept in the room's
     * activity log so every browser on the call, and a walk acting as someone, sees it. A real room answers 404.
     *
     * @param  array{text?: string, emoji?: string, id?: string, title?: string}  $data
     * @return array{seq: int, at: string, kind: string, from: string, from_name: ?string, to: ?string, data: array<string, string>}
     */
    public function testActivity(string $roomName, string $kind, string $from, ?string $fromName = null, ?string $to = null, array $data = []): array;

    /**
     * What happened in a TEST call after `$after` (at most 200 entries), and the latest sequence number.
     *
     * @return array{entries: list<array<string, mixed>>, latest: int}
     */
    public function testActivityFeed(string $roomName, int $after = 0): array;

    /**
     * Run what the minute call sweep would have done by `$to` on the walk's clock, over these test calls only.
     *
     * @param  list<string>  $callRefs  your refs (each room's external_ref)
     */
    public function testTick(int $to, array $callRefs): array;
}
