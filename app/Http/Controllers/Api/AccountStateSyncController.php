<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountStateSyncController extends Controller
{
    private const MAX_DOCUMENT_BYTES = 1048576;

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'collection' => ['required', 'in:search_history,manga_state,account_preferences'],
            'since_revision' => ['sometimes', 'integer', 'min:0', 'prohibits:upload_only'],
            'base_revision' => ['required_with:payload', 'integer', 'min:0'],
            'operation_id' => ['required_with:payload', 'uuid'],
            'payload' => ['sometimes', 'array'],
            'base_payload' => ['sometimes', 'array'],
            'upload_only' => ['sometimes', 'boolean'],
        ]);

        $collection = (string) $data['collection'];
        $hasPayload = array_key_exists('payload', $data);
        $payload = $data['payload'] ?? [];
        $basePayload = $data['base_payload'] ?? [];
        $uploadOnly = (bool) ($data['upload_only'] ?? false);
        if ($uploadOnly && (! $hasPayload || ! array_key_exists('base_payload', $data))) {
            return response()->json([
                'success' => false,
                'code' => 'upload_only_payload_required',
                'message' => 'Upload-only account-state writes require both payload and base_payload.',
            ], 422);
        }
        if ($hasPayload) {
            $error = $this->validatePayload($collection, $payload);
            if ($error !== null) {
                return response()->json([
                    'success' => false,
                    'code' => 'invalid_account_state_payload',
                    'message' => $error,
                ], 422);
            }
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (strlen($encoded) > self::MAX_DOCUMENT_BYTES) {
                return response()->json([
                    'success' => false,
                    'code' => 'account_state_too_large',
                    'message' => 'The account-state document exceeds the 1 MiB limit.',
                ], 422);
            }
            if ($uploadOnly) {
                $baseError = $this->validatePayload($collection, $basePayload);
                if ($baseError !== null) {
                    return response()->json([
                        'success' => false,
                        'code' => 'invalid_account_state_base_payload',
                        'message' => $baseError,
                    ], 422);
                }
                $baseEncoded = json_encode($basePayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (strlen($baseEncoded) > self::MAX_DOCUMENT_BYTES) {
                    return response()->json([
                        'success' => false,
                        'code' => 'account_state_base_too_large',
                        'message' => 'The account-state base document exceeds the 1 MiB limit.',
                    ], 422);
                }
            }
        }

        $userId = (int) $request->user()->getAuthIdentifier();
        $serverTime = (int) floor(microtime(true) * 1000);
        $sinceRevision = (int) ($data['since_revision'] ?? ($data['base_revision'] ?? 0));
        $result = DB::transaction(function () use ($data, $collection, $hasPayload, $payload, $basePayload, $uploadOnly, $userId, $serverTime, $sinceRevision): array {
            $connection = DB::connection();
            $now = now();
            $connection->table('user_account_state_documents')->insertOrIgnore([
                'user_id' => $userId,
                'collection' => $collection,
                'revision' => 0,
                'payload' => json_encode([], JSON_THROW_ON_ERROR),
                'updated_at_utc' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $document = $connection->table('user_account_state_documents')
                ->where('user_id', $userId)
                ->where('collection', $collection)
                ->lockForUpdate()
                ->first();
            if ($document === null) {
                throw new \RuntimeException('Account state could not be initialized.');
            }
            $revision = (int) $document->revision;
            $current = json_decode((string) $document->payload, true);
            if (is_array($current) === false) $current = [];

            if ($hasPayload) {
                $normalized = [
                    'collection' => $collection,
                    'base_revision' => (int) $data['base_revision'],
                    'payload' => $this->canonicalize($payload),
                    'base_payload' => $this->canonicalize($basePayload),
                    'upload_only' => $uploadOnly,
                ];
                $fingerprint = hash('sha256', json_encode($this->canonicalize($normalized), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $operationId = (string) $data['operation_id'];
                $receipt = $connection->table('user_account_state_operations')
                    ->where('user_id', $userId)
                    ->where('collection', $collection)
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->first();
                if ($receipt !== null) {
                    if (hash_equals((string) $receipt->payload_hash, $fingerprint) === false) {
                        return ['operation_id_reused' => true, 'revision' => $revision, 'payload' => $current];
                    }
                    return ['replayed' => true, 'revision' => $revision, 'payload' => $uploadOnly ? null : $current, 'updated_at_utc' => (int) $document->updated_at_utc, 'upload_only' => $uploadOnly];
                }
                $conflict = (int) $data['base_revision'] !== $revision;
                if ($conflict && ! $uploadOnly) {
                    return ['conflict' => true, 'revision' => $revision, 'payload' => $current, 'updated_at_utc' => (int) $document->updated_at_utc];
                }
                $next = $uploadOnly && $conflict
                    ? $this->mergeUploadOnly($collection, $current, $payload, $basePayload)
                    : $this->canonicalize($payload);
                if ($next !== $this->canonicalize($current)) {
                    $revision++;
                    $connection->table('user_account_state_documents')
                        ->where('id', $document->id)
                        ->update([
                            'payload' => json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                            'revision' => $revision,
                            'updated_at_utc' => $serverTime,
                            'updated_at' => now(),
                        ]);
                    $current = $next;
                }
                $connection->table('user_account_state_operations')->insert([
                    'user_id' => $userId,
                    'collection' => $collection,
                    'operation_id' => $operationId,
                    'payload_hash' => $fingerprint,
                    'revision' => $revision,
                    'created_at' => now(),
                ]);
            }

            if ($sinceRevision > $revision && ! $uploadOnly) {
                return ['revision_ahead' => true, 'revision' => $revision, 'payload' => $current];
            }
            $includePayload = $hasPayload || $sinceRevision === 0 || $sinceRevision < $revision;
            return [
                'revision' => $revision,
                'payload' => $uploadOnly ? null : ($includePayload ? $current : null),
                'updated_at_utc' => (int) $document->updated_at_utc,
                'changed' => $sinceRevision < $revision,
                'full' => $sinceRevision === 0,
                'conflict' => $conflict ?? false,
                'replayed' => false,
                'upload_only' => $uploadOnly,
            ];
        });

        if (($result['operation_id_reused'] ?? false) === true) {
            return response()->json(['success' => false, 'code' => 'operation_id_reused'], 409);
        }
        if (($result['revision_ahead'] ?? false) === true) {
            return response()->json(['success' => false, 'code' => 'revision_ahead', 'server_revision' => $result['revision']], 422);
        }

        return response()->json([
            'success' => true,
            'collection' => $collection,
            'server_revision' => (int) $result['revision'],
            'server_time_utc' => $serverTime,
            'updated_at_utc' => (int) ($result['updated_at_utc'] ?? $serverTime),
            'payload' => $result['payload'],
            'changed' => (bool) ($result['changed'] ?? false),
            'full' => (bool) ($result['full'] ?? false),
            'conflict' => (bool) ($result['conflict'] ?? false),
            'replayed' => (bool) ($result['replayed'] ?? false),
            'upload_only' => (bool) ($result['upload_only'] ?? false),
        ]);
    }

    private function mergeUploadOnly(
        string $collection,
        array $remote,
        array $local,
        array $base,
    ): array {
        if ($collection === 'search_history') {
            $normalize = static function (mixed $value): array {
                if (! is_array($value)) return [];
                $items = [];
                $seen = [];
                foreach ($value as $item) {
                    if (! is_string($item)) continue;
                    $item = trim($item);
                    $identity = mb_strtolower($item);
                    if ($item !== '' && ! isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $items[] = $item;
                    }
                }

                return array_slice($items, 0, 100);
            };
            $result = ['schema_version' => 1];
            foreach (['mobile', 'tv'] as $field) {
                $left = $normalize($local[$field] ?? []);
                $right = $normalize($remote[$field] ?? []);
                $previous = $normalize($base[$field] ?? []);
                if ($left === $previous) {
                    $result[$field] = $right;
                } elseif ($right === $previous) {
                    $result[$field] = $left;
                } else {
                    $result[$field] = $normalize(array_merge($left, $right));
                }
            }

            return $this->canonicalize($result);
        }

        if ($collection === 'manga_state') {
            $result = ['schema_version' => 1];
            foreach (['progress', 'saved_works', 'reading_statuses', 'work_preferences', 'bindings'] as $field) {
                $left = is_array($local[$field] ?? null) ? $local[$field] : [];
                $right = is_array($remote[$field] ?? null) ? $remote[$field] : [];
                $previous = is_array($base[$field] ?? null) ? $base[$field] : [];
                $merged = [];
                $keys = array_unique([...array_keys($left), ...array_keys($right), ...array_keys($previous)]);

                foreach ($keys as $key) {
                    $hasLocal = array_key_exists($key, $left);
                    $hasRemote = array_key_exists($key, $right);
                    $hasBase = array_key_exists($key, $previous);
                    $localValue = $left[$key] ?? null;
                    $remoteValue = $right[$key] ?? null;
                    $baseValue = $previous[$key] ?? null;
                    $localChanged = $hasLocal !== $hasBase || ($hasLocal && $hasBase && $localValue !== $baseValue);
                    $remoteChanged = $hasRemote !== $hasBase || ($hasRemote && $hasBase && $remoteValue !== $baseValue);

                    if ($localChanged && ! $remoteChanged) {
                        if ($hasLocal) $merged[$key] = $localValue;
                        continue;
                    }
                    if ($remoteChanged && ! $localChanged) {
                        if ($hasRemote) $merged[$key] = $remoteValue;
                        continue;
                    }
                    if ($hasLocal && $hasRemote) {
                        if (is_array($localValue) && is_array($remoteValue)) {
                            $localStamp = (int) ($localValue['updatedAtUtc'] ?? $localValue['updatedAt'] ?? 0);
                            $remoteStamp = (int) ($remoteValue['updatedAtUtc'] ?? $remoteValue['updatedAt'] ?? 0);
                            $merged[$key] = $localStamp > $remoteStamp ? $localValue : $remoteValue;
                        } else {
                            // On an unresolvable same-key conflict, preserve the
                            // already-accepted account copy instead of overwriting it.
                            $merged[$key] = $remoteValue;
                        }
                    } elseif ($hasRemote) {
                        $merged[$key] = $remoteValue;
                    } elseif ($hasLocal) {
                        $merged[$key] = $localValue;
                    }
                }
                $result[$field] = $merged;
            }

            $localSettings = is_array($local['reader_settings'] ?? null) ? $local['reader_settings'] : [];
            $remoteSettings = is_array($remote['reader_settings'] ?? null) ? $remote['reader_settings'] : [];
            $baseSettings = is_array($base['reader_settings'] ?? null) ? $base['reader_settings'] : [];
            $settings = [];
            $keys = array_unique([...array_keys($localSettings), ...array_keys($remoteSettings), ...array_keys($baseSettings)]);
            foreach ($keys as $key) {
                $hasLocal = array_key_exists($key, $localSettings);
                $hasRemote = array_key_exists($key, $remoteSettings);
                $hasBase = array_key_exists($key, $baseSettings);
                $localValue = $localSettings[$key] ?? null;
                $remoteValue = $remoteSettings[$key] ?? null;
                $baseValue = $baseSettings[$key] ?? null;
                $localChanged = $hasLocal !== $hasBase || ($hasLocal && $hasBase && $localValue !== $baseValue);
                $remoteChanged = $hasRemote !== $hasBase || ($hasRemote && $hasBase && $remoteValue !== $baseValue);
                if ($localChanged && ! $remoteChanged) {
                    if ($hasLocal) $settings[$key] = $localValue;
                } elseif ($hasRemote) {
                    $settings[$key] = $remoteValue;
                } elseif ($hasLocal) {
                    $settings[$key] = $localValue;
                }
            }
            $result['reader_settings'] = $settings;

            return $this->canonicalize($result);
        }

        $result = ['schema_version' => 1];
        $fields = array_unique([...array_keys($remote), ...array_keys($local), ...array_keys($base)]);
        foreach ($fields as $field) {
            if ($field === 'schema_version') continue;
            $hasLocal = array_key_exists($field, $local);
            $hasRemote = array_key_exists($field, $remote);
            $hasBase = array_key_exists($field, $base);
            $localValue = $local[$field] ?? null;
            $remoteValue = $remote[$field] ?? null;
            $baseValue = $base[$field] ?? null;
            $localChanged = $hasLocal !== $hasBase || ($hasLocal && $hasBase && $localValue !== $baseValue);
            $remoteChanged = $hasRemote !== $hasBase || ($hasRemote && $hasBase && $remoteValue !== $baseValue);

            if ($localChanged && ! $remoteChanged) {
                if ($hasLocal) $result[$field] = $localValue;
            } elseif ($hasRemote) {
                // Existing server preferences win an ambiguous concurrent
                // change; a missing remote field is still filled from local.
                $result[$field] = $remoteValue;
            } elseif ($hasLocal) {
                $result[$field] = $localValue;
            }
        }

        return $this->canonicalize($result);
    }


    private function validatePayload(string $collection, array $payload): ?string
    {
        $allowed = match ($collection) {
            'search_history' => ['mobile', 'tv', 'cleared_at_utc', 'schema_version'],
            'manga_state' => ['schema_version', 'progress', 'saved_works', 'reading_statuses', 'work_preferences', 'bindings', 'reader_settings'],
            'account_preferences' => ['schema_version', 'app_language', 'theme_mode', 'material3', 'default_home', 'adult_mode', 'country', 'subtitle_language', 'subtitle_mode', 'subtitle_text_style', 'subtitle_size', 'subtitle_foreground', 'subtitle_background', 'custom_app_color', 'app_color_index', 'image_quality', 'video_resolution', 'preferred_audio_language'],
            default => [],
        };
        $unknown = array_values(array_diff(array_keys($payload), $allowed));
        if ($unknown !== []) return 'Unsupported account-state fields: '.implode(', ', $unknown).'.';

        if ($collection === 'search_history') {
            foreach (['mobile', 'tv'] as $field) {
                if (array_key_exists($field, $payload) && is_array($payload[$field]) === false) return "{$field} search history must be an array.";
                if (count($payload[$field] ?? []) > 100) return "{$field} search history exceeds 100 entries.";
            }
        }
        if ($collection === 'manga_state') {
            $limits = ['progress' => 10000, 'saved_works' => 5000, 'reading_statuses' => 5000, 'work_preferences' => 5000, 'bindings' => 5000];
            foreach ($limits as $field => $limit) {
                if (array_key_exists($field, $payload) && is_array($payload[$field]) === false) return "{$field} must be an object or array.";
                if (count($payload[$field] ?? []) > $limit) return "{$field} exceeds its item limit.";
            }
            if (array_key_exists('reader_settings', $payload) && is_array($payload['reader_settings']) === false) return 'Reader settings must be an object.';
        }
        if ($collection === 'account_preferences' && count($payload) > 24) return 'The account preference document has too many fields.';

        return $this->findUnsafeValue($payload);
    }

    private function findUnsafeValue(mixed $value): ?string
    {
        if (is_array($value) === false) {
            if (is_string($value) && preg_match('/[?&](?:token|access_token|refresh_token|api[_-]?key|password|authorization|cookie|signature|sig)=/i', $value) === 1) {
                return 'Credentials and signed URLs cannot be synced.';
            }
            return null;
        }
        $blocked = ['password', 'token', 'access_token', 'refresh_token', 'api_key', 'apikey', 'authorization', 'cookie', 'secret', 'device_id', 'deviceid', 'local_path', 'filepath', 'file_path', 'source_id', 'sourceid', 'notification_source_id', 'notificationsourceid'];
        foreach ($value as $key => $child) {
            if (in_array(strtolower((string) $key), $blocked, true)) return 'Device-local identifiers and credentials cannot be synced.';
            $error = $this->findUnsafeValue($child);
            if ($error !== null) return $error;
        }
        return null;
    }

    private function canonicalize(mixed $value): mixed
    {
        if (is_array($value) === false) return $value;
        if (array_is_list($value)) return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        ksort($value);
        foreach ($value as $key => $item) $value[$key] = $this->canonicalize($item);
        return $value;
    }
}
