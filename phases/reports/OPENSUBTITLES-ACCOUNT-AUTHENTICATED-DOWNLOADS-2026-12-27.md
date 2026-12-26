# OpenSubtitles account-authenticated download integration

- Date: 27 December 2026
- Repository: \`m5ham3ds/RAVEN23-BACKEND\`
- Branch: \`main\`
- Status: implementation prepared for CI; Render credentials remain owner-managed.

## Scope

Implement account-authenticated OpenSubtitles downloads in the Laravel backend only. The Flutter app and Render environment values are not modified.

## Runtime contract

- \`OPENSUBTITLES_API_KEY\` identifies the RAVEN23 API consumer.
- \`OPENSUBTITLES_USERNAME\` and \`OPENSUBTITLES_PASSWORD\` authenticate the OpenSubtitles account.
- \`POST /login\` is called only on a cache miss or a rejected JWT. The login call is serialized with a shared cache lock and rate-limited to one request per second.
- The returned \`base_url\` is validated against the official standard and VIP API hosts. VIP subtitle searches include the bearer token; normal public searches retain API-key authentication.
- \`POST /download\` sends both \`Api-Key\` and \`Authorization: Bearer\`.
- The JWT is cached encrypted with Laravel \`APP_KEY\`, with cache lifetime derived from its JWT \`exp\` claim plus a safety margin. A 401 invalidates the rejected session, performs one re-login and retries once.
- Credentials rejected by OpenSubtitles are not repeatedly retried for the same credential fingerprint. Updating any environment value changes the fingerprint.
- Temporary file URLs are still fetched through the existing HTTPS provider-domain allowlist. No provider credentials or bearer tokens are forwarded to the temporary file host.
- No secrets are written to Git, CI configuration, logs, API responses, or the APK.

## Owner-managed Render values

Add these variables under the existing \`RAVEN23-BACKEND\` service:

\`\`\`env
OPENSUBTITLES_API_KEY=
OPENSUBTITLES_USERNAME=
OPENSUBTITLES_PASSWORD=
\`\`\`

Do not populate real values in this report or in the repository. OpenSubtitles search can operate with the API key alone; authenticated downloads require all three variables.

## Automated verification

CI is triggered by the implementation commit. This report will be updated with the exact workflow run IDs and outcomes after completion. No real OpenSubtitles credentials are used by CI; HTTP interactions are covered with fakes. Live-provider verification requires the owner to supply the three Render values.
