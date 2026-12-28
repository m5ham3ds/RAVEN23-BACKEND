# Composer advisory remediation — 28 December 2026

**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main`  
**Status:** Dependency lock updated to upstream fixed releases; audit and full CI revalidation pending.

## CI failure diagnosis

The Docker image and security-scan jobs stopped during the production Composer image build, before the image scanner or feature tests. `composer audit` had just received three newly published advisories:

- `egulias/email-validator` 4.0.5: SMTP CRLF command injection and quadratic CPU use on long Unicode domain labels.
- `league/commonmark` 2.11.2: denial of service through repeated/unlimited Embed extension fetching.

These were not caused by the release-policy code. The Auth regression suite passed, while Composer audit stopped Docker/security image builds.

## Remediation

- Updated the lock from `egulias/email-validator` 4.0.5 to **4.0.7**, upstream tagged commit `e5e9c9f956ab8539002cc7c5569f119cd7b599b5`.
- Updated `league/commonmark` 2.11.2 to **2.12.0**, upstream signed tag commit `10aa7e58cf977bd51c3207d9b2535681b1d3d0c6`.
- Both upstream versions preserve the existing runtime dependency requirements; no advisory IDs were ignored, and Composer audit remains enabled.

## Acceptance

The dependency remediation is not accepted until Composer audit, Docker build, image scan, Auth regression, Pint and PostgreSQL integration gates pass on the resulting main SHA.


## Additional advisory — nette/utils / GHSA-hccp-p4jh-xqp3

The December 26 Composer advisory feed identified the `nette/utils` 4.1.6 quadratic-time denial of service in `Strings::toAscii()` / `webalize()`. Upstream released `v4.1.7` on December 26, 2026; its release notes explicitly state that both functions now take linear time for very long runs of Greek vowels. The lock now points to the v4.1.7 upstream tag commit `08d394957db169a7295fcd455f63af200721610d`. Composer audit remains fully enabled.
