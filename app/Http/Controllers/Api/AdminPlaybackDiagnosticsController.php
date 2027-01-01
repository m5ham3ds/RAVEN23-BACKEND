<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPlaybackDiagnosticsController
{
    private const MINIMUM_COHORT = 10;

    public function overview(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'days' => ['sometimes', 'integer', 'min:7', 'max:30'],
        ]);
        $days = (int) ($filters['days'] ?? 7);
        $since = now('UTC')->subDays($days);
        $base = DB::table('playback_diagnostic_events')->where('created_at', '>=', $since);
        $accounts = (int) (clone $base)->count(DB::raw('DISTINCT user_hash'));

        $data = [
            'generated_at' => now('UTC')->toIso8601String(),
            'period_days' => $days,
            'minimum_cohort' => self::MINIMUM_COHORT,
            'suppressed' => $accounts < self::MINIMUM_COHORT,
            'summary' => null,
            'by_provider' => [],
            'by_failure_category' => [],
            'by_media_type' => [],
            'by_network_class' => [],
            'by_version' => [],
            'by_surface' => [],
            'by_platform' => [],
        ];

        if ($accounts >= self::MINIMUM_COHORT) {
            $summary = (clone $base)->selectRaw(
                'COUNT(*) AS report_count, '
                .'COUNT(DISTINCT user_hash) AS reporting_accounts, '
                ."SUM(CASE WHEN failure_category = 'startup' THEN 1 ELSE 0 END) AS failed_start_count, "
                .'SUM(CASE WHEN error_count > 0 THEN 1 ELSE 0 END) AS playback_error_count, '
                ."SUM(CASE WHEN failure_category = 'buffering' THEN 1 ELSE 0 END) AS buffering_issue_count, "
                .'SUM(CASE WHEN startup_ms >= 10000 THEN 1 ELSE 0 END) AS slow_start_count, '
                ."SUM(CASE WHEN failure_category = 'provider' THEN 1 ELSE 0 END) AS provider_issue_count, "
                ."SUM(CASE WHEN failure_category = 'network' THEN 1 ELSE 0 END) AS network_issue_count, "
                ."SUM(CASE WHEN failure_category = 'subtitles' THEN 1 ELSE 0 END) AS subtitle_issue_count, "
                ."SUM(CASE WHEN failure_category = 'decoding' THEN 1 ELSE 0 END) AS decoding_issue_count, "
                .'AVG(startup_ms) AS average_startup_ms, '
                .'AVG(buffering_ms) AS average_buffering_ms, '
                .'AVG(watched_ms) AS average_watched_ms',
            )->first();

            $data['summary'] = [
                'report_count' => (int) ($summary->report_count ?? 0),
                'reporting_accounts' => (int) ($summary->reporting_accounts ?? 0),
                'failed_start_count' => (int) ($summary->failed_start_count ?? 0),
                'playback_error_count' => (int) ($summary->playback_error_count ?? 0),
                'buffering_issue_count' => (int) ($summary->buffering_issue_count ?? 0),
                'slow_start_count' => (int) ($summary->slow_start_count ?? 0),
                'provider_issue_count' => (int) ($summary->provider_issue_count ?? 0),
                'network_issue_count' => (int) ($summary->network_issue_count ?? 0),
                'subtitle_issue_count' => (int) ($summary->subtitle_issue_count ?? 0),
                'decoding_issue_count' => (int) ($summary->decoding_issue_count ?? 0),
                'average_startup_ms' => $summary->average_startup_ms === null ? null : (int) round((float) $summary->average_startup_ms),
                'average_buffering_ms' => $summary->average_buffering_ms === null ? null : (int) round((float) $summary->average_buffering_ms),
                'average_watched_ms' => $summary->average_watched_ms === null ? null : (int) round((float) $summary->average_watched_ms),
            ];

            $data['by_provider'] = $this->groupRows($base, ['provider_key']);
            $data['by_failure_category'] = $this->groupRows($base, ['failure_category']);
            $data['by_media_type'] = $this->groupRows($base, ['media_type']);
            $data['by_network_class'] = $this->groupRows($base, ['network_class']);
            $data['by_version'] = $this->groupRows($base, ['app_version', 'app_build', 'platform']);
            $data['by_surface'] = $this->groupRows($base, ['surface']);
            $data['by_platform'] = $this->groupRows($base, ['platform']);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, array<string, int|string|null>>
     */
    private function groupRows(object $base, array $columns): array
    {
        $rows = (clone $base)
            ->select($columns)
            ->selectRaw(
                'COUNT(*) AS report_count, '
                .'COUNT(DISTINCT user_hash) AS reporting_accounts, '
                .'AVG(startup_ms) AS average_startup_ms, '
                .'AVG(buffering_ms) AS average_buffering_ms, '
                .'SUM(error_count) AS total_errors',
            )
            ->groupBy($columns)
            ->havingRaw('COUNT(DISTINCT user_hash) >= ?', [self::MINIMUM_COHORT])
            ->orderByDesc('report_count')
            ->limit(20)
            ->get();

        return $rows->map(static function (object $row) use ($columns): array {
            $result = [
                'report_count' => (int) $row->report_count,
                'reporting_accounts' => (int) $row->reporting_accounts,
                'average_startup_ms' => $row->average_startup_ms === null ? null : (int) round((float) $row->average_startup_ms),
                'average_buffering_ms' => $row->average_buffering_ms === null ? null : (int) round((float) $row->average_buffering_ms),
                'total_errors' => (int) ($row->total_errors ?? 0),
            ];
            foreach ($columns as $column) {
                $result[$column] = $row->{$column} === null ? null : (string) $row->{$column};
            }

            return $result;
        })->values()->all();
    }
}
