-- Only supplemental facts. Ledger holds the household lock for all writes;
-- native records remain authoritative and are checked again at snapshot time.
create table ledger_terms (
    id bigserial primary key,
    household bigint not null references user_groups(id) on delete cascade,
    kind text not null check (kind in ('card','statement','cycle','allocation','offer','route','income_match','income_distinct','unknown',
                                      'election','payoff','tender','provision')),
    fields jsonb not null check (jsonb_typeof(fields) = 'object'),
    evidence text,
    check ((kind in ('allocation','income_match','income_distinct')) = (evidence is not null))
);
create index ledger_terms_scope on ledger_terms(household,id);
create unique index ledger_cycle on ledger_terms(household,(fields->>'bill'),(fields->>'date')) where kind='cycle';
create unique index ledger_split on ledger_terms(household,(fields->>'journal'),(fields->>'bill'),(fields->>'date')) where kind='allocation';
create unique index ledger_deposit on ledger_terms(household,(fields->>'journal')) where kind='income_match';
create unique index ledger_payday on ledger_terms(household,(fields->>'income'),(fields->>'date')) where kind='income_match';
