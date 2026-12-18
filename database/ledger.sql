create table account_positions (
    account bigint primary key references accounts(id),
    details json not null
);
create table ledger_pins (household bigint, revision text, body json, primary key(household,revision));
create table ledger_receipts (household bigint, request_id uuid, fingerprint text not null, revision text not null, primary key(household,request_id));
create table expected_deposits (repeat text not null default 'once', end_date date, id bigserial primary key, account_id bigint not null references accounts(id), name text not null, due date not null, cents bigint not null check(cents>0));
create table bill_sources (bill_id bigint primary key references bills(id), account_id bigint not null references accounts(id), free_alternative date, consequence text, partial boolean not null default false);
create table limit_sources (limit_id bigint primary key references budget_limits(id), account_id bigint not null references accounts(id));
create table household_arrangements (
    household bigint primary key references user_groups(id) on delete cascade,
    terms json not null check (json_typeof(terms) = 'object')
);
