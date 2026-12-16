<?php

namespace Shirahcan\VideoClient;

/**
 * What a call went through, person by person (video-service GET /v1/calls/{ref}/sessions): every visit, how often a
 * person left and came back, and Daily's own measurements of each visit (packet loss, round trip, bitrate) with its
 * error lines. Read on demand, never stored.
 *
 * ⚠ `quality` "unknown" means NOT MEASURED (a test call, or Daily kept no samples), never "good".
 *
 * people: list of {user_id: ?string, name: ?string (only for someone who joined with no user id), rejoins: int,
 *   worst_quality: good|fair|poor|unknown, visits: list of {session, joined_at, left_at, seconds, quality,
 *   packet_loss_max_pct: ?float, round_trip_max_ms: ?int, receive_kbps_min: ?int, send_kbps_min: ?int,
 *   errors: list of {at: ?string, message: string}}}
 */
final class VideoCallSessions
{
    /**
     * @param  list<array{id: string, started_at: ?string, ongoing: bool, measured: bool}>  $sessions
     * @param  list<array<string, mixed>>  $people
     */
    public function __construct(
        public readonly string $callRef,
        public readonly bool $isTest,
        public readonly int $rooms,
        public readonly array $sessions,
        public readonly array $people,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['call_ref'] ?? ''),
            (bool) ($data['is_test'] ?? false),
            (int) ($data['rooms'] ?? 0),
            array_values((array) ($data['sessions'] ?? [])),
            array_values((array) ($data['people'] ?? [])),
        );
    }

    /** One person's row by the user id the product put in their call token, or null. */
    public function person(string $userId): ?array
    {
        foreach ($this->people as $p) {
            if (($p['user_id'] ?? null) === $userId) {
                return $p;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return ['call_ref' => $this->callRef, 'is_test' => $this->isTest, 'rooms' => $this->rooms, 'sessions' => $this->sessions, 'people' => $this->people];
    }
}
