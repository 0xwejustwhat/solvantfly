-- Additive. Existing immutable ledger pins and receipt keys are untouched.
CREATE TABLE IF NOT EXISTS ledger_payment_links (
 household bigint PRIMARY KEY REFERENCES user_groups(id) ON DELETE CASCADE,
 body json NOT NULL
);
