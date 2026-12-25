alter table ledger_observations
    add column if not exists prior_stage json,
    drop constraint ledger_observations_status_check,
    add constraint ledger_observations_status_check
        check (status in ('initiated','pending','posted','removed','ambiguous'));
