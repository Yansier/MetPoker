ALTER TABLE rooms ADD COLUMN password_hash TEXT;
ALTER TABLE rooms ADD COLUMN next_config_json TEXT CHECK(next_config_json IS NULL OR json_valid(next_config_json));
ALTER TABLE rooms ADD COLUMN closing_requested INTEGER NOT NULL DEFAULT 0 CHECK(closing_requested IN (0,1));
ALTER TABLE rooms ADD COLUMN last_activity_at INTEGER NOT NULL DEFAULT 0;
ALTER TABLE rooms ADD COLUMN closed_at INTEGER;
ALTER TABLE rooms ADD COLUMN boundary_hand_id TEXT;
ALTER TABLE room_seats ADD COLUMN ready INTEGER NOT NULL DEFAULT 0 CHECK(ready IN (0,1));
ALTER TABLE room_seats ADD COLUMN occupied_order INTEGER CHECK(occupied_order IS NULL OR occupied_order > 0);

CREATE TABLE room_members (
    room_id TEXT NOT NULL REFERENCES rooms(id),
    principal_id TEXT NOT NULL,
    player_id TEXT REFERENCES players(id),
    account_id TEXT REFERENCES accounts(id),
    guest_player_id TEXT REFERENCES guest_players(id),
    joined_at INTEGER NOT NULL,
    PRIMARY KEY (room_id,principal_id),
    CHECK ((player_id IS NOT NULL AND account_id IS NOT NULL AND guest_player_id IS NULL)
        OR (player_id IS NULL AND account_id IS NULL AND guest_player_id IS NOT NULL))
) STRICT;

CREATE TABLE room_pending (
    seq INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id TEXT NOT NULL REFERENCES rooms(id),
    principal_id TEXT NOT NULL,
    session_id TEXT NOT NULL,
    command TEXT NOT NULL,
    payload_json TEXT NOT NULL CHECK(json_valid(payload_json) AND json_type(payload_json)='object'),
    request_id TEXT NOT NULL,
    UNIQUE(room_id,principal_id,request_id)
) STRICT;
CREATE INDEX room_pending_order ON room_pending(room_id,seq);

ALTER TABLE request_dedup ADD COLUMN room_id TEXT REFERENCES rooms(id);
CREATE INDEX dedup_room ON request_dedup(room_id) WHERE room_id IS NOT NULL;

CREATE TABLE ws_tickets (
    ticket_digest TEXT PRIMARY KEY NOT NULL CHECK(length(ticket_digest)=64),
    room_id TEXT NOT NULL REFERENCES rooms(id),
    kind TEXT NOT NULL CHECK(kind IN('authenticated','guest')),
    session_id TEXT NOT NULL,
    principal_id TEXT NOT NULL,
    auth_generation INTEGER,
    expires_at INTEGER NOT NULL,
    consumed_at INTEGER,
    CHECK ((kind='authenticated') = (auth_generation IS NOT NULL))
) STRICT;
CREATE INDEX ws_tickets_expiry ON ws_tickets(expires_at);
