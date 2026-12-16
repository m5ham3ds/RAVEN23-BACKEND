<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class QueueCapacityProfileValidationTest extends TestCase
{
    private const TEMPLATE_PATH = 'tests/Fixtures/queue-capacity-profile-draft.json';

    public function test_unfilled_template_is_valid_as_a_draft_but_never_authorizes_a_benchmark(): void
    {
        $exitCode = Artisan::call('queue:capacity-profile:validate', [
            'path' => self::TEMPLATE_PATH,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($result['valid']);
        $this->assertSame('draft', $result['profile_status']);
        $this->assertFalse($result['benchmark_started']);
        $this->assertFalse($result['execution_authorized']);
        $this->assertSame([], $result['errors']);
    }

    public function test_approved_profile_is_rejected_until_owner_inputs_and_workload_values_are_complete(): void
    {
        $profile = json_decode(
            file_get_contents(base_path(self::TEMPLATE_PATH)),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $profile['profile_status'] = 'approved';
        $path = $this->writeTemporaryProfile($profile);

        try {
            $exitCode = Artisan::call('queue:capacity-profile:validate', [
                'path' => $path,
                '--json' => true,
            ]);
            $this->assertSame(1, $exitCode);

            $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertFalse($result['valid']);
            $this->assertFalse($result['benchmark_started']);
            $this->assertArrayHasKey('profile_name', $result['errors']);
            $this->assertArrayHasKey('queue_arrival_rates', $result['errors']);
            $this->assertArrayHasKey('owner_approval.approved_by', $result['errors']);
        } finally {
            $this->deleteTemporaryProfile($path);
        }
    }

    public function test_profile_cannot_weaken_the_fixed_safety_boundary(): void
    {
        $profile = json_decode(
            file_get_contents(base_path(self::TEMPLATE_PATH)),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $profile['safety']['production_database_allowed'] = true;
        $path = $this->writeTemporaryProfile($profile);

        try {
            $exitCode = Artisan::call('queue:capacity-profile:validate', [
            'path' => $path,
            '--json' => true,
        ]);
        $this->assertSame(1, $exitCode);

            $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertFalse($result['valid']);
            $this->assertArrayHasKey('safety.production_database_allowed', $result['errors']);
            $this->assertFalse($result['benchmark_started']);
        } finally {
            $this->deleteTemporaryProfile($path);
        }
    }

    public function test_queue_mix_must_total_one_hundred_percent_for_an_approved_profile(): void
    {
        $profile = json_decode(
            file_get_contents(base_path(self::TEMPLATE_PATH)),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $profile['profile_status'] = 'approved';
        $profile['queue_arrival_rates'] = [
            [
                'queue_name' => 'default',
                'average_jobs_per_second' => 1,
                'peak_jobs_per_second' => 2,
                'mix_percent' => 80,
                'worker_pool' => 'default-workers',
            ],
        ];
        $path = $this->writeTemporaryProfile($profile);

        try {
            $exitCode = Artisan::call('queue:capacity-profile:validate', [
            'path' => $path,
            '--json' => true,
        ]);
        $this->assertSame(1, $exitCode);

            $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertFalse($result['valid']);
            $this->assertStringContainsString(
                'total 100%',
                implode(' ', $result['errors']['queue_arrival_rates'])
            );
            $this->assertFalse($result['benchmark_started']);
        } finally {
            $this->deleteTemporaryProfile($path);
        }
    }

    public function test_command_rejects_paths_outside_the_repository(): void
    {
        $exitCode = Artisan::call('queue:capacity-profile:validate', [
            'path' => '../../etc/passwd',
            '--json' => true,
        ]);
        $this->assertSame(1, $exitCode);

        $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertFalse($result['valid']);
        $this->assertArrayHasKey('path', $result['errors']);
        $this->assertFalse($result['benchmark_started']);
    }

    private function writeTemporaryProfile(array $profile): string
    {
        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $name = 'queue-capacity-profile-'.bin2hex(random_bytes(8)).'.json';
        $path = $directory.DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, json_encode($profile, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return 'storage/framework/testing/'.$name;
    }

    private function deleteTemporaryProfile(string $relativePath): void
    {
        $path = base_path($relativePath);
        if (is_file($path)) {
            unlink($path);
        }
    }
}
