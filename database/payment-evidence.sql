alter table ledger_observations
    drop constraint ledger_observations_status_check,
    add constraint ledger_observations_status_check
        check (status in ('initiated','pending','posted','removed','ambiguous'));
