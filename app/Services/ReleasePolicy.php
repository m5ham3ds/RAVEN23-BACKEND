<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReleasePolicy
{
    /**
     * Return the stable published release and its effective mandatory-update
     * threshold for one client platform. Drafts and blocked releases are
     * intentionally invisible to application clients.
     *
     * @return array<string, mixed>
     */
    public function forPlatform(string $platform): array
    {
        $empty = [
            'platform' => $platform,
            'latest_version' => '',
            'latest_build_number' => 0,
            'minimum_supported_build' => 0,
            'download_url' => '',
            'release_notes' => '',
            'forced_update' => false,
            'grace_period_hours' => 168,
            'published_at' => null,
            'update_deadline_at' => null,
        ];

        if (! Schema::hasTable('admin_releases')) {
            return $empty;
        }

        $row = DB::table('admin_releases')
            ->where('platform', $platform)
            ->where('channel', 'stable')
            ->where('status', 'published')
            ->orderByDesc('build_number')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return $empty;
        }

        $latestBuild = (int) $row->build_number;
        $configuredMinimum = $row->minimum_supported_build === null
            ? 0
            : (int) $row->minimum_supported_build;
        $graceHours = max(0, min(2160, (int) ($row->grace_period_hours ?? 168)));
        $publishedAt = $row->published_at === null
            ? null
            : Carbon::parse($row->published_at);
        $deadline = $publishedAt?->copy()->addHours($graceHours);
        $immediate = (bool) $row->force_update;
        $graceExpired = $deadline !== null && now()->greaterThanOrEqualTo($deadline);
        $mandatory = $immediate || $graceExpired;

        // An emergency force-update applies to the current latest release.
        // After a grace period, honor the explicitly configured minimum;
        // when omitted, fail safe by requiring the release just published.
        $effectiveMinimum = 0;
        if ($immediate) {
            $effectiveMinimum = max($latestBuild, $configuredMinimum);
        } elseif ($graceExpired) {
            $effectiveMinimum = $configuredMinimum > 0 ? $configuredMinimum : $latestBuild;
        } else {
            $effectiveMinimum = $configuredMinimum;
        }

        return [
            'platform' => $platform,
            'latest_version' => (string) $row->version,
            'latest_build_number' => $latestBuild,
            'minimum_supported_build' => $effectiveMinimum,
            'download_url' => (string) $row->download_url,
            'release_notes' => (string) ($row->release_notes ?? ''),
            'forced_update' => $mandatory,
            'grace_period_hours' => $graceHours,
            'published_at' => $publishedAt?->toIso8601String(),
            'update_deadline_at' => $deadline?->toIso8601String(),
        ];
    }
}
