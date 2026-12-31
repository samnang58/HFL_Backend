# Pre-production readiness

PR #6 prepares the production candidate and offline release controls. Complete these checks before approving a live cutover.

- [ ] **Backend.** Review final CI at the release revision. Rehearse the migration and verify Laravel readiness, MySQL TLS, private database access, authenticated API behavior, and storage permissions with isolated data.
- [ ] **Frontend.** Confirm the pinned frontend revision matches the approved backend and Nginx images. Verify login, API routing, uploads, and private downloads through the production-style HTTPS proxy.
- [ ] **Deployment.** Review the exact image digests and sealed handoff checksum. Rehearse the dry run on staging, confirm host TLS, secrets, storage and disk headroom, and obtain separate approval for the target and cutover. Publication and the future restricted SSH receiver remain disabled. [Release handoff](production-release-handoff.md)
- [ ] **Rollback.** Retain both sealed releases and a fresh encrypted backup with verified restore evidence. Rehearse the previous app against the current schema and migration ledger. Use application-only rollback when the offline validator passes. Keep the current database and volumes intact. [Rollback runbook](production-rollback.md)
- [ ] **Live integrations.** Keep customer Telegram, partner ingress, workers, scheduler, R2 uploads, and developer alerts disabled until their own acceptance and approval. Confirm backup and monitor ownership and validate the host timers before enabling them. [Monitoring](production-monitoring.md) · [Telegram staging](telegram-staging-runbook.md) · [Off-site backups](mysql-backup-r2.md)
