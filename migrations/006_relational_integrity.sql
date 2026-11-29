-- Relational integrity for the run graph and the three pinned artefacts.
--
-- 005 added the complete release identity; this migration makes the database
-- enforce what the service already requires:
--
--   * events and board selections cannot reference a missing run;
--   * all three pinned bundle hashes must name rows in content_bundles, not only
--     policy_sha256 (which 001 already constrained).
--
-- Children cascade on whole-run deletion. That is physical erasure, not a soft
-- delete, and matches bin/purge.php's retention contract.

ALTER TABLE run_events
  ADD CONSTRAINT fk_events_run FOREIGN KEY (run_id) REFERENCES runs (run_id) ON DELETE CASCADE;

ALTER TABLE run_board
  ADD CONSTRAINT fk_board_run FOREIGN KEY (run_id) REFERENCES runs (run_id) ON DELETE CASCADE;

ALTER TABLE runs
  ADD CONSTRAINT fk_runs_regulatory FOREIGN KEY (regulatory_bundle_sha256)
    REFERENCES content_bundles (bundle_sha256),
  ADD CONSTRAINT fk_runs_content FOREIGN KEY (content_sha256)
    REFERENCES content_bundles (bundle_sha256);

INSERT IGNORE INTO schema_migrations (migration) VALUES ('006_relational_integrity.sql');
