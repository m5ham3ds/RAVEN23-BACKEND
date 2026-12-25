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
            'since_revision' => ['sometimes', 'integer', 'min:0'],
            'base_revision' => ['required_with:payload', 'integer', 'min:0'],
            'operation_id' => ['required_with:payload', 'uuid'],
            'payload' => ['sometimes', 'array'],
        ]);

        $collection = (string) $data['collection'];
        $hasPayload = array_key_exists('payload', $data);
        $payload = $data['payload'] ?? [];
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
        }

        $userId = (int) $request->user()->getAuthIdentifier();
        $serverTime = (int) floor(microtime(true) * 1000);
        $sinceRevision = (int) ($data['since_revision'] ?? ($data['base_revision'] ?? 0));
        $result = DB::transaction(function () use ($data, $collection, $hasPayload, $payload, $userId, $serverTime, $sinceRevision): array {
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
                    return ['replayed' => true, 'revision' => $revision, 'payload' => $current, 'updated_at_utc' => (int) $document->updated_at_utc];
                }
                if ((int) $data['base_revision'] !== $revision) {
                    return ['conflict' => true, 'revision' => $revision, 'payload' => $current, 'updated_at_utc' => (int) $document->updated_at_utc];
                }
                $next = $this->canonicalize($payload);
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

            if ($sinceRevision > $revision) {
                return ['revision_ahead' => true, 'revision' => $revision, 'payload' => $current];
            }
            $includePayload = $hasPayload || $sinceRevision === 0 || $sinceRevision < $revision;
            return [
                'revision' => $revision,
                'payload' => $includePayload ? $current : null,
                'updated_at_utc' => (int) $document->updated_at_utc,
                'changed' => $sinceRevision < $revision,
                'full' => $sinceRevision === 0,
                'conflict' => false,
                'replayed' => false,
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
        ]);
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
