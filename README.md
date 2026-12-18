# HFL Backend

Laravel API for the HFL Logistics System. This repository contains the backend application snapshot.

## Development

Use the PHP version and extensions required by `composer.json`. Install dependencies with `composer install`. Start from `.env.example`, configure only an isolated development database, and use synthetic data. Keep real external integrations disabled unless separately approved.

Do not use local setup commands against production or operational databases. Production deployment configuration and the release runbook remain in the original HFL monorepo and were not migrated in this split.
