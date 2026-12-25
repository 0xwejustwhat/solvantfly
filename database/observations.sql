create table ledger_observations (
    id bigserial primary key,
    household bigint not null references user_groups(id) on delete cascade,
    reference varchar(255) not null,
    account bigint not null references accounts(id),
    name varchar(255) not null,
    date date not null,
    cents bigint not null check (cents <> 0),
    status text not null check (status in ('initiated','pending','posted','removed','ambiguous')),
    pending_reference varchar(255),
    journal bigint references transaction_journals(id),
    created_journal boolean not null default false,
    splits json not null default '[]',
    links json not null default '[]',
    question text,
    unique (household, reference),
    unique (household, pending_reference),
    unique (household, journal, account)
);
