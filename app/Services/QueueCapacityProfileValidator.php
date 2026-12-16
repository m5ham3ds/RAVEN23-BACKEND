<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;

final class QueueCapacityProfileValidator
{
    /**
     * Validate the G4 owner-input document without opening a database,
     * starting a worker, dispatching a job, or executing a benchmark.
     *
     * @return array{
     *     valid: bool,
     *     profile_status: string,
     *     errors: array<string, array<int, string>>
     * }
     */
    public function validate(mixed $profile): array
    {
        if (! is_array($profile)) {
            return [
                'valid' => false,
                'profile_status' => 'unknown',
                'errors' => [
                    'profile' => ['The profile root must be a JSON object.'],
                ],
            ];
        }

        $approved = ($profile['profile_status'] ?? null) === 'approved';
        $rules = $this->baseRules();

        if ($approved) {
            $rules = array_merge($rules, $this->approvedRules());
        }

        $validator = Validator::make($profile, $rules);

        $validator->after(function ($validator) use ($profile, $approved): void {
            $this->validateSafetyBoundary($validator, $profile);

            if ($approved) {
                $this->validateQueueMix($validator, $profile);
            }
        });

        if ($validator->fails()) {
            return [
                'valid' => false,
                'profile_status' => (string) ($profile['profile_status'] ?? 'unknown'),
                'errors' => $validator->errors()->toArray(),
            ];
        }

        return [
            'valid' => true,
            'profile_status' => (string) $profile['profile_status'],
            'errors' => [],
        ];
    }

    /**
     * These rules mirror the structural schema. Nullable values are allowed
     * only so that an incomplete profile can remain a valid draft.
     *
     * @return array<string, array<int, mixed>>
     */
    private function baseRules(): array
    {
        return [
            'profile_version' => ['required', 'integer', 'in:1'],
            'profile_status' => ['required', 'string', 'in:draft,approved'],
            'profile_name' => ['present', 'nullable', 'string'],
            'owner_approval' => ['required', 'array:approved_by,approved_at_utc,approval_reference'],
            'owner_approval.approved_by' => ['present', 'nullable', 'string'],
            'owner_approval.approved_at_utc' => ['present', 'nullable', 'string'],
            'owner_approval.approval_reference' => ['present', 'nullable', 'string'],
            'target' => ['required', 'array:kind,description,database_name,database_is_disposable,postgresql_major_version,region,budget_cap_usd'],
            'target.kind' => ['present', 'nullable', 'string', 'in:disposable_postgresql,approved_staging'],
            'target.description' => ['present', 'nullable', 'string'],
            'target.database_name' => ['present', 'nullable', 'string'],
            'target.database_is_disposable' => ['present', 'nullable', 'boolean'],
            'target.postgresql_major_version' => ['present', 'nullable', 'integer', 'min:13'],
            'target.region' => ['present', 'nullable', 'string'],
            'target.budget_cap_usd' => ['present', 'nullable', 'numeric', 'min:0'],
            'queue_arrival_rates' => ['required', 'array'],
            'queue_arrival_rates.*' => ['required', 'array:queue_name,average_jobs_per_second,peak_jobs_per_second,mix_percent,worker_pool'],
            'queue_arrival_rates.*.queue_name' => ['present', 'nullable', 'string'],
            'queue_arrival_rates.*.average_jobs_per_second' => ['present', 'nullable', 'numeric', 'min:0'],
            'queue_arrival_rates.*.peak_jobs_per_second' => ['present', 'nullable', 'numeric', 'min:0'],
            'queue_arrival_rates.*.mix_percent' => ['present', 'nullable', 'numeric', 'min:0', 'max:100'],
            'queue_arrival_rates.*.worker_pool' => ['present', 'nullable', 'string'],
            'worker_pools' => ['required', 'array'],
            'worker_pools.*' => ['required', 'array:pool_name,queues,baseline_processes,steady_processes,peak_processes,ramp_steps'],
            'worker_pools.*.pool_name' => ['present', 'nullable', 'string'],
            'worker_pools.*.queues' => ['required', 'array'],
            'worker_pools.*.queues.*' => ['required', 'string'],
            'worker_pools.*.baseline_processes' => ['present', 'nullable', 'integer', 'min:1'],
            'worker_pools.*.steady_processes' => ['present', 'nullable', 'integer', 'min:1'],
            'worker_pools.*.peak_processes' => ['present', 'nullable', 'integer', 'min:1'],
            'worker_pools.*.ramp_steps' => ['required', 'array'],
            'worker_pools.*.ramp_steps.*' => ['required', 'array:elapsed_seconds,processes'],
            'worker_pools.*.ramp_steps.*.elapsed_seconds' => ['required', 'integer', 'min:0'],
            'worker_pools.*.ramp_steps.*.processes' => ['required', 'integer', 'min:1'],
            'synthetic_job_shapes' => ['required', 'array'],
            'synthetic_job_shapes.*' => ['required', 'array:queue_name,work_type,payload_bytes,execution_duration_ms,scheduled_delay_fraction,retry_attempt_fraction,failure_fraction'],
            'synthetic_job_shapes.*.queue_name' => ['present', 'nullable', 'string'],
            'synthetic_job_shapes.*.work_type' => ['present', 'nullable', 'string', 'in:cpu_bounded,io_bounded,database_write,mixed'],
            'synthetic_job_shapes.*.payload_bytes' => ['required', 'array:p50,p95,max'],
            'synthetic_job_shapes.*.payload_bytes.p50' => ['present', 'nullable', 'integer', 'min:0'],
            'synthetic_job_shapes.*.payload_bytes.p95' => ['present', 'nullable', 'integer', 'min:0'],
            'synthetic_job_shapes.*.payload_bytes.max' => ['present', 'nullable', 'integer', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms' => ['required', 'array:p50,p95,p99'],
            'synthetic_job_shapes.*.execution_duration_ms.p50' => ['present', 'nullable', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms.p95' => ['present', 'nullable', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms.p99' => ['present', 'nullable', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.scheduled_delay_fraction' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'synthetic_job_shapes.*.retry_attempt_fraction' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'synthetic_job_shapes.*.failure_fraction' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'run_shape' => ['required', 'array:warmup_seconds,steady_state_seconds,burst_seconds,drain_timeout_seconds,repetitions,max_wall_clock_seconds'],
            'run_shape.warmup_seconds' => ['present', 'nullable', 'integer', 'min:0'],
            'run_shape.steady_state_seconds' => ['present', 'nullable', 'integer', 'min:1'],
            'run_shape.burst_seconds' => ['present', 'nullable', 'integer', 'min:0'],
            'run_shape.drain_timeout_seconds' => ['present', 'nullable', 'integer', 'min:1'],
            'run_shape.repetitions' => ['present', 'nullable', 'integer', 'min:1'],
            'run_shape.max_wall_clock_seconds' => ['present', 'nullable', 'integer', 'min:1'],
            'acceptance_bounds' => ['required', 'array:minimum_total_throughput_jobs_per_second,per_queue,failed_attempt_fraction_max,retry_attempt_fraction_max,backlog_growth_jobs_max,drain_recovery_seconds_max'],
            'acceptance_bounds.minimum_total_throughput_jobs_per_second' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue' => ['required', 'array'],
            'acceptance_bounds.per_queue.*' => ['required', 'array:queue_name,first_attempt_enqueue_age_ms_max,execution_duration_ms_max,oldest_due_pending_age_seconds_max'],
            'acceptance_bounds.per_queue.*.queue_name' => ['present', 'nullable', 'string'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max' => ['required', 'array:p50,p95,p99'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p50' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p95' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p99' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max' => ['required', 'array:p50,p95,p99'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p50' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p95' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p99' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.oldest_due_pending_age_seconds_max' => ['present', 'nullable', 'numeric', 'min:0'],
            'acceptance_bounds.failed_attempt_fraction_max' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'acceptance_bounds.retry_attempt_fraction_max' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'acceptance_bounds.backlog_growth_jobs_max' => ['present', 'nullable', 'integer', 'min:0'],
            'acceptance_bounds.drain_recovery_seconds_max' => ['present', 'nullable', 'numeric', 'min:0'],
            'resource_limits' => ['required', 'array:worker_processes_max,worker_cpu_cores_max,worker_memory_mb_max,postgresql_connections_max,postgresql_cpu_cores_max,postgresql_memory_mb_max,run_cost_usd_max'],
            'resource_limits.worker_processes_max' => ['present', 'nullable', 'integer', 'min:1'],
            'resource_limits.worker_cpu_cores_max' => ['present', 'nullable', 'numeric', 'gt:0'],
            'resource_limits.worker_memory_mb_max' => ['present', 'nullable', 'integer', 'min:1'],
            'resource_limits.postgresql_connections_max' => ['present', 'nullable', 'integer', 'min:1'],
            'resource_limits.postgresql_cpu_cores_max' => ['present', 'nullable', 'numeric', 'gt:0'],
            'resource_limits.postgresql_memory_mb_max' => ['present', 'nullable', 'integer', 'min:1'],
            'resource_limits.run_cost_usd_max' => ['present', 'nullable', 'numeric', 'min:0'],
            'abort_conditions' => ['required', 'array:failed_attempt_fraction_max,retry_attempt_fraction_max,postgresql_connections_max,database_cpu_fraction_max,worker_memory_mb_max,backlog_growth_jobs_max,wall_clock_seconds_max'],
            'abort_conditions.failed_attempt_fraction_max' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.retry_attempt_fraction_max' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.postgresql_connections_max' => ['present', 'nullable', 'integer', 'min:1'],
            'abort_conditions.database_cpu_fraction_max' => ['present', 'nullable', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.worker_memory_mb_max' => ['present', 'nullable', 'integer', 'min:1'],
            'abort_conditions.backlog_growth_jobs_max' => ['present', 'nullable', 'integer', 'min:0'],
            'abort_conditions.wall_clock_seconds_max' => ['present', 'nullable', 'integer', 'min:1'],
            'safety' => ['required', 'array:synthetic_jobs_only,real_user_data_allowed,external_mail_delivery_allowed,external_push_delivery_allowed,production_database_allowed'],
            'safety.synthetic_jobs_only' => ['present', 'boolean'],
            'safety.real_user_data_allowed' => ['present', 'boolean'],
            'safety.external_mail_delivery_allowed' => ['present', 'boolean'],
            'safety.external_push_delivery_allowed' => ['present', 'boolean'],
            'safety.production_database_allowed' => ['present', 'boolean'],
        ];
    }

    /**
     * Additional requirements apply only after the owner marks a profile approved.
     *
     * @return array<string, array<int, mixed>>
     */
    private function approvedRules(): array
    {
        $nonEmptyString = ['required', 'string', 'min:1'];

        return [
            'profile_name' => $nonEmptyString,
            'owner_approval.approved_by' => $nonEmptyString,
            'owner_approval.approved_at_utc' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (
                        ! is_string($value)
                        || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1
                        || strtotime($value) === false
                    ) {
                        $fail('The approval timestamp must be an ISO 8601 date-time.');
                    }
                },
            ],
            'owner_approval.approval_reference' => $nonEmptyString,
            'target.kind' => ['required', 'string', 'in:disposable_postgresql,approved_staging'],
            'target.database_name' => $nonEmptyString,
            'target.database_is_disposable' => ['required', 'boolean'],
            'target.postgresql_major_version' => ['required', 'integer', 'min:13'],
            'target.budget_cap_usd' => ['required', 'numeric', 'min:0'],
            'queue_arrival_rates' => ['required', 'array', 'min:1'],
            'queue_arrival_rates.*.queue_name' => $nonEmptyString,
            'queue_arrival_rates.*.average_jobs_per_second' => ['required', 'numeric', 'min:0'],
            'queue_arrival_rates.*.peak_jobs_per_second' => ['required', 'numeric', 'min:0'],
            'queue_arrival_rates.*.mix_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'queue_arrival_rates.*.worker_pool' => $nonEmptyString,
            'worker_pools' => ['required', 'array', 'min:1'],
            'worker_pools.*.pool_name' => $nonEmptyString,
            'worker_pools.*.queues' => ['required', 'array', 'min:1'],
            'worker_pools.*.baseline_processes' => ['required', 'integer', 'min:1'],
            'worker_pools.*.steady_processes' => ['required', 'integer', 'min:1'],
            'worker_pools.*.peak_processes' => ['required', 'integer', 'min:1'],
            'synthetic_job_shapes' => ['required', 'array', 'min:1'],
            'synthetic_job_shapes.*.queue_name' => $nonEmptyString,
            'synthetic_job_shapes.*.work_type' => ['required', 'string', 'in:cpu_bounded,io_bounded,database_write,mixed'],
            'synthetic_job_shapes.*.payload_bytes.p50' => ['required', 'integer', 'min:0'],
            'synthetic_job_shapes.*.payload_bytes.p95' => ['required', 'integer', 'min:0'],
            'synthetic_job_shapes.*.payload_bytes.max' => ['required', 'integer', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms.p50' => ['required', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms.p95' => ['required', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.execution_duration_ms.p99' => ['required', 'numeric', 'min:0'],
            'synthetic_job_shapes.*.scheduled_delay_fraction' => ['required', 'numeric', 'min:0', 'max:1'],
            'synthetic_job_shapes.*.retry_attempt_fraction' => ['required', 'numeric', 'min:0', 'max:1'],
            'synthetic_job_shapes.*.failure_fraction' => ['required', 'numeric', 'min:0', 'max:1'],
            'run_shape.steady_state_seconds' => ['required', 'integer', 'min:1'],
            'run_shape.drain_timeout_seconds' => ['required', 'integer', 'min:1'],
            'run_shape.repetitions' => ['required', 'integer', 'min:1'],
            'run_shape.max_wall_clock_seconds' => ['required', 'integer', 'min:1'],
            'acceptance_bounds.minimum_total_throughput_jobs_per_second' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue' => ['required', 'array', 'min:1'],
            'acceptance_bounds.per_queue.*.queue_name' => $nonEmptyString,
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p50' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p95' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.first_attempt_enqueue_age_ms_max.p99' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p50' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p95' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.execution_duration_ms_max.p99' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.per_queue.*.oldest_due_pending_age_seconds_max' => ['required', 'numeric', 'min:0'],
            'acceptance_bounds.failed_attempt_fraction_max' => ['required', 'numeric', 'min:0', 'max:1'],
            'acceptance_bounds.retry_attempt_fraction_max' => ['required', 'numeric', 'min:0', 'max:1'],
            'acceptance_bounds.backlog_growth_jobs_max' => ['required', 'integer', 'min:0'],
            'acceptance_bounds.drain_recovery_seconds_max' => ['required', 'numeric', 'min:0'],
            'resource_limits.worker_processes_max' => ['required', 'integer', 'min:1'],
            'resource_limits.worker_cpu_cores_max' => ['required', 'numeric', 'gt:0'],
            'resource_limits.worker_memory_mb_max' => ['required', 'integer', 'min:1'],
            'resource_limits.postgresql_connections_max' => ['required', 'integer', 'min:1'],
            'resource_limits.postgresql_cpu_cores_max' => ['required', 'numeric', 'gt:0'],
            'resource_limits.postgresql_memory_mb_max' => ['required', 'integer', 'min:1'],
            'resource_limits.run_cost_usd_max' => ['required', 'numeric', 'min:0'],
            'abort_conditions.failed_attempt_fraction_max' => ['required', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.retry_attempt_fraction_max' => ['required', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.postgresql_connections_max' => ['required', 'integer', 'min:1'],
            'abort_conditions.database_cpu_fraction_max' => ['required', 'numeric', 'min:0', 'max:1'],
            'abort_conditions.worker_memory_mb_max' => ['required', 'integer', 'min:1'],
            'abort_conditions.backlog_growth_jobs_max' => ['required', 'integer', 'min:0'],
            'abort_conditions.wall_clock_seconds_max' => ['required', 'integer', 'min:1'],
        ];
    }

    private function validateSafetyBoundary($validator, array $profile): void
    {
        $expected = [
            'synthetic_jobs_only' => true,
            'real_user_data_allowed' => false,
            'external_mail_delivery_allowed' => false,
            'external_push_delivery_allowed' => false,
            'production_database_allowed' => false,
        ];

        foreach ($expected as $key => $value) {
            if (($profile['safety'][$key] ?? null) !== $value) {
                $validator->errors()->add(
                    'safety.'.$key,
                    'The G4 safety boundary is fixed and this value cannot be changed.'
                );
            }
        }

        if (
            ($profile['profile_status'] ?? null) === 'approved'
            && ($profile['target']['database_is_disposable'] ?? null) !== true
        ) {
            $validator->errors()->add(
                'target.database_is_disposable',
                'An approved G4 profile must target a disposable database.'
            );
        }
    }

    private function validateQueueMix($validator, array $profile): void
    {
        $rates = $profile['queue_arrival_rates'] ?? [];
        if (! is_array($rates) || $rates === []) {
            return;
        }

        $mixValues = [];
        foreach ($rates as $rate) {
            if (! is_array($rate) || ! is_numeric($rate['mix_percent'] ?? null)) {
                return;
            }

            $mixValues[] = (float) $rate['mix_percent'];
        }

        if (abs(array_sum($mixValues) - 100.0) > 0.01) {
            $validator->errors()->add(
                'queue_arrival_rates',
                'Queue mix percentages must total 100% (with at most 0.01% rounding tolerance).'
            );
        }
    }
}
