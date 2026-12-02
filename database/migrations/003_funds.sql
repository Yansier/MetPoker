CREATE TABLE wallets (
    player_id TEXT PRIMARY KEY REFERENCES players(id),
    balance ANY NOT NULL CHECK(typeof(balance) = 'integer' AND balance BETWEEN 0 AND 1000000000000),
    version INTEGER NOT NULL DEFAULT 0 CHECK(version >= 0),
    updated_at INTEGER NOT NULL
) STRICT;

CREATE TABLE table_escrows (
    room_id TEXT NOT NULL REFERENCES rooms(id),
    player_id TEXT NOT NULL REFERENCES wallets(player_id),
    balance ANY NOT NULL CHECK(typeof(balance) = 'integer' AND balance BETWEEN 0 AND 1000000000000),
    version INTEGER NOT NULL DEFAULT 0 CHECK(version >= 0),
    updated_at INTEGER NOT NULL,
    PRIMARY KEY(room_id, player_id)
) STRICT;
CREATE INDEX table_escrows_player ON table_escrows(player_id);

CREATE TRIGGER table_escrows_only_normal_insert BEFORE INSERT ON table_escrows
WHEN NOT EXISTS(SELECT 1 FROM rooms WHERE id = NEW.room_id AND type = 'normal')
BEGIN
    SELECT RAISE(ABORT, 'formal escrow requires a normal room');
END;
CREATE TRIGGER table_escrows_identity_immutable BEFORE UPDATE OF room_id, player_id ON table_escrows
BEGIN
    SELECT RAISE(ABORT, 'escrow identity is immutable');
END;
CREATE TRIGGER rooms_with_escrow_type_immutable BEFORE UPDATE OF type ON rooms
WHEN OLD.type <> NEW.type AND EXISTS(SELECT 1 FROM table_escrows WHERE room_id = OLD.id)
BEGIN
    SELECT RAISE(ABORT, 'room type is immutable after formal escrow is created');
END;

CREATE TABLE bot_rebuy_decisions (
    room_id TEXT NOT NULL,
    player_id TEXT NOT NULL,
    operation_id TEXT NOT NULL CHECK(length(operation_id) BETWEEN 1 AND 200),
    expected_room_version INTEGER NOT NULL CHECK(expected_room_version >= 1),
    outcome TEXT NOT NULL CHECK(outcome IN ('keep_stack','leave')),
    created_at INTEGER NOT NULL,
    FOREIGN KEY(room_id,player_id) REFERENCES table_escrows(room_id,player_id),
    PRIMARY KEY(room_id,player_id,operation_id)
) STRICT;
CREATE TRIGGER bot_rebuy_decisions_bot_only BEFORE INSERT ON bot_rebuy_decisions
WHEN NOT EXISTS(SELECT 1 FROM players WHERE id=NEW.player_id AND kind='bot')
    OR EXISTS(SELECT 1 FROM bot_rebuy_decisions WHERE room_id=NEW.room_id
        AND player_id=NEW.player_id AND operation_id=NEW.operation_id)
BEGIN SELECT RAISE(ABORT, 'invalid or duplicate bot rebuy decision'); END;
CREATE TRIGGER bot_rebuy_decisions_no_update BEFORE UPDATE ON bot_rebuy_decisions
BEGIN SELECT RAISE(ABORT, 'bot rebuy decision is immutable'); END;
CREATE TRIGGER bot_rebuy_decisions_no_delete BEFORE DELETE ON bot_rebuy_decisions
BEGIN SELECT RAISE(ABORT, 'bot rebuy decision is immutable'); END;

CREATE TABLE ledger_transactions (
    id TEXT PRIMARY KEY,
    business_type TEXT NOT NULL CHECK(business_type IN (
        'INITIAL_GRANT', 'BUY_IN', 'TOP_UP', 'HAND_SETTLEMENT', 'LEAVE_RETURN', 'ADMIN_ADJUSTMENT'
    )),
    business_key TEXT NOT NULL UNIQUE,
    fingerprint TEXT NOT NULL,
    actor_kind TEXT NOT NULL CHECK(actor_kind IN ('account', 'cli', 'system')),
    actor_account_id TEXT REFERENCES accounts(id),
    reason TEXT,
    response_json TEXT NOT NULL CHECK(json_valid(response_json)),
    created_at INTEGER NOT NULL,
    CHECK((actor_kind = 'account') = (actor_account_id IS NOT NULL))
) STRICT;
CREATE INDEX ledger_transactions_created ON ledger_transactions(created_at DESC, id DESC);

CREATE TABLE ledger_entries (
    id INTEGER PRIMARY KEY,
    transaction_id TEXT NOT NULL REFERENCES ledger_transactions(id),
    account_kind TEXT NOT NULL CHECK(account_kind IN ('wallet', 'escrow', 'system')),
    player_id TEXT REFERENCES wallets(player_id),
    room_id TEXT REFERENCES rooms(id),
    delta ANY NOT NULL CHECK(typeof(delta) = 'integer' AND delta BETWEEN -1000000000000 AND 1000000000000),
    balance_after ANY CHECK(balance_after IS NULL OR
        (typeof(balance_after) = 'integer' AND balance_after BETWEEN 0 AND 1000000000000)),
    FOREIGN KEY(room_id, player_id) REFERENCES table_escrows(room_id, player_id),
    CHECK(
        (account_kind = 'wallet' AND player_id IS NOT NULL AND room_id IS NULL AND balance_after IS NOT NULL)
        OR (account_kind = 'escrow' AND player_id IS NOT NULL AND room_id IS NOT NULL AND balance_after IS NOT NULL)
        OR (account_kind = 'system' AND player_id IS NULL AND room_id IS NULL AND balance_after IS NULL)
    )
) STRICT;
CREATE INDEX ledger_entries_transaction ON ledger_entries(transaction_id, id);
CREATE INDEX ledger_entries_player ON ledger_entries(player_id, transaction_id);

CREATE TRIGGER ledger_transactions_no_update BEFORE UPDATE ON ledger_transactions
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;
CREATE TRIGGER ledger_transactions_no_delete BEFORE DELETE ON ledger_transactions
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;
CREATE TRIGGER ledger_transactions_no_replace BEFORE INSERT ON ledger_transactions
WHEN EXISTS (SELECT 1 FROM ledger_transactions WHERE id=NEW.id OR business_key=NEW.business_key)
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;
CREATE TRIGGER ledger_entries_no_update BEFORE UPDATE ON ledger_entries
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;
CREATE TRIGGER ledger_entries_no_delete BEFORE DELETE ON ledger_entries
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;
CREATE TRIGGER ledger_entries_no_replace BEFORE INSERT ON ledger_entries
WHEN EXISTS (SELECT 1 FROM ledger_entries WHERE id=NEW.id)
BEGIN SELECT RAISE(ABORT, 'ledger is append only'); END;

CREATE TABLE hands (
    id TEXT PRIMARY KEY,
    room_id TEXT NOT NULL REFERENCES rooms(id),
    sequential_no INTEGER NOT NULL CHECK(sequential_no > 0),
    type TEXT NOT NULL CHECK(type = 'normal'),
    status TEXT NOT NULL CHECK(status IN ('STARTED', 'SETTLED', 'VOIDED')),
    config_snapshot TEXT NOT NULL CHECK(json_valid(config_snapshot) AND json_type(config_snapshot) = 'object'),
    button_seat INTEGER NOT NULL CHECK(button_seat >= 0),
    started_at INTEGER NOT NULL,
    completed_at INTEGER,
    end_reason TEXT CHECK(end_reason IN ('showdown', 'uncontested')),
    board_json TEXT CHECK(board_json IS NULL OR (json_valid(board_json) AND json_type(board_json) = 'array')),
    public_events_json TEXT CHECK(public_events_json IS NULL OR (json_valid(public_events_json) AND json_type(public_events_json) = 'array')),
    UNIQUE(room_id, sequential_no),
    CHECK(
        (status = 'STARTED' AND completed_at IS NULL AND end_reason IS NULL AND board_json IS NULL AND public_events_json IS NULL)
        OR (status = 'VOIDED' AND completed_at IS NOT NULL AND end_reason IS NULL AND board_json IS NULL AND public_events_json IS NULL)
        OR (status = 'SETTLED' AND completed_at IS NOT NULL AND end_reason IS NOT NULL AND board_json IS NOT NULL AND public_events_json IS NOT NULL)
    )
) STRICT;
CREATE UNIQUE INDEX hands_active_per_room ON hands(room_id) WHERE status = 'STARTED';
CREATE INDEX hands_recent ON hands(started_at DESC, id DESC) WHERE status = 'SETTLED';
CREATE TRIGGER hands_only_normal BEFORE INSERT ON hands
WHEN NOT EXISTS(SELECT 1 FROM rooms WHERE id = NEW.room_id AND type = 'normal')
BEGIN SELECT RAISE(ABORT, 'formal hand requires a normal room'); END;
CREATE TRIGGER hands_no_replace BEFORE INSERT ON hands
WHEN EXISTS(SELECT 1 FROM hands WHERE id=NEW.id OR (room_id=NEW.room_id AND sequential_no=NEW.sequential_no)
    OR (room_id=NEW.room_id AND status='STARTED' AND NEW.status='STARTED'))
BEGIN SELECT RAISE(ABORT, 'hand cannot be replaced'); END;
CREATE TRIGGER hands_monotonic BEFORE UPDATE ON hands
WHEN OLD.status <> 'STARTED' OR NEW.status = 'STARTED'
    OR OLD.id <> NEW.id OR OLD.room_id <> NEW.room_id OR OLD.sequential_no <> NEW.sequential_no
    OR OLD.type <> NEW.type OR OLD.config_snapshot <> NEW.config_snapshot
    OR OLD.button_seat <> NEW.button_seat OR OLD.started_at <> NEW.started_at
BEGIN SELECT RAISE(ABORT, 'hand snapshot or completion is immutable'); END;

CREATE TABLE hand_checkpoints (
    hand_id TEXT PRIMARY KEY REFERENCES hands(id),
    participant_stacks_json TEXT NOT NULL CHECK(json_valid(participant_stacks_json) AND json_type(participant_stacks_json) = 'array'),
    checksum TEXT NOT NULL,
    created_at INTEGER NOT NULL
) STRICT;
CREATE TRIGGER hand_checkpoints_no_update BEFORE UPDATE ON hand_checkpoints
BEGIN SELECT RAISE(ABORT, 'hand checkpoint is immutable'); END;
CREATE TRIGGER hand_checkpoints_no_delete BEFORE DELETE ON hand_checkpoints
BEGIN SELECT RAISE(ABORT, 'hand checkpoint is immutable'); END;
CREATE TRIGGER hand_checkpoints_no_replace BEFORE INSERT ON hand_checkpoints
WHEN EXISTS(SELECT 1 FROM hand_checkpoints WHERE hand_id=NEW.hand_id)
    OR NOT EXISTS(SELECT 1 FROM hands WHERE id=NEW.hand_id AND status='STARTED')
BEGIN SELECT RAISE(ABORT, 'hand checkpoint is immutable'); END;

CREATE TABLE hand_participants (
    hand_id TEXT NOT NULL REFERENCES hands(id),
    player_id TEXT NOT NULL REFERENCES players(id),
    seat_no INTEGER NOT NULL CHECK(seat_no >= 0),
    opening_stack ANY NOT NULL CHECK(typeof(opening_stack) = 'integer' AND opening_stack BETWEEN 1 AND 1000000000000),
    gross_committed ANY CHECK(gross_committed IS NULL OR (typeof(gross_committed) = 'integer' AND gross_committed BETWEEN 0 AND 1000000000000)),
    uncalled_returned ANY CHECK(uncalled_returned IS NULL OR (typeof(uncalled_returned) = 'integer' AND uncalled_returned BETWEEN 0 AND 1000000000000)),
    net_committed ANY CHECK(net_committed IS NULL OR (typeof(net_committed) = 'integer' AND net_committed BETWEEN 0 AND 1000000000000)),
    pot_awarded ANY CHECK(pot_awarded IS NULL OR (typeof(pot_awarded) = 'integer' AND pot_awarded BETWEEN 0 AND 1000000000000)),
    final_stack ANY CHECK(final_stack IS NULL OR (typeof(final_stack) = 'integer' AND final_stack BETWEEN 0 AND 1000000000000)),
    net_game_profit ANY CHECK(net_game_profit IS NULL OR (typeof(net_game_profit) = 'integer' AND net_game_profit BETWEEN -1000000000000 AND 1000000000000)),
    folded INTEGER CHECK(folded IN (0, 1)),
    PRIMARY KEY(hand_id, player_id),
    UNIQUE(hand_id, seat_no),
    CHECK(
        (final_stack IS NULL AND gross_committed IS NULL AND uncalled_returned IS NULL
          AND net_committed IS NULL AND pot_awarded IS NULL AND net_game_profit IS NULL AND folded IS NULL)
        OR (final_stack IS NOT NULL AND gross_committed IS NOT NULL AND uncalled_returned IS NOT NULL
          AND net_committed IS NOT NULL AND pot_awarded IS NOT NULL AND net_game_profit IS NOT NULL AND folded IS NOT NULL
          AND net_committed = gross_committed - uncalled_returned
          AND net_game_profit = pot_awarded - net_committed
          AND net_game_profit = final_stack - opening_stack
          AND (folded = 0 OR pot_awarded = 0))
    )
) STRICT;
CREATE INDEX hand_participants_player ON hand_participants(player_id, hand_id);
CREATE TRIGGER hand_participant_update_once BEFORE UPDATE ON hand_participants
WHEN OLD.final_stack IS NOT NULL OR NEW.final_stack IS NULL
    OR NEW.hand_id <> OLD.hand_id OR NEW.player_id <> OLD.player_id OR NEW.seat_no <> OLD.seat_no
    OR NEW.opening_stack <> OLD.opening_stack
    OR (SELECT status FROM hands WHERE id = OLD.hand_id) <> 'STARTED'
BEGIN SELECT RAISE(ABORT, 'hand participant snapshot or result is immutable'); END;
CREATE TRIGGER hand_participants_no_replace BEFORE INSERT ON hand_participants
WHEN EXISTS(SELECT 1 FROM hand_participants WHERE hand_id=NEW.hand_id AND (player_id=NEW.player_id OR seat_no=NEW.seat_no))
    OR NOT EXISTS(SELECT 1 FROM hands WHERE id=NEW.hand_id AND status='STARTED')
BEGIN SELECT RAISE(ABORT, 'hand participant snapshot is immutable'); END;
CREATE TRIGGER hand_participants_no_delete BEFORE DELETE ON hand_participants
BEGIN SELECT RAISE(ABORT, 'hand participant snapshot is immutable'); END;

CREATE TABLE pots (
    hand_id TEXT NOT NULL REFERENCES hands(id),
    pot_no INTEGER NOT NULL CHECK(pot_no >= 0),
    amount ANY NOT NULL CHECK(typeof(amount) = 'integer' AND amount BETWEEN 1 AND 1000000000000),
    eligible_player_ids_json TEXT NOT NULL CHECK(json_valid(eligible_player_ids_json) AND json_type(eligible_player_ids_json) = 'array'),
    raw_layers_json TEXT NOT NULL CHECK(json_valid(raw_layers_json) AND json_type(raw_layers_json) = 'array'),
    PRIMARY KEY(hand_id, pot_no)
) STRICT;

CREATE TABLE pot_awards (
    hand_id TEXT NOT NULL,
    pot_no INTEGER NOT NULL,
    player_id TEXT NOT NULL,
    amount ANY NOT NULL CHECK(typeof(amount) = 'integer' AND amount BETWEEN 1 AND 1000000000000),
    FOREIGN KEY(hand_id, pot_no) REFERENCES pots(hand_id, pot_no),
    FOREIGN KEY(hand_id, player_id) REFERENCES hand_participants(hand_id, player_id),
    PRIMARY KEY(hand_id, pot_no, player_id)
) STRICT;

CREATE TABLE public_revealed_cards (
    hand_id TEXT NOT NULL,
    player_id TEXT NOT NULL,
    cards_json TEXT NOT NULL CHECK(json_valid(cards_json) AND json_type(cards_json) = 'array' AND json_array_length(cards_json) = 2),
    FOREIGN KEY(hand_id, player_id) REFERENCES hand_participants(hand_id, player_id),
    PRIMARY KEY(hand_id, player_id)
) STRICT;

CREATE TABLE private_hole_cards_encrypted (
    hand_id TEXT NOT NULL,
    player_id TEXT NOT NULL,
    key_id TEXT NOT NULL,
    nonce TEXT NOT NULL,
    ciphertext TEXT NOT NULL,
    FOREIGN KEY(hand_id, player_id) REFERENCES hand_participants(hand_id, player_id),
    PRIMARY KEY(hand_id, player_id)
) STRICT;
CREATE TRIGGER private_hole_cards_human_only BEFORE INSERT ON private_hole_cards_encrypted
WHEN NOT EXISTS(SELECT 1 FROM players WHERE id = NEW.player_id AND kind = 'human')
    OR NOT EXISTS(SELECT 1 FROM hands WHERE id = NEW.hand_id AND status = 'SETTLED')
BEGIN SELECT RAISE(ABORT, 'private cards require a settled formal human hand'); END;
CREATE TRIGGER private_hole_cards_identity_immutable BEFORE UPDATE OF hand_id,player_id ON private_hole_cards_encrypted
WHEN NEW.hand_id <> OLD.hand_id OR NEW.player_id <> OLD.player_id
BEGIN SELECT RAISE(ABORT, 'private card owner is immutable'); END;

CREATE TABLE hand_settlements (
    hand_id TEXT PRIMARY KEY REFERENCES hands(id),
    settlement_key TEXT NOT NULL UNIQUE,
    fingerprint TEXT NOT NULL,
    fingerprint_key_id TEXT NOT NULL,
    transaction_id TEXT NOT NULL UNIQUE REFERENCES ledger_transactions(id),
    opening_total ANY NOT NULL CHECK(typeof(opening_total) = 'integer' AND opening_total BETWEEN 0 AND 1000000000000),
    final_total ANY NOT NULL CHECK(typeof(final_total) = 'integer' AND final_total = opening_total),
    committed_at INTEGER NOT NULL
) STRICT;
CREATE TRIGGER hand_settlements_no_update BEFORE UPDATE ON hand_settlements
BEGIN SELECT RAISE(ABORT, 'settlement barrier is immutable'); END;
CREATE TRIGGER hand_settlements_no_delete BEFORE DELETE ON hand_settlements
BEGIN SELECT RAISE(ABORT, 'settlement barrier is immutable'); END;
CREATE TRIGGER hand_settlements_no_replace BEFORE INSERT ON hand_settlements
WHEN EXISTS(SELECT 1 FROM hand_settlements WHERE hand_id=NEW.hand_id OR settlement_key=NEW.settlement_key
        OR transaction_id=NEW.transaction_id)
    OR NOT EXISTS(SELECT 1 FROM hands WHERE id=NEW.hand_id AND status='SETTLED')
BEGIN SELECT RAISE(ABORT, 'settlement barrier is immutable'); END;

CREATE TABLE player_stats (
    player_id TEXT PRIMARY KEY REFERENCES wallets(player_id),
    hands_played INTEGER NOT NULL DEFAULT 0 CHECK(hands_played BETWEEN 0 AND 1000000000000),
    hands_won INTEGER NOT NULL DEFAULT 0 CHECK(hands_won BETWEEN 0 AND hands_played),
    split_pot_hands INTEGER NOT NULL DEFAULT 0 CHECK(split_pot_hands BETWEEN 0 AND hands_won),
    net_game_profit ANY NOT NULL DEFAULT 0 CHECK(typeof(net_game_profit) = 'integer' AND net_game_profit BETWEEN -1000000000000 AND 1000000000000),
    max_win ANY NOT NULL DEFAULT 0 CHECK(typeof(max_win) = 'integer' AND max_win BETWEEN 0 AND 1000000000000),
    max_loss ANY NOT NULL DEFAULT 0 CHECK(typeof(max_loss) = 'integer' AND max_loss BETWEEN 0 AND 1000000000000),
    peak_assets ANY NOT NULL DEFAULT 0 CHECK(typeof(peak_assets) = 'integer' AND peak_assets BETWEEN 0 AND 1000000000000),
    admin_grants ANY NOT NULL DEFAULT 0 CHECK(typeof(admin_grants) = 'integer' AND admin_grants BETWEEN 0 AND 1000000000000),
    admin_deductions ANY NOT NULL DEFAULT 0 CHECK(typeof(admin_deductions) = 'integer' AND admin_deductions BETWEEN 0 AND 1000000000000),
    version INTEGER NOT NULL DEFAULT 0 CHECK(version >= 0)
) STRICT;

CREATE TABLE hand_type_stats (
    player_id TEXT NOT NULL REFERENCES player_stats(player_id),
    hand_category TEXT NOT NULL CHECK(hand_category IN ('royal_flush', 'straight_flush', 'four_of_a_kind', 'full_house',
        'flush', 'straight', 'three_of_a_kind', 'two_pair', 'one_pair', 'high_card')),
    hand_count INTEGER NOT NULL CHECK(hand_count BETWEEN 1 AND 1000000000000),
    PRIMARY KEY(player_id, hand_category)
) STRICT;

CREATE TABLE recovery_runs (
    recovery_key TEXT PRIMARY KEY,
    hand_id TEXT NOT NULL UNIQUE REFERENCES hands(id),
    room_id TEXT NOT NULL REFERENCES rooms(id),
    outcome TEXT NOT NULL CHECK(outcome = 'VOIDED'),
    created_at INTEGER NOT NULL
) STRICT;
