<?php

namespace App\Console\Commands;

use App\Services\QueueCapacityProfileValidator;
use Illuminate\Console\Command;
use JsonException;

class ValidateQueueCapacityProfile extends Command
{
    protected $signature = 'queue:capacity-profile:validate {path : Repository-relative path to a G4 JSON profile} {--json : Emit machine-readable validation output.}';

    protected $description = 'Validate a G4 workload profile without connecting to a database or starting a benchmark.';

    public function handle(QueueCapacityProfileValidator $profileValidator): int
    {
        $path = $this->resolveRepositoryFile((string) $this->argument('path'));
        if ($path === null) {
            return $this->report([
                'valid' => false,
                'profile_status' => 'unknown',
                'benchmark_started' => false,
                'errors' => [
                    'path' => ['The profile path must identify a readable file inside the repository.'],
                ],
            ], self::FAILURE);
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return $this->report([
                'valid' => false,
                'profile_status' => 'unknown',
                'benchmark_started' => false,
                'errors' => [
                    'file' => ['The profile file could not be read.'],
                ],
            ], self::FAILURE);
        }

        try {
            $profile = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->report([
                'valid' => false,
                'profile_status' => 'unknown',
                'benchmark_started' => false,
                'errors' => [
                    'json' => ['The profile is not valid JSON.'],
                ],
            ], self::FAILURE);
        }

        $result = $profileValidator->validate($profile);

        return $this->report([
            ...$result,
            'benchmark_started' => false,
            'execution_authorized' => false,
        ], $result['valid'] ? self::SUCCESS : self::FAILURE);
    }

    private function resolveRepositoryFile(string $relativePath): ?string
    {
        $relativePath = trim($relativePath);
        if (
            $relativePath === ''
            || str_starts_with($relativePath, DIRECTORY_SEPARATOR)
            || str_contains($relativePath, "\0")
        ) {
            return null;
        }

        $repositoryRoot = realpath(base_path());
        $candidate = realpath(base_path($relativePath));
        if ($repositoryRoot === false || $candidate === false) {
            return null;
        }

        if (! str_starts_with($candidate, $repositoryRoot.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return is_file($candidate) && is_readable($candidate) ? $candidate : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function report(array $payload, int $exitCode): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ));
        } elseif ($payload['valid']) {
            $this->info('G4 profile structure and safety checks passed.');
            if (($payload['profile_status'] ?? null) === 'draft') {
                $this->warn('This is still a draft. It is not approved and cannot be used for a benchmark.');
            } else {
                $this->comment('The approved profile is structurally valid. This command never starts a benchmark.');
            }
            $this->comment('No database connection, queue dispatch, worker process, or load test was started.');
        } else {
            $this->error('G4 profile validation failed.');
            foreach (($payload['errors'] ?? []) as $field => $messages) {
                foreach ((array) $messages as $message) {
                    $this->line(' - '.$field.': '.$message);
                }
            }
            $this->comment('No database connection, queue dispatch, worker process, or load test was started.');
        }

        return $exitCode;
    }
}
