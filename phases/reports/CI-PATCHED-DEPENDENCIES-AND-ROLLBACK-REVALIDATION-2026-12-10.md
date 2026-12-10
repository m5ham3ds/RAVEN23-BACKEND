# CI Acceptance — Patched Composer Lock and Rollback Baseline

**Date:** 10 December 2026  
**Accepted candidate:** `4981ade08ded1c607b88f2414d7ee9d91fe398c9`  
**Documentation/metadata close-out parent:** `da86f13939b84ebc83d38e5faec522174bfcbe98`  
**Branch policy:** `main` only.

## Exact-SHA CI evidence

All four required gates completed successfully on candidate SHA `4981ade08ded1c607b88f2414d7ee9d91fe398c9`:

| Gate | Run | Conclusion |
|---|---:|---|
| Docker validation #778 | [48592379194](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379194) | SUCCESS |
| Security scans #524 | [48592379181](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379181) | SUCCESS |
| Authentication regression #400 | [48592379273](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379273) | SUCCESS |
| Pint format #522 | [48592379253](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379253) | SUCCESS |

## Dependency correction

- `laravel/framework`: `v13.46.0`; manifest floor `^13.46`.
- `guzzlehttp/guzzle`: `8.6.5`; manifest floor `^8.6.5`.
- `symfony/http-foundation` and `symfony/http-kernel`: `v8.2.1`.
- `nesbot/carbon`: `3.15.2`.
- Composer validation and audit remained enabled. Only two exact advisory identifiers have documented Composer metadata false-positive exceptions: `PKSA-4hy6-m98j-dz9f` and `PKSA-8qx3-n5y5-vvnd`; other advisory checks remain active.

## Rollback correction and release evidence

Docker #778 rebuilt the selected rollback baseline `e434dda051b139388fa6baf95cebf547a53b505b`, whose lock contains the patched Laravel/Guzzle/Carbon versions. The isolated loopback traffic rehearsal passed: current candidate HTTP 200, simulated outage HTTP 502, rollback HTTP 200. The Docker workflow also signed and verified SLSA provenance and SBOM attestations for current and rollback image archives and the immutable release manifest.

The earlier Docker #777 failure was caused by the former rollback target `82efe5dde85b7a3a7e17873f65ad3f91285ee955`, which still had an affected Laravel release. That obsolete target was replaced; Composer audit was not bypassed.

## Scope boundaries and next phase

This report records CI acceptance and evidence only. No production deployment, registry push, production database/secrets, provider provisioning, AWS resource, or paid service was used.

Section D4 is complete as a static bounded-pull readiness audit. No RecentlyWatched API/controller/schema behavior changed. D1 is still a non-approved contract draft; D2/D3/D4 runtime work remains gated by its owner decisions, and D5 remains app-owned under D-054.
