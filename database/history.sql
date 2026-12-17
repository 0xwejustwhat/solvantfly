-- Not part of ledger capture. The matching receipt owns the original revision.
create table conversation_history (
    household bigint not null references user_groups(id) on delete cascade,
    request_id uuid not null,
    ciphertext text not null,
    primary key (household, request_id),
    foreign key (household, request_id) references ledger_receipts(household, request_id)
        deferrable initially deferred
);
