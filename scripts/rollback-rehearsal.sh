#!/usr/bin/env bash
set -Eeuo pipefail
: "$GITHUB_SHA" "$GITHUB_WORKSPACE" "$GITHUB_RUN_ID" "$RUNNER_TEMP"

target="$GITHUB_WORKSPACE/phases/release/rollback-target.json"
evidence="$GITHUB_WORKSPACE/release-evidence"
rollback_sha="$(jq -er '.rollbackTarget.commit' "$target")"
[[ "$rollback_sha" =~ ^[0-9a-f]{40}$ ]]
test "$rollback_sha" != "$GITHUB_SHA"
git cat-file -e "$rollback_sha^{commit}"

context="$(mktemp -d "$RUNNER_TEMP/rollback-context.XXXXXX")"
current_image="raven23-backend:sha-$GITHUB_SHA"
rollback_image="raven23-backend:rollback-$rollback_sha"
current_name="raven23-rollback-current-$GITHUB_RUN_ID"
rollback_name="raven23-rollback-old-$GITHUB_RUN_ID"
active_file="$RUNNER_TEMP/rollback-active-$GITHUB_RUN_ID.txt"
proxy_log="$RUNNER_TEMP/rollback-proxy-$GITHUB_RUN_ID.log"
proxy_pid=""
cleanup() {
  if [ -n "$proxy_pid" ]; then kill "$proxy_pid" >/dev/null 2>&1 || true; wait "$proxy_pid" >/dev/null 2>&1 || true; fi
  docker rm -f "$current_name" "$rollback_name" >/dev/null 2>&1 || true
  rm -f "$active_file" "$active_file.next"
  rm -rf "$context"
}
trap cleanup EXIT
trap 'status=$?; printf "::error::Rollback rehearsal failed at line %s: %s (exit %s)\\n" $LINENO "$BASH_COMMAND" "$status" >&2' ERR
mkdir -p "$evidence"

docker tag raven23-backend:ci "$current_image"
git archive "$rollback_sha" | tar -x -C "$context"

# Rebuild the previous application source with the exact current security-fix
# build recipe and Composer lock. The historical manifest may differ only by
# the Carbon constraint added for the current security floor. Reject all other
# manifest changes, then use the current manifest and lock as a matched pair.
if ! cmp -s "$context/composer.json" "$GITHUB_WORKSPACE/composer.json"; then
  python3 - "$context/composer.json" "$GITHUB_WORKSPACE/composer.json" <<'PYTHON'
import json
import sys
from pathlib import Path

historical_path = Path(sys.argv[1])
current_path = Path(sys.argv[2])
historical = json.loads(historical_path.read_text(encoding="utf-8"))
current = json.loads(current_path.read_text(encoding="utf-8"))

historical_require = historical.get("require")
current_require = current.get("require")
if not isinstance(historical_require, dict) or not isinstance(current_require, dict):
    raise SystemExit("Composer manifests do not have a valid require object.")

historical_require["nesbot/carbon"] = current_require.get("nesbot/carbon")
if historical != current:
    raise SystemExit(
        "Rollback composer.json differs beyond the reviewed nesbot/carbon security constraint."
    )
historical_path.write_text(
    json.dumps(current, ensure_ascii=False, indent=4) + "\n",
    encoding="utf-8",
)
PYTHON
fi
cmp -s "$context/composer.json" "$GITHUB_WORKSPACE/composer.json"
cp "$GITHUB_WORKSPACE/composer.lock" "$context/composer.lock"
cp "$GITHUB_WORKSPACE/Dockerfile" "$context/Dockerfile"

# The selected rollback source predates account-state sync. Keep it a genuine
# historical application build: do not overlay the new controller, migration
# or feature test into the rollback image. Remove only those three files from
# the copied Dockerfile's current-source existence inventory; the historical
# source test suite and all current hardened runtime/release helpers still run.
python3 - "$context/Dockerfile" <<'PYTHON'
from pathlib import Path
import sys

dockerfile = Path(sys.argv[1])
source = dockerfile.read_text(encoding="utf-8")
historical_only = {
 "app/Http/Controllers/Api/AccountStateSyncController.php":2,
 "tests/Feature/AccountStateSyncTest.php":2,
 "database/migrations/2026_12_25_000027_create_user_account_state_documents.php":2,
 "app/Http/Controllers/Api/AdminAuthController.php":1,
 "app/Http/Controllers/Api/AdminAdministratorsController.php":1,
 "app/Http/Controllers/Api/AdminOperationsController.php":1,
 "app/Http/Controllers/Api/AdminReleasesController.php":1,
 "app/Http/Controllers/Api/AdminUserLifecycleController.php":1,
 "app/Http/Controllers/Api/AdminAnnouncementController.php":1,
 "app/Http/Controllers/Api/AdminRuntimeSettingsController.php":1,
 "app/Http/Controllers/Api/UserAnnouncementController.php":1,
 "app/Http/Middleware/AuthenticateAdminSession.php":1,
 "app/Http/Middleware/RequireActiveUserAccount.php":1,
 "app/Http/Middleware/PlatformAvailability.php":1,
 "database/migrations/2026_12_25_000028_create_admin_access_tables.php":1,
 "database/migrations/2026_12_26_000029_create_admin_releases_table.php":1,
 "database/migrations/2026_12_26_000030_create_admin_operational_tables.php":1,
 "tests/Feature/AdminAuthenticationTest.php":1,
 "tests/Feature/AdminOperationsTest.php":1,
 "app/Http/Controllers/Api/SupportTicketController.php":1,
 "app/Http/Controllers/Api/AdminSupportTicketController.php":1,
 "app/Console/Commands/PruneSupportTickets.php":1,
 "database/migrations/2027_01_02_000039_create_support_ticket_tables.php":1,
 "config/support_tickets.php":1,
 "tests/Feature/SupportTicketsTest.php":1,
 "tests/Feature/SupportTicketRetentionTest.php":1,
}
for relative_path, expected_count in historical_only.items():
 count=source.count(relative_path)
 if count!=expected_count: raise SystemExit(f"Expected {expected_count} Dockerfile entries for {relative_path}; found {count}.")
 source=source.replace(relative_path,"")
dockerfile.write_text(source, encoding="utf-8")
PYTHON

# The rollback build intentionally uses an older application source archive
# with the current hardened Dockerfile. Overlay the current release-only
# migration helper, the current entrypoint that invokes it, and its
# operational regression test because the current Dockerfile references them
# even when the historical application source predates these release guards.
mkdir -p "$context/docker" "$context/tests/Operational"
cp "$GITHUB_WORKSPACE/docker/entrypoint.sh" "$context/docker/entrypoint.sh"
cp "$GITHUB_WORKSPACE/docker/run-release-migrations.sh" "$context/docker/run-release-migrations.sh"
cp "$GITHUB_WORKSPACE/tests/Operational/entrypoint-migration-guard.sh" "$context/tests/Operational/entrypoint-migration-guard.sh"

docker build --pull \
  --build-arg "RAVEN23_SOURCE_COMMIT=$rollback_sha" \
  --build-arg "RAVEN23_DEPENDENCY_LOCK_COMMIT=$GITHUB_SHA" \
  -t "$rollback_image" "$context"

image_sha() {
  docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$1" | sed -n 's/^RAVEN23_SOURCE_COMMIT=//p' | tail -n 1
}
image_dependency_lock_sha() {
  docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$1" | sed -n 's/^RAVEN23_DEPENDENCY_LOCK_COMMIT=//p' | tail -n 1
}
test "$(image_sha "$current_image")" = "$GITHUB_SHA"
test "$(image_sha "$rollback_image")" = "$rollback_sha"
test "$(image_dependency_lock_sha "$current_image")" = "$GITHUB_SHA"
test "$(image_dependency_lock_sha "$rollback_image")" = "$GITHUB_SHA"
current_digest="$(docker image inspect --format '{{.Id}}' "$current_image")"
rollback_digest="$(docker image inspect --format '{{.Id}}' "$rollback_image")"
[[ "$current_digest" =~ ^sha256:[0-9a-f]{64}$ ]]
[[ "$rollback_digest" =~ ^sha256:[0-9a-f]{64}$ ]]
current_platform="$(docker image inspect --format '{{.Os}}/{{.Architecture}}' "$current_image")"
rollback_platform="$(docker image inspect --format '{{.Os}}/{{.Architecture}}' "$rollback_image")"
test "$current_platform" = "$rollback_platform"
test "$(docker image inspect --format '{{.Config.User}}' "$current_image")" = "raven:raven"
test "$(docker image inspect --format '{{.Config.User}}' "$rollback_image")" = "raven:raven"

rollback_archive="$evidence/raven23-backend-rollback-$rollback_sha.docker.tar"
rollback_sbom="$evidence/raven23-backend-rollback.cdx.json"
rollback_syft_log="$RUNNER_TEMP/raven23-rollback-syft.log"
docker save --output "$rollback_archive" "$rollback_image"
rollback_archive_sha="$(sha256sum "$rollback_archive" | awk '{print $1}')"

# Scan the exact Docker archive using Syft's documented scan subcommand.
# Keep the image offline, the archive read-only, and cataloging single-worker
# so runner CPU count cannot expand Syft's default parallel worker pool.
docker pull anchore/syft:v1.57.1
if ! docker run --rm \
  --network none \
  --env SYFT_CHECK_FOR_APP_UPDATE=false \
  --env SYFT_PARALLELISM=1 \
  --volume "$rollback_archive:/input/rollback.tar:ro" \
  --entrypoint /syft \
  anchore/syft:v1.57.1 \
  scan "docker-archive:/input/rollback.tar" \
  --parallelism 1 -vv \
  -o cyclonedx-json > "$rollback_sbom" 2> "$rollback_syft_log"; then
  echo "::error::Syft failed to scan the rollback Docker archive. Diagnostics:" >&2
  tail -n 200 "$rollback_syft_log" >&2 || true
  exit 1
fi
rm -f "$rollback_syft_log"

test -s "$rollback_sbom" || {
  echo "::error::Syft did not create the rollback SBOM file."
  ls -lah "$evidence" || true
  exit 1
}
jq -e '.bomFormat == "CycloneDX" and (.components | type == "array") and (.components | length > 0)' "$rollback_sbom" >/dev/null || {
  echo "::error::Syft output is not a non-empty CycloneDX SBOM."
  jq '{bomFormat, specVersion, componentCount:(.components|length?)}' "$rollback_sbom" || true
  exit 1
}
rollback_sbom_count="$(jq -er '.components | length' "$rollback_sbom")"
rollback_sbom_sha="$(sha256sum "$rollback_sbom" | awk '{print $1}')"
echo "::notice::Rollback SBOM validated: components=$rollback_sbom_count sha256=$rollback_sbom_sha"

base_ref="$(awk '$1 == "FROM" && $0 ~ / AS runtime$/ { print $2; exit }' "$context/Dockerfile")"
jq -n \
  --arg repo "$GITHUB_REPOSITORY" --arg commit "$rollback_sha" --arg workflow_commit "$GITHUB_SHA" \
  --arg run "$GITHUB_RUN_ID" --arg image "$rollback_image" --arg digest "$rollback_digest" \
  --arg platform "$rollback_platform" --arg base "$base_ref" \
  --arg dockerfile "$(sha256sum "$context/Dockerfile" | awk '{print $1}')" \
  --arg composer "$(sha256sum "$context/composer.json" | awk '{print $1}')" \
  --arg lock "$(sha256sum "$context/composer.lock" | awk '{print $1}')" \
  --arg lock_source_commit "$GITHUB_SHA" \
  --arg dockerfile_source_commit "$GITHUB_SHA" \
  --arg archive "$(basename "$rollback_archive")" --arg archive_sha "$rollback_archive_sha" \
  --arg sbom "$(basename "$rollback_sbom")" --arg sbom_sha "$rollback_sbom_sha" \
  --arg sbom_generator "Anchore Syft v1.57.1" --arg sbom_component_count "$rollback_sbom_count" \
  '{
    schemaVersion:1,kind:"raven23.rollback-container-build-provenance",
    source:{repository:$repo,commit:$commit},
    builder:{workflowCommit:$workflow_commit,runId:$run},
    image:{tag:$image,configDigest:$digest,platform:$platform},
    materials:{runtimeBase:$base,dockerfileSourceCommit:$dockerfile_source_commit,composerLockSourceCommit:$lock_source_commit,dockerfileSha256:$dockerfile,composerJsonSha256:$composer,composerLockSha256:$lock},
    artifacts:{dockerArchive:{file:$archive,sha256:$archive_sha},sbom:{file:$sbom,format:"CycloneDX JSON",generator:$sbom_generator,componentCount:($sbom_component_count|tonumber),sha256:$sbom_sha}}
  }' > "$evidence/raven23-backend-rollback.provenance.json"

port() { python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()'; }
current_port="$(port)"
rollback_port="$(port)"
proxy_port="$(port)"
while [ "$current_port" = "$rollback_port" ] || [ "$current_port" = "$proxy_port" ] || [ "$rollback_port" = "$proxy_port" ]; do proxy_port="$(port)"; done
echo "::notice::Rollback rehearsal ports allocated; starting disposable non-root containers."

run_image() {
  docker run -d --name "$1" -p "127.0.0.1:$2:10000" \
    -e APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' -e APP_ENV=production -e APP_DEBUG=false \
    -e DB_CONNECTION=pgsql -e DB_HOST=127.0.0.1 -e DB_PORT=1 -e DB_DATABASE=unavailable \
    -e DB_USERNAME=unavailable -e DB_PASSWORD=unavailable -e DB_URL= \
    -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync "$3" >/dev/null
}
wait_up() {
  for attempt in $(seq 1 45); do
    if curl --silent --show-error --fail --max-time 3 "http://127.0.0.1:$2/up" >/dev/null; then return 0; fi
    sleep 2
  done
  docker logs "$1" || true
  return 1
}
run_image "$current_name" "$current_port" "$current_image"
run_image "$rollback_name" "$rollback_port" "$rollback_image"
wait_up "$current_name" "$current_port"
echo "::notice::Current candidate liveness passed."
wait_up "$rollback_name" "$rollback_port"
echo "::notice::Rollback target liveness passed."
for port_value in "$current_port" "$rollback_port"; do
  ready="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 4 "http://127.0.0.1:$port_value/ready" || true)"
  echo "::notice::Database-free readiness for port $port_value returned HTTP $ready (expected 503)."
  test "$ready" = "503"
done

printf '%s\n' "$current_port" > "$active_file"
python3 "$GITHUB_WORKSPACE/scripts/rollback-traffic-proxy.py" --backend-file "$active_file" --port "$proxy_port" > "$proxy_log" 2>&1 &
proxy_pid=$!
probe() {
  headers="$(mktemp)"
  body="$(mktemp)"
  status="$(curl -sS -o "$body" -D "$headers" -w '%{http_code}' --max-time 5 "http://127.0.0.1:$proxy_port/up" || true)"
  backend_port="$(tr -d '\r' < "$headers" | awk 'tolower($1) == "x-raven23-backend-port:" { value=$2 } END { print value }')"
  ok=false
  if [ "$status" = "200" ] && [ "$backend_port" = "$1" ]; then ok=true; fi
  if [ "$ok" != "true" ]; then
    echo "::error::Proxy route probe expected HTTP 200 from backend port $1; received HTTP $status and backend header '$backend_port'." >&2
    cat "$headers" "$body" "$proxy_log" >&2 || true
  fi
  rm -f "$headers" "$body"
  test "$ok" = "true"
}
proxy_ready=false
for attempt in $(seq 1 30); do
  if python3 -c 'import socket,sys; s=socket.socket(); s.settimeout(1); s.connect(("127.0.0.1", int(sys.argv[1]))); s.close()' "$proxy_port" 2>/dev/null; then
    proxy_ready=true
    break
  fi
  if ! kill -0 "$proxy_pid" >/dev/null 2>&1; then
    echo "::error::Loopback proxy process exited before opening its listener." >&2
    cat "$proxy_log" >&2 || true
    exit 1
  fi
  sleep 1
done
if [ "$proxy_ready" != "true" ]; then
  echo "::error::Loopback proxy did not open port $proxy_port within 30 seconds." >&2
  cat "$proxy_log" >&2 || true
  exit 1
fi
echo "::notice::Loopback proxy listener is accepting TCP connections."
probe "$current_port"
echo "::notice::Loopback proxy successfully routed HTTP 200 to the current candidate."

docker stop "$current_name" >/dev/null
failed_status="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 4 "http://127.0.0.1:$proxy_port/up" || true)"
echo "::notice::Stopped candidate produced proxy HTTP $failed_status (expected 502)."
test "$failed_status" = "502"
printf '%s\n' "$rollback_port" > "$active_file.next"
mv "$active_file.next" "$active_file"
probe "$rollback_port"
echo "::notice::Traffic successfully switched to rollback target."


jq -n \
  --arg current "$GITHUB_SHA" --arg current_image "$current_image" --arg current_digest "$current_digest" \
  --arg old "$rollback_sha" --arg old_image "$rollback_image" --arg old_digest "$rollback_digest" \
  --arg before "$current_port" --arg failed "$failed_status" --arg after "$rollback_port" \
  --arg timestamp "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
  '{
    schemaVersion:1,kind:"raven23.isolated-rollback-rehearsal",result:"passed",timestampUtc:$timestamp,
    trigger:"stopped current candidate container to simulate release failure",
    currentRelease:{commit:$current,image:$current_image,configDigest:$current_digest,runtimeUser:"raven:raven",readinessWithoutDatabase:503},
    rollbackTarget:{commit:$old,image:$old_image,configDigest:$old_digest,runtimeUser:"raven:raven",readinessWithoutDatabase:503},
    trafficSwitch:{implementation:"loopback-only HTTP proxy with atomic backend-port file",beforeFailureBackendPort:$before,simulatedFailureStatus:($failed|tonumber),afterRollbackBackendPort:$after,postRollbackHttpStatus:200,outcome:"PASS"},
    safety:{productionDatabaseUsed:false,productionSecretsUsed:false,deploymentPerformed:false,registryPushPerformed:false}
  }' > "$evidence/rollback-rehearsal.json"

printf 'rollback_sha=%s\n' "$rollback_sha" >> "$GITHUB_OUTPUT"
printf 'rollback_image_tag=%s\n' "$rollback_image" >> "$GITHUB_OUTPUT"
printf 'rollback_config_digest=%s\n' "$rollback_digest" >> "$GITHUB_OUTPUT"
printf 'rollback_platform=%s\n' "$rollback_platform" >> "$GITHUB_OUTPUT"
printf 'rollback_archive_file=%s\n' "$(basename "$rollback_archive")" >> "$GITHUB_OUTPUT"
printf 'rollback_archive_sha256=%s\n' "$rollback_archive_sha" >> "$GITHUB_OUTPUT"
printf 'rollback_sbom_sha256=%s\n' "$rollback_sbom_sha" >> "$GITHUB_OUTPUT"
printf 'rollback_sbom_generator=%s\n' "Anchore Syft v1.57.1" >> "$GITHUB_OUTPUT"
printf 'rollback_sbom_component_count=%s\n' "$rollback_sbom_count" >> "$GITHUB_OUTPUT"
printf 'current_image_tag=%s\n' "$current_image" >> "$GITHUB_OUTPUT"
printf 'current_config_digest=%s\n' "$current_digest" >> "$GITHUB_OUTPUT"
printf 'current_platform=%s\n' "$current_platform" >> "$GITHUB_OUTPUT"
{
  echo "## Isolated rollback rehearsal"
  echo "- Current commit $GITHUB_SHA: config digest $current_digest"
  echo "- Previous commit $rollback_sha: config digest $rollback_digest"
  echo "- HTTP route: current 200 → simulated failure 502 → rollback 200"
  echo "- Both containers ran non-root; readiness returned 503 without a database."
  echo "- No production database/secrets, deployment, registry push or AWS resource."
} >> "$GITHUB_STEP_SUMMARY"
rm -f "$proxy_log"
