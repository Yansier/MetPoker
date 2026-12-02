CREATE TABLE system_settings (
    key TEXT PRIMARY KEY CHECK (key IN ('registration_open','guests_enabled','initial_chips')),
    value_json TEXT NOT NULL CHECK (json_valid(value_json)),
    revision INTEGER NOT NULL DEFAULT 1 CHECK (revision >= 1),
    updated_by TEXT REFERENCES accounts(id),
    updated_at INTEGER NOT NULL,
    CHECK (
        (key IN ('registration_open','guests_enabled') AND json_type(value_json) IN ('true','false'))
        OR (key = 'initial_chips' AND json_type(value_json) = 'integer'
            AND json_extract(value_json,'$') BETWEEN 0 AND 1000000000000)
    )
) STRICT;
INSERT INTO system_settings (key,value_json,updated_at) VALUES
    ('registration_open','false',0), ('guests_enabled','true',0), ('initial_chips','100000',0);

CREATE TABLE admin_audit_logs (
    id TEXT PRIMARY KEY,
    actor_kind TEXT NOT NULL CHECK (actor_kind IN ('account','cli','system')),
    actor_account_id TEXT REFERENCES accounts(id),
    action TEXT NOT NULL,
    target_type TEXT NOT NULL,
    target_id TEXT,
    summary_json TEXT NOT NULL CHECK (json_valid(summary_json)),
    request_id TEXT,
    created_at INTEGER NOT NULL,
    CHECK ((actor_kind = 'account') = (actor_account_id IS NOT NULL))
) STRICT;
CREATE INDEX audit_time ON admin_audit_logs (created_at DESC,id DESC);
CREATE TRIGGER audit_no_update BEFORE UPDATE ON admin_audit_logs BEGIN
    SELECT RAISE(ABORT,'audit records are append-only');
END;
CREATE TRIGGER audit_no_delete BEFORE DELETE ON admin_audit_logs BEGIN
    SELECT RAISE(ABORT,'audit records are append-only');
END;
CREATE TRIGGER audit_no_replace BEFORE INSERT ON admin_audit_logs
WHEN EXISTS (SELECT 1 FROM admin_audit_logs WHERE id=NEW.id)
BEGIN SELECT RAISE(ABORT,'audit records are append-only'); END;

CREATE TABLE request_dedup (
    principal_id TEXT NOT NULL,
    request_id TEXT NOT NULL,
    fingerprint TEXT NOT NULL CHECK (length(fingerprint) = 64),
    result_code INTEGER NOT NULL CHECK (result_code BETWEEN 200 AND 299),
    response_json TEXT NOT NULL CHECK (json_valid(response_json)),
    expires_at INTEGER NOT NULL,
    PRIMARY KEY (principal_id,request_id)
) STRICT;
CREATE INDEX dedup_expiry ON request_dedup (expires_at);

CREATE TABLE bot_profiles (
    player_id TEXT PRIMARY KEY REFERENCES players(id),
    version INTEGER NOT NULL CHECK (version >= 1),
    profile_json TEXT NOT NULL CHECK (json_valid(profile_json) AND json_type(profile_json) = 'object'),
    pending_version INTEGER CHECK (pending_version > version),
    pending_profile_json TEXT CHECK (pending_profile_json IS NULL OR (json_valid(pending_profile_json) AND json_type(pending_profile_json) = 'object')),
    enabled INTEGER NOT NULL CHECK (enabled IN (0,1)),
    pending_enabled INTEGER CHECK (pending_enabled IN (0,1)),
    template_slot TEXT UNIQUE,
    updated_at INTEGER NOT NULL,
    CHECK ((pending_version IS NULL) = (pending_profile_json IS NULL)),
    CHECK ((pending_version IS NULL) = (pending_enabled IS NULL))
) STRICT;
CREATE TRIGGER bot_profile_only_bot BEFORE INSERT ON bot_profiles
WHEN NOT EXISTS (SELECT 1 FROM players WHERE id=NEW.player_id AND kind='bot')
BEGIN
    SELECT RAISE(ABORT,'a bot profile needs a bot player');
END;
CREATE TRIGGER bot_profile_player_immutable BEFORE UPDATE OF player_id ON bot_profiles BEGIN
    SELECT RAISE(ABORT,'bot profile player is immutable');
END;

CREATE TABLE rooms (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL UNIQUE,
    type TEXT NOT NULL CHECK (type IN ('normal','practice')),
    owner_account_id TEXT REFERENCES accounts(id),
    owner_guest_session_id TEXT REFERENCES guest_sessions(id),
    status TEXT NOT NULL CHECK (status IN ('lobby','waiting','active','between_hands','closed','quarantined')),
    config_json TEXT NOT NULL CHECK (json_valid(config_json) AND json_type(config_json) = 'object'),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    created_at INTEGER NOT NULL,
    CHECK ((owner_account_id IS NULL) <> (owner_guest_session_id IS NULL)),
    CHECK (type = 'practice' OR owner_account_id IS NOT NULL)
) STRICT;
CREATE TRIGGER room_type_immutable BEFORE UPDATE OF type ON rooms WHEN NEW.type <> OLD.type BEGIN
    SELECT RAISE(ABORT,'room type is immutable');
END;

CREATE TABLE room_seats (
    room_id TEXT NOT NULL REFERENCES rooms(id),
    seat_no INTEGER NOT NULL CHECK (seat_no >= 0),
    player_id TEXT REFERENCES players(id),
    guest_id TEXT REFERENCES guest_players(id),
    status TEXT NOT NULL CHECK (status IN ('occupied','pending_leave','vacated')),
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (room_id,seat_no),
    CHECK ((player_id IS NULL) <> (guest_id IS NULL))
) STRICT;
CREATE UNIQUE INDEX player_one_effective_seat ON room_seats (player_id)
    WHERE player_id IS NOT NULL AND status IN ('occupied','pending_leave');
CREATE UNIQUE INDEX guest_one_effective_seat ON room_seats (guest_id)
    WHERE guest_id IS NOT NULL AND status IN ('occupied','pending_leave');
CREATE TRIGGER normal_seat_no_guest_insert BEFORE INSERT ON room_seats
WHEN NEW.guest_id IS NOT NULL AND EXISTS (SELECT 1 FROM rooms WHERE id=NEW.room_id AND type='normal')
BEGIN SELECT RAISE(ABORT,'normal rooms reject guests'); END;
CREATE TRIGGER normal_seat_no_guest_update BEFORE UPDATE OF guest_id,room_id ON room_seats
WHEN NEW.guest_id IS NOT NULL AND EXISTS (SELECT 1 FROM rooms WHERE id=NEW.room_id AND type='normal')
BEGIN SELECT RAISE(ABORT,'normal rooms reject guests'); END;

CREATE TABLE practice_stacks (
    room_id TEXT NOT NULL REFERENCES rooms(id),
    participant_id TEXT NOT NULL,
    balance ANY NOT NULL CHECK (typeof(balance)='integer' AND balance BETWEEN 0 AND 1000000000000),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (room_id,participant_id)
) STRICT;
CREATE TRIGGER practice_stacks_insert BEFORE INSERT ON practice_stacks
WHEN NOT EXISTS (SELECT 1 FROM rooms WHERE id=NEW.room_id AND type='practice')
  OR ((EXISTS (SELECT 1 FROM players WHERE id=NEW.participant_id))
      = (EXISTS (SELECT 1 FROM guest_players WHERE id=NEW.participant_id)))
BEGIN SELECT RAISE(ABORT,'invalid practice stack owner'); END;
CREATE TRIGGER practice_stacks_key_immutable BEFORE UPDATE OF room_id,participant_id ON practice_stacks BEGIN
    SELECT RAISE(ABORT,'practice stack identity is immutable');
END;
