# Changelog

All notable changes to `rta/api-health` are documented here.
This project follows [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-11-28

### Added
- Auto-discovered `ApiHealthServiceProvider` (Laravel 9-13, PHP 8.1+) that registers `health:check` in the scheduler (`schedule` config, default hourly, `withoutOverlapping`).
- `config/api-health.php` with env-driven `defaults` and per-monitor options, validated at runtime with clear errors.
- Checks: timing, classified transport errors (timeout, DNS, SSL, connection), `expected_status`, `body_contains`, `json` rules with operators, custom `ResponseChecker` classes.
- Request options: `method`, `headers`, `query`, `body` (json/form/raw), `auth` (bearer, basic, OAuth2 client credentials), `verify_ssl`.
- Secret masking in stored errors and body excerpts.
- `api_health_logs` table: one row per status change (went down / recovered, with downtime).
- Emails on status change only (`HealthAlert`: went down / recovered); mail failures are logged and don't break the check.
- `Health` facade (`isUp`, `isDown`, `status`, `all`) and `health:status` command.
