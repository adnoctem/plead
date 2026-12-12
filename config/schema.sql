-- Every row is scoped to the Plesk server it belongs to
-- ('server' = servers[].host).
-- Pre-production: the schema is the source of truth; existing databases are
-- thrown away rather than migrated.

CREATE TABLE IF NOT EXISTS auto_replies (
    server TEXT NOT NULL,
    email TEXT NOT NULL,
    -- rendered template output, stored verbatim — not a file path
    message TEXT NOT NULL,
    -- ISO 8601 with UTC offset, e.g. 2026-08-19T08:00:00+02:00
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    -- reply subject; '' = Plesk default (Re: <request_subject>)
    subject TEXT NOT NULL DEFAULT '',
    -- '' | 'plain' | 'html' (autoresponder content type)
    format TEXT NOT NULL DEFAULT '',
    -- deputy address the mailbox forwards to for this absence; '' = none
    deputy_email TEXT NOT NULL DEFAULT '',
    -- 'scheduled' | 'disabled'; rows are never deleted (audit trail)
    status TEXT NOT NULL DEFAULT 'scheduled',
    -- 0 = intent recorded but not yet confirmed on Plesk
    reconciled INTEGER NOT NULL DEFAULT 0,
    -- when the desired state was last confirmed on Plesk
    reconciled_at TEXT,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (server, email)
);

CREATE TABLE IF NOT EXISTS mail_recipients (
    server TEXT NOT NULL,
    list_email TEXT NOT NULL,
    recipient_email TEXT NOT NULL,
    -- soft-delete; preserves history for the audit trail
    removed_at TEXT,
    -- 0 = intent recorded but not yet confirmed on Plesk
    reconciled INTEGER NOT NULL DEFAULT 0,
    reconciled_at TEXT,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (server, list_email, recipient_email)
);

CREATE TABLE IF NOT EXISTS mail_aliases (
    server TEXT NOT NULL,
    email TEXT NOT NULL,            -- the mailbox whose alias this is
    -- additional address delivering into that mailbox
    alias_email TEXT NOT NULL,
    -- soft-delete; preserves history for the audit trail
    removed_at TEXT,
    -- 0 = intent recorded but not yet confirmed on Plesk
    reconciled INTEGER NOT NULL DEFAULT 0,
    reconciled_at TEXT,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (server, email, alias_email)
);

CREATE TABLE IF NOT EXISTS sync_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server TEXT NOT NULL,
    resource_type TEXT NOT NULL,
    -- 'auto_reply' | 'mail_group' | 'mail_address' | 'mail_alias' |
    -- 'domain' | 'server_session' | 'server_service'
    resource_id TEXT NOT NULL,
    "action" TEXT NOT NULL,
    -- 'pending' | 'ok' | 'dry-run' | 'error:<message>'
    result TEXT NOT NULL,
    details TEXT,
    -- JSON with the values involved, e.g.
    -- {"from": "a@b", "to": "c@b"} for renames
    occurred_at TEXT NOT NULL
);

-- Ownership of a forwarding created by an absence. An existing forwarding
-- is never claimed. Keep released entries as history.
CREATE TABLE IF NOT EXISTS inbox_deputies (
    server TEXT NOT NULL,
    email TEXT NOT NULL,
    deputy TEXT NOT NULL,
    active INTEGER NOT NULL,
    PRIMARY KEY (server, email, deputy)
);

-- Every source of auto-reply intents uses this table. Release an owned route
-- atomically when any source replaces, reschedules or disables the absence.
CREATE TRIGGER IF NOT EXISTS release_inbox_deputy
AFTER UPDATE OF deputy_email, status, start_date, end_date ON auto_replies
WHEN
    old.deputy_email != '' AND (
        new.status = 'disabled' OR old.deputy_email != new.deputy_email
        OR old.start_date != new.start_date OR old.end_date != new.end_date
    ) AND EXISTS (
        SELECT 1 FROM inbox_deputies
        WHERE
            inbox_deputies.server = old.server
            AND inbox_deputies.email = old.email
            AND inbox_deputies.deputy = old.deputy_email
            AND inbox_deputies.active = 1
    )
BEGIN
    UPDATE mail_recipients SET
        removed_at = new.updated_at,
        reconciled = 0, reconciled_at = NULL, updated_at = new.updated_at
    WHERE
        server = old.server AND list_email = old.email
        AND recipient_email = old.deputy_email;
    UPDATE inbox_deputies SET active = 0
    WHERE
        server = old.server AND email = old.email AND deputy = old.deputy_email;
END;

-- An explicit recipient intent takes over an absence-managed route.
-- Confirmation updates touch only reconciled and reconciled_at.
CREATE TRIGGER IF NOT EXISTS supersede_deputy_ownership
AFTER UPDATE OF removed_at ON mail_recipients
BEGIN
    UPDATE inbox_deputies SET active = 0
    WHERE
        server = new.server AND email = new.list_email
        AND deputy = new.recipient_email AND active = 1;
END;
