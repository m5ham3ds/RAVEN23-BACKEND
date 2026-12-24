# Composer security remediation — league/commonmark — 24 December 2026

**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Scope:** dependency-lock correction; no application/API/schema change.

## Failure evidence

The repository review exposed two failed Backend CI gates on commit `d81fd7467d9ec5d56a3d4f39c886039ffc58a763`:

- Security run `51505211257`, job `159173171469`: Gitleaks and source-filesystem scan completed successfully; the production-image build step failed before Trivy image scanning.
- Docker run `51505211300`, job `159173172142`: the production FrankenPHP build failed at the same shared PHP build-stage dependency check.
- Authentication run `51505211232` and Pint run `51505211223` succeeded.

The failing command chain runs `composer validate --strict`, `composer install`, `composer audit`, and then the required PHP-extension assertion. The Composer audit reported one Medium advisory, `PKSA-pfdn-kcbw-n4m7` / `GHSA-3jp3-hwvj-8g9p`, against locked `league/commonmark 2.10.11`. The affected range is `>=2.6.0,<2.11.1`; the first upstream fix was 2.11.1. The build's final error text points at the whole chained RUN instruction, but the extension check was not the cause: the audit returned non-zero before that final assertion completed.

## Remediation

- Updated the Composer lock entry for `league/commonmark` from `2.10.11` to `2.11.2`, using upstream release commit `e1721303431039810a04f0adab57fa1f84524bd7`.
- Version 2.11.2 is newer than the advisory's patched 2.11.1 release and retains the same runtime dependency constraints. Its development branch alias is `2.12-dev`.
- No advisory-ignore entry was added. `composer.json` was not changed; the application does not directly import this transitive Markdown parser.
- The Dockerfile and Security workflow remain fail-closed: `composer audit` still runs before packaging and Trivy image scanning.

## Validation

- The failure history above is preserved with exact run/job identifiers.
- New Docker, Security, Authentication and Pint workflows were triggered by the lock/remediation commit. Their results remain **PENDING** until GitHub reports completion on that exact commit.
- Acceptance requires Docker image build and test, Trivy image scan and fixable HIGH/CRITICAL gate, Authentication tests, and Pint all to pass on the same Backend commit.
- No production database, secret, cloud resource, provider, or deployment was touched.
