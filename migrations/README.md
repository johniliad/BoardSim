# Migrations and the append-only guarantee

Apply in filename order:

```sql
SOURCE migrations/001_init.sql;
SOURCE migrations/002_events.sql;
SOURCE migrations/003_share_tokens.sql;
SOURCE migrations/004_rate_limits.sql;
SOURCE migrations/005_release_integrity.sql;
SOURCE migrations/006_relational_integrity.sql;
```

Each file records itself in `schema_migrations`, and `bin/migrate.php` (the cron
reconciliation job) uses that table to skip work already applied. The later `ALTER
TABLE` files are **not** idempotent if pasted manually: do not re-run migration SQL
by hand on an existing database. On a host without shell access use `bin/migrate.php`
from cron. The `install.sql` written
beside the zips by `bin/build-deploy.php` is for a completely fresh schema or manual
recovery, not for pasting into an existing production database as an upgrade — see
[`docs/deploy-cpanel.md`](../docs/deploy-cpanel.md).


For the runtime user, the complete least-privilege shape is:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE ON iliadis_boardsim.runs           TO 'iliadis_boardsim_api'@'localhost';
GRANT SELECT, INSERT, DELETE         ON iliadis_boardsim.run_events     TO 'iliadis_boardsim_api'@'localhost';
GRANT SELECT, INSERT, DELETE         ON iliadis_boardsim.run_board      TO 'iliadis_boardsim_api'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON iliadis_boardsim.share_tokens   TO 'iliadis_boardsim_api'@'localhost';
GRANT SELECT, INSERT                 ON iliadis_boardsim.content_bundles TO 'iliadis_boardsim_api'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON iliadis_boardsim.rate_limits    TO 'iliadis_boardsim_api'@'localhost';
```

`rate_limits` needs `UPDATE` because the fixed-window counter uses
`INSERT ... ON DUPLICATE KEY UPDATE`, and `DELETE` only so expired windows can be
swept. The migration job itself also needs DDL privileges while migrations are
being applied; shared-host users often simply have all privileges on their own
database, which is less tight but operational.

## Integrity controls, in order of preference

`01_ARCHITECTURE.md` requires an append-only run log. Shared PHP hosting rarely
grants `TRIGGER` or custom `GRANT`, so there is a ladder. The application always
computes and stores a hash chain, so the third control is always active:

1. **Least privilege (preferred).** The API user must not be able to rewrite
   event history, but it must be able to physically erase a whole run:

   ```sql
   GRANT SELECT, INSERT, UPDATE, DELETE ON iliadis_boardsim.runs  TO 'iliadis_boardsim_api'@'localhost';
   GRANT SELECT, INSERT, DELETE ON iliadis_boardsim.run_events   TO 'iliadis_boardsim_api'@'localhost';
   UPDATE iliadis_boardsim.run_events SET option_id = 'A';        -- must fail: no UPDATE
   ```

   Note that `runs` needs `UPDATE` for state transitions, while `run_events`
   deliberately does not. `DELETE` exists only for `DELETE /v1/runs/{id}` and
   retention purge, both of which remove the entire run and its complete event
   chain. The API has no operation that deletes an individual event.

2. **No-update guard trigger (if `TRIGGER` is available).**

   ```sql
   DELIMITER //
   DROP TRIGGER IF EXISTS run_events_no_delete//
   DROP TRIGGER IF EXISTS run_events_append_only//
   CREATE TRIGGER run_events_no_update
   BEFORE UPDATE ON run_events FOR EACH ROW
   BEGIN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'run_events cannot be updated';
   END//
   DELIMITER ;
   ```

   Do **not** install a `BEFORE DELETE` trigger on `run_events`: it blocks the
   required physical-erasure and retention paths. The two `DROP` statements also
   repair a deployment that followed the earlier no-delete guidance.

3. **Hash chain (always active).** Each event stores `prev_event_sha256` and
   `event_sha256` over the canonical payload. `RunService::verifyChain()`
   recomputes the chain and reports the first divergence.

## Which control is active is a deployment fact

`GET /v1/health` reports `integrity_controls`. The methodology page must state
the same list, so the claim is never stronger than the deployment.
