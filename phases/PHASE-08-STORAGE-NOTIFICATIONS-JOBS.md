name: RAVEN23 Pint Format Validation

on:
  push:
    branches: [main]
  pull_request:
    branches: [main]
  workflow_dispatch:

permissions:
  contents: read

jobs:
  format-changed-php:
    name: Validate changed PHP files with Laravel Pint
    runs-on: ubuntu-latest
    timeout-minutes: 30
    steps:
      - name: Check out the full pull request history
        uses: actions/checkout@v7.0.1
        with:
          fetch-depth: 0

      - name: Determine changed PHP files against base
        id: changed
        shell: bash
        run: |
          set -euo pipefail
          case "$GITHUB_EVENT_NAME" in
            pull_request)
              git fetch origin "$GITHUB_BASE_REF"
              mapfile -t changed_php < <(git diff --name-only "origin/$GITHUB_BASE_REF...$GITHUB_SHA" -- '*.php')
              ;;
            push|workflow_dispatch)
              if git rev-parse "$GITHUB_SHA^" >/dev/null 2>&1; then
                mapfile -t changed_php < <(git diff --name-only "$GITHUB_SHA^" "$GITHUB_SHA" -- '*.php')
              else
                mapfile -t changed_php < <(git diff-tree --root -r --no-commit-id --name-only "$GITHUB_SHA" -- '*.php')
              fi
              ;;
            *)
              echo "::error::Unsupported event for changed-file detection: $GITHUB_EVENT_NAME"
              exit 1
              ;;
          esac
          if [ "${#changed_php[@]}" -eq 0 ]; then
            echo "No changed PHP files require Pint validation."
            echo "has_files=false" >> "$GITHUB_OUTPUT"
            exit 0
          fi
          printf '%s\n' "${changed_php[@]}" > "$RUNNER_TEMP/changed-php-files.txt"
          echo "has_files=true" >> "$GITHUB_OUTPUT"
          printf 'Files to validate:\n%s\n' "${changed_php[@]}"

      - name: Build development Composer image
        if: steps.changed.outputs.has_files == 'true'
        run: docker build --target postgres-test --pull -t raven23-pint:ci .

      - name: Verify changed PHP files conform to Pint
        if: steps.changed.outputs.has_files == 'true'
        shell: bash
        run: |
          set -euo pipefail
          mapfile -t changed_php < "$RUNNER_TEMP/changed-php-files.txt"
          docker run --rm \
            -v "$GITHUB_WORKSPACE:/workspace" \
            -w /workspace \
            --entrypoint php \
            raven23-pint:ci \
            /opt/raven/vendor/bin/pint --test "${changed_php[@]}"
