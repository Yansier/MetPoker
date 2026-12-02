CREATE TABLE accounts (
    id TEXT PRIMARY KEY NOT NULL,
    username TEXT COLLATE NOCASE NOT NULL UNIQUE CHECK (
        length(username) BETWEEN 3 AND 32 AND username NOT GLOB '*[^a-z0-9_]*'
    ),
    password_hash TEXT NOT NULL CHECK (length(password_hash) > 0),
    role TEXT NOT NULL CHECK (role IN ('player', 'admin')),
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled')),
    must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0, 1)),
    auth_generation INTEGER NOT NULL DEFAULT 0 CHECK (auth_generation >= 0),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
) STRICT;

CREATE TRIGGER account_username_immutable BEFORE UPDATE OF username ON accounts
WHEN NEW.username COLLATE BINARY <> OLD.username COLLATE BINARY
BEGIN
    SELECT RAISE(ABORT, 'username is immutable');
END;

CREATE TABLE players (
    id TEXT PRIMARY KEY NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('human', 'bot')),
    account_id TEXT UNIQUE REFERENCES accounts(id),
    display_name TEXT NOT NULL CHECK (length(display_name) BETWEEN 1 AND 32),
    avatar TEXT NOT NULL DEFAULT '',
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    CHECK ((kind = 'human' AND account_id IS NOT NULL) OR (kind = 'bot' AND account_id IS NULL))
) STRICT;

CREATE TRIGGER player_identity_immutable BEFORE UPDATE OF id, kind, account_id ON players
WHEN NEW.id <> OLD.id OR NEW.kind <> OLD.kind OR NEW.account_id IS NOT OLD.account_id
BEGIN
    SELECT RAISE(ABORT, 'player identity binding is immutable');
END;

CREATE TABLE preauth_sessions (
    id TEXT PRIMARY KEY NOT NULL,
    token_hash TEXT NOT NULL UNIQUE CHECK (length(token_hash) = 64),
    csrf_hash TEXT NOT NULL CHECK (length(csrf_hash) = 64),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > created_at),
    revoked_at INTEGER
) STRICT;

CREATE TABLE guest_sessions (
    id TEXT PRIMARY KEY NOT NULL,
    token_hash TEXT NOT NULL UNIQUE CHECK (length(token_hash) = 64),
    csrf_hash TEXT NOT NULL CHECK (length(csrf_hash) = 64),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > created_at),
    revoked_at INTEGER
) STRICT;

CREATE TABLE guest_players (
    id TEXT PRIMARY KEY NOT NULL,
    guest_session_id TEXT NOT NULL UNIQUE REFERENCES guest_sessions(id),
    display_name TEXT NOT NULL CHECK (length(display_name) BETWEEN 1 AND 32),
    expires_at INTEGER NOT NULL
) STRICT;

CREATE TABLE reset_credentials (
    id TEXT PRIMARY KEY NOT NULL,
    account_id TEXT NOT NULL REFERENCES accounts(id),
    credential_hash TEXT NOT NULL UNIQUE CHECK (length(credential_hash) = 64),
    auth_generation INTEGER NOT NULL CHECK (auth_generation >= 0),
    issued_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > issued_at),
    consumed_at INTEGER,
    revoked_at INTEGER,
    UNIQUE (id, account_id, auth_generation)
) STRICT;

CREATE TABLE reset_authorizations (
    id TEXT PRIMARY KEY NOT NULL,
    credential_id TEXT NOT NULL UNIQUE,
    account_id TEXT NOT NULL REFERENCES accounts(id),
    auth_generation INTEGER NOT NULL CHECK (auth_generation >= 0),
    issued_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > issued_at),
    consumed_at INTEGER,
    revoked_at INTEGER,
    UNIQUE (id, account_id, auth_generation),
    FOREIGN KEY (credential_id, account_id, auth_generation) REFERENCES reset_credentials(id, account_id, auth_generation)
) STRICT;

CREATE TABLE sessions (
    id TEXT PRIMARY KEY NOT NULL,
    account_id TEXT NOT NULL REFERENCES accounts(id),
    token_hash TEXT NOT NULL UNIQUE CHECK (length(token_hash) = 64),
    csrf_hash TEXT NOT NULL CHECK (length(csrf_hash) = 64),
    kind TEXT NOT NULL CHECK (kind IN ('P', 'U')),
    auth_generation INTEGER NOT NULL CHECK (auth_generation >= 0),
    reset_authorization_id TEXT UNIQUE,
    issued_at INTEGER NOT NULL,
    last_seen_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > issued_at),
    reauthenticated_at INTEGER,
    revoked_at INTEGER,
    CHECK (
        (kind = 'P' AND reset_authorization_id IS NULL)
        OR (kind = 'U' AND reset_authorization_id IS NOT NULL AND reauthenticated_at IS NULL)
    ),
    FOREIGN KEY (reset_authorization_id, account_id, auth_generation) REFERENCES reset_authorizations(id, account_id, auth_generation)
) STRICT;

CREATE INDEX identity_sessions_account ON sessions(account_id, revoked_at);
CREATE INDEX identity_reset_credentials_account ON reset_credentials(account_id, revoked_at);
CREATE INDEX identity_reset_authorizations_account ON reset_authorizations(account_id, revoked_at);

CREATE TABLE invitations (
    id TEXT PRIMARY KEY NOT NULL,
    code_hash TEXT NOT NULL UNIQUE CHECK (length(code_hash) = 64),
    created_by TEXT NOT NULL REFERENCES accounts(id),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL CHECK (expires_at > created_at),
    max_uses INTEGER NOT NULL DEFAULT 1 CHECK (max_uses = 1),
    used_count INTEGER NOT NULL DEFAULT 0 CHECK (used_count IN (0, 1)),
    used_at INTEGER,
    revoked_at INTEGER,
    CHECK ((used_count = 0 AND used_at IS NULL) OR (used_count = 1 AND used_at IS NOT NULL))
) STRICT;

CREATE TABLE rate_limits (
    scope TEXT NOT NULL,
    key_hash TEXT NOT NULL CHECK (length(key_hash) = 64),
    attempts INTEGER NOT NULL CHECK (attempts > 0),
    reset_at INTEGER NOT NULL,
    PRIMARY KEY (scope, key_hash)
) STRICT;

CREATE INDEX identity_rate_limits_expiry ON rate_limits(reset_at);
