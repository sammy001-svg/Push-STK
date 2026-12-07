-- ============================================================
-- Numba Rush — game schema
--
-- Import AFTER schema.sql. Separate from the campaign tables on
-- purpose: player money and campaign money never share a table.
--
-- All money is BIGINT CENTS. No DECIMAL, no FLOAT.
-- ============================================================

-- ============================================================
-- Players (distinct from admin_users — different auth, different rules)
-- ============================================================
CREATE TABLE IF NOT EXISTS game_players (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    msisdn              VARCHAR(15)   NOT NULL,          -- 2547XXXXXXXX
    display_name        VARCHAR(80)   DEFAULT NULL,
    pin_hash            VARCHAR(255)  DEFAULT NULL,      -- password_hash of the player PIN
    -- Age / identity. A player cannot stake until age_verified_at is set.
    date_of_birth       DATE          DEFAULT NULL,
    age_verified_at     DATETIME      DEFAULT NULL,
    kyc_status          ENUM('none','pending','verified','rejected') NOT NULL DEFAULT 'none',
    kyc_reference       VARCHAR(80)   DEFAULT NULL,
    -- Responsible gambling
    daily_deposit_cap_cents BIGINT UNSIGNED NOT NULL DEFAULT 500000,
    self_excluded_until DATETIME      DEFAULT NULL,
    status              ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
    last_seen_at        DATETIME      DEFAULT NULL,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_msisdn (msisdn),
    KEY idx_status (status)
) ENGINE=InnoDB;

-- ============================================================
-- Wallet — a CACHE of the ledger, not the source of truth.
-- Wallet::reconcile() recomputes it from game_ledger.
-- ============================================================
CREATE TABLE IF NOT EXISTS game_wallets (
    player_id      INT UNSIGNED  NOT NULL PRIMARY KEY,
    balance_cents  BIGINT        NOT NULL DEFAULT 0,
    -- Held against in-flight withdrawals so it cannot be staked twice.
    locked_cents   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_wallet_player FOREIGN KEY (player_id)
        REFERENCES game_players(id) ON DELETE CASCADE,
    CONSTRAINT ck_wallet_nonneg CHECK (balance_cents >= 0 AND locked_cents >= 0)
) ENGINE=InnoDB;

-- ============================================================
-- Ledger — append-only double entry.
--
-- Every movement is an entry (entry_uid) of two or more legs whose
-- signed amounts sum to exactly zero. Nothing in this table is ever
-- UPDATEd or DELETEd; a mistake is corrected by posting its reverse.
--
-- amount_cents is SIGNED, and POSITIVE always means "this account's
-- holder is owed more". A player's balance is therefore a plain
-- SUM(amount_cents) with no negation. See the sign table in
-- includes/Wallet.php before adding a new kind of movement.
--
-- One consequence worth knowing: mpesa_float runs NEGATIVE while the
-- till holds player cash, because that money is not the house's.
-- v_game_trial_balance below relabels it for reports.
-- ============================================================
CREATE TABLE IF NOT EXISTS game_ledger (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entry_uid      CHAR(32)      NOT NULL,          -- groups the legs
    account        ENUM(
                     'player_cash',    -- a player's spendable balance
                     'player_locked',  -- held for a pending withdrawal
                     'house_stakes',   -- stakes received
                     'house_payouts',  -- prizes paid
                     'tax_excise',     -- excise withheld on stakes
                     'tax_wht',        -- WHT withheld on winnings
                     'mpesa_float',    -- cash at the till
                     'house_adjust'    -- corrections, goodwill, write-offs
                   ) NOT NULL,
    player_id      INT UNSIGNED  DEFAULT NULL,      -- set for player_* accounts
    amount_cents   BIGINT        NOT NULL,          -- signed
    ref_type       ENUM('deposit','stake','payout','withdrawal','refund','adjustment') NOT NULL,
    ref_id         BIGINT UNSIGNED DEFAULT NULL,
    memo           VARCHAR(190)  DEFAULT NULL,
    created_at     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    KEY idx_entry (entry_uid),
    KEY idx_player_time (player_id, created_at),
    KEY idx_account_time (account, created_at),
    KEY idx_ref (ref_type, ref_id)
) ENGINE=InnoDB;

-- Idempotency for ledger writes: one row per logical operation. A retried
-- callback or double-tapped button collides here instead of posting twice.
CREATE TABLE IF NOT EXISTS game_ledger_keys (
    idempotency_key VARCHAR(120) NOT NULL PRIMARY KEY,
    entry_uid       CHAR(32)     NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_entry (entry_uid)
) ENGINE=InnoDB;

-- ============================================================
-- Rounds — one play. Provably fair: server_seed_hash is given to the
-- player BEFORE the draws; server_seed is revealed at settlement so the
-- player can recompute every number and check the result themselves.
-- ============================================================
CREATE TABLE IF NOT EXISTS game_rounds (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    player_id         INT UNSIGNED  NOT NULL,
    tier_id           TINYINT UNSIGNED NOT NULL,
    stake_cents       BIGINT UNSIGNED NOT NULL,
    prize_cents       BIGINT UNSIGNED NOT NULL,

    -- Commit / reveal
    server_seed       CHAR(64)      DEFAULT NULL,   -- NULL until settled
    server_seed_hash  CHAR(64)      NOT NULL,       -- sha256(server_seed)
    client_seed       VARCHAR(64)   NOT NULL,
    nonce             BIGINT UNSIGNED NOT NULL,

    -- Parameters as advertised at play time (audit: proves what was offered)
    tolerance         SMALLINT UNSIGNED NOT NULL,
    range_min         SMALLINT UNSIGNED NOT NULL,
    range_max         SMALLINT UNSIGNED NOT NULL,
    odds_one_in       INT UNSIGNED  NOT NULL,
    rtp_bp            SMALLINT UNSIGNED NOT NULL,    -- RTP in basis points

    -- Outcome
    draws             JSON          DEFAULT NULL,    -- [{i,target,landed,delta,hit}]
    hits              TINYINT UNSIGNED DEFAULT NULL,
    won               TINYINT(1)    DEFAULT NULL,
    wht_cents         BIGINT UNSIGNED NOT NULL DEFAULT 0,
    net_payout_cents  BIGINT UNSIGNED NOT NULL DEFAULT 0,

    status            ENUM('open','settled','voided') NOT NULL DEFAULT 'open',
    created_at        DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    settled_at        DATETIME(3)   DEFAULT NULL,
    void_reason       VARCHAR(120)  DEFAULT NULL,

    CONSTRAINT fk_round_player FOREIGN KEY (player_id)
        REFERENCES game_players(id),
    UNIQUE KEY uq_player_nonce (player_id, nonce),
    KEY idx_player_time (player_id, created_at),
    KEY idx_status_time (status, created_at),
    KEY idx_open_ttl (status, created_at, id)
) ENGINE=InnoDB;

-- ============================================================
-- Deposits (M-Pesa C2B into the game till)
-- ============================================================
CREATE TABLE IF NOT EXISTS game_deposits (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    player_id           INT UNSIGNED  NOT NULL,
    msisdn              VARCHAR(15)   NOT NULL,
    amount_cents        BIGINT UNSIGNED NOT NULL,
    till_shortcode      VARCHAR(12)   NOT NULL,
    checkout_request_id VARCHAR(100)  DEFAULT NULL,
    merchant_request_id VARCHAR(100)  DEFAULT NULL,
    -- UNIQUE: the receipt is M-Pesa's own idempotency key. A replayed
    -- callback cannot credit the same cash twice.
    mpesa_receipt       VARCHAR(60)   DEFAULT NULL,
    result_code         INT           DEFAULT NULL,
    result_desc         VARCHAR(255)  DEFAULT NULL,
    status              ENUM('pending','success','failed','cancelled','timeout') NOT NULL DEFAULT 'pending',
    raw_callback        LONGTEXT      DEFAULT NULL,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at        DATETIME      DEFAULT NULL,
    CONSTRAINT fk_dep_player FOREIGN KEY (player_id) REFERENCES game_players(id),
    UNIQUE KEY uq_receipt (mpesa_receipt),
    UNIQUE KEY uq_checkout (checkout_request_id),
    KEY idx_player_time (player_id, created_at),
    KEY idx_status (status)
) ENGINE=InnoDB;

-- ============================================================
-- Withdrawals (M-Pesa B2C out of the game till)
-- ============================================================
CREATE TABLE IF NOT EXISTS game_withdrawals (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    player_id           INT UNSIGNED  NOT NULL,
    msisdn              VARCHAR(15)   NOT NULL,
    amount_cents        BIGINT UNSIGNED NOT NULL,
    fee_cents           BIGINT UNSIGNED NOT NULL DEFAULT 0,
    net_cents           BIGINT UNSIGNED NOT NULL,
    status              ENUM('requested','review','approved','processing','paid','failed','rejected')
                        NOT NULL DEFAULT 'requested',
    b2c_conversation_id VARCHAR(100)  DEFAULT NULL,
    b2c_originator_id   VARCHAR(100)  DEFAULT NULL,
    mpesa_receipt       VARCHAR(60)   DEFAULT NULL,
    result_code         INT           DEFAULT NULL,
    result_desc         VARCHAR(255)  DEFAULT NULL,
    reviewed_by         INT UNSIGNED  DEFAULT NULL,   -- admin_users.id
    reviewed_at         DATETIME      DEFAULT NULL,
    review_note         VARCHAR(255)  DEFAULT NULL,
    raw_result          LONGTEXT      DEFAULT NULL,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at        DATETIME      DEFAULT NULL,
    CONSTRAINT fk_wd_player FOREIGN KEY (player_id) REFERENCES game_players(id),
    UNIQUE KEY uq_conversation (b2c_conversation_id),
    UNIQUE KEY uq_wd_receipt (mpesa_receipt),
    KEY idx_player_time (player_id, created_at),
    KEY idx_status (status)
) ENGINE=InnoDB;

-- ============================================================
-- Player-facing audit log (separate from admin activity_logs)
-- ============================================================
CREATE TABLE IF NOT EXISTS game_events (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    player_id   INT UNSIGNED  DEFAULT NULL,
    event       VARCHAR(60)   NOT NULL,
    detail      VARCHAR(255)  DEFAULT NULL,
    ip_address  VARCHAR(45)   DEFAULT NULL,
    user_agent  VARCHAR(255)  DEFAULT NULL,
    created_at  DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    KEY idx_player_time (player_id, created_at),
    KEY idx_event (event)
) ENGINE=InnoDB;

-- ============================================================
-- Login throttling. Append-only; Player::login() counts recent
-- failures per MSISDN and per IP before it will check a PIN.
-- ============================================================
CREATE TABLE IF NOT EXISTS game_login_attempts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    msisdn      VARCHAR(15)   NOT NULL,
    ip_address  VARCHAR(45)   DEFAULT NULL,
    ok          TINYINT(1)    NOT NULL DEFAULT 0,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_msisdn_time (msisdn, created_at),
    KEY idx_ip_time (ip_address, created_at)
) ENGINE=InnoDB;

-- ============================================================
-- Reconciliation views
-- ============================================================

-- Every entry_uid must sum to zero. Rows here mean a bug: investigate
-- before trusting any balance.
CREATE OR REPLACE VIEW v_game_ledger_imbalance AS
SELECT entry_uid,
       SUM(amount_cents) AS drift_cents,
       COUNT(*)          AS legs,
       MIN(created_at)   AS posted_at
FROM game_ledger
GROUP BY entry_uid
HAVING SUM(amount_cents) <> 0;

-- Cached wallet balance vs the ledger. Rows here mean the cache drifted.
CREATE OR REPLACE VIEW v_game_wallet_drift AS
SELECT w.player_id,
       w.balance_cents                      AS cached_cents,
       COALESCE(l.ledger_cents, 0)          AS ledger_cents,
       w.balance_cents - COALESCE(l.ledger_cents, 0) AS drift_cents
FROM game_wallets w
LEFT JOIN (
    SELECT player_id, SUM(amount_cents) AS ledger_cents
    FROM game_ledger
    WHERE account = 'player_cash'
    GROUP BY player_id
) l ON l.player_id = w.player_id
WHERE w.balance_cents <> COALESCE(l.ledger_cents, 0);

-- Trial balance with the signs relabelled for a human reader. The
-- `balance_cents` column keeps the raw ledger sign; `reads_as` says what
-- a positive number there actually means.
CREATE OR REPLACE VIEW v_game_trial_balance AS
SELECT account,
       SUM(amount_cents) AS balance_cents,
       COUNT(*)          AS legs,
       CASE account
         WHEN 'player_cash'   THEN 'owed to players'
         WHEN 'player_locked' THEN 'held for withdrawals'
         WHEN 'tax_excise'    THEN 'excise owed to KRA'
         WHEN 'tax_wht'       THEN 'withholding tax owed to KRA'
         WHEN 'house_stakes'  THEN 'stake revenue earned'
         WHEN 'house_payouts' THEN 'prizes paid (negative)'
         WHEN 'mpesa_float'   THEN 'cash at till (negative = holding player cash)'
         WHEN 'house_adjust'  THEN 'fees and adjustments'
       END AS reads_as
FROM game_ledger
GROUP BY account;

-- Daily operator position. GGR = stakes - excise - prizes paid.
CREATE OR REPLACE VIEW v_game_daily_position AS
SELECT DATE(created_at)                                              AS day,
       SUM(account = 'house_stakes'  AND amount_cents > 0)           AS plays,
       SUM(CASE WHEN account = 'house_stakes'  THEN  amount_cents ELSE 0 END) AS stakes_cents,
       SUM(CASE WHEN account = 'tax_excise'    THEN  amount_cents ELSE 0 END) AS excise_cents,
       SUM(CASE WHEN account = 'house_payouts' THEN -amount_cents ELSE 0 END) AS prizes_cents,
       SUM(CASE WHEN account = 'tax_wht'       THEN  amount_cents ELSE 0 END) AS wht_cents
FROM game_ledger
GROUP BY DATE(created_at);
