<?php

namespace App\Services\Admin;

use DateTimeImmutable;
use Illuminate\Validation\ValidationException;

final class PublicAppConfigSchema
{
    private const SECTION_KEYS = [
        'features',
        'branding',
        'network',
        'ads',
        'banners',
        'occasional_theme',
    ];

    private const EFFECT_TYPES = [
        'none',
        'snow',
        'confetti',
        'fireworks',
        'petals',
        'candy_eggs',
        'adey_flowers',
        'hearts',
        'stars',
        'bats',
        'sparkles',
    ];

    public function normalize(array $payload): array
    {
        if ($payload !== [] && array_is_list($payload)) {
            $this->invalid('payload', 'The configuration must be a named object.');
        }

        $this->knownKeys($payload, self::SECTION_KEYS, 'payload');

        $features = $this->section($payload, 'features', [
            'enable_stream' => true,
            'enable_download' => true,
            'enable_live_tv' => true,
            'enable_ott' => true,
        ], ['enable_stream', 'enable_download', 'enable_live_tv', 'enable_ott']);

        foreach (array_keys($features) as $key) {
            $features[$key] = $this->boolean($features, $key, true, 'features.'.$key);
        }

        $branding = $this->section($payload, 'branding', [
            'app_logo_url' => '',
            'cinemax_logo' => 'default',
        ], ['app_logo_url', 'cinemax_logo']);
        $branding['app_logo_url'] = $this->httpsUrl(
            $this->string($branding, 'app_logo_url', '', 2048, 'branding.app_logo_url'),
            'branding.app_logo_url',
        );
        $branding['cinemax_logo'] = $this->safeIdentifier(
            $this->string($branding, 'cinemax_logo', 'default', 80, 'branding.cinemax_logo'),
            'branding.cinemax_logo',
        );

        $network = $this->section($payload, 'network', [
            'flixquest_api_instances' => [],
            'flixquest_api_url_v2' => '',
            'tmdb_proxy' => '',
        ], ['flixquest_api_instances', 'flixquest_api_url_v2', 'tmdb_proxy']);
        $instances = $network['flixquest_api_instances'];
        if (! is_array($instances) || ! array_is_list($instances) || count($instances) > 10) {
            $this->invalid('network.flixquest_api_instances', 'Provide at most 10 HTTPS API instances.');
        }
        $network['flixquest_api_instances'] = [];
        foreach ($instances as $index => $instance) {
            if (! is_string($instance)) {
                $this->invalid('network.flixquest_api_instances.'.$index, 'Each API instance must be a URL.');
            }
            $network['flixquest_api_instances'][] = $this->httpsUrl($instance, 'network.flixquest_api_instances.'.$index);
        }
        $network['flixquest_api_url_v2'] = $this->httpsUrl(
            $this->string($network, 'flixquest_api_url_v2', '', 2048, 'network.flixquest_api_url_v2'),
            'network.flixquest_api_url_v2',
        );
        $network['tmdb_proxy'] = $this->httpsUrl(
            $this->string($network, 'tmdb_proxy', '', 2048, 'network.tmdb_proxy'),
            'network.tmdb_proxy',
        );

        $ads = $this->section($payload, 'ads', [
            'banner_ad_network' => 'adsterra',
            'hosted_banner_mode' => 'stack',
            'unity_game_id_android' => '5445375',
            'unity_banner_placement_id' => 'Banner_Android',
            'unity_test_mode' => false,
        ], [
            'banner_ad_network',
            'hosted_banner_mode',
            'unity_game_id_android',
            'unity_banner_placement_id',
            'unity_test_mode',
        ]);
        $ads['banner_ad_network'] = strtolower($this->string(
            $ads,
            'banner_ad_network',
            'adsterra',
            32,
            'ads.banner_ad_network',
        ));
        if (! in_array($ads['banner_ad_network'], ['adsterra', 'clickadu', 'exoclick', 'monetag', 'unity', 'none'], true)) {
            $this->invalid('ads.banner_ad_network', 'Choose a supported ad network.');
        }
        $ads['hosted_banner_mode'] = strtolower($this->string(
            $ads,
            'hosted_banner_mode',
            'stack',
            16,
            'ads.hosted_banner_mode',
        ));
        if (! in_array($ads['hosted_banner_mode'], ['off', 'stack', 'priority'], true)) {
            $this->invalid('ads.hosted_banner_mode', 'Choose off, stack or priority.');
        }
        $ads['unity_game_id_android'] = $this->safeIdentifier(
            $this->string($ads, 'unity_game_id_android', '5445375', 80, 'ads.unity_game_id_android'),
            'ads.unity_game_id_android',
        );
        $ads['unity_banner_placement_id'] = $this->safeIdentifier(
            $this->string($ads, 'unity_banner_placement_id', 'Banner_Android', 80, 'ads.unity_banner_placement_id'),
            'ads.unity_banner_placement_id',
        );
        $ads['unity_test_mode'] = $this->boolean($ads, 'unity_test_mode', false, 'ads.unity_test_mode');

        $banners = $payload['banners'] ?? [];
        if (! is_array($banners) || ! array_is_list($banners) || count($banners) > 40) {
            $this->invalid('banners', 'Banners must be a list with at most 40 entries.');
        }
        $normalizedBanners = [];
        $bannerKeys = [];
        foreach ($banners as $index => $banner) {
            $field = 'banners.'.$index;
            if (! is_array($banner) || ($banner !== [] && array_is_list($banner))) {
                $this->invalid($field, 'Each banner entry must be an object.');
            }
            $this->knownKeys($banner, ['key', 'enabled', 'placements', 'shape', 'width', 'height', 'aspectRatio'], $field);
            $key = $this->safeIdentifier($this->string($banner, 'key', '', 80, $field.'.key'), $field.'.key');
            if (in_array($key, $bannerKeys, true)) {
                $this->invalid($field.'.key', 'Banner keys must be unique.');
            }
            $bannerKeys[] = $key;

            $placements = $banner['placements'] ?? [];
            if (! is_array($placements) || ! array_is_list($placements) || count($placements) > 20) {
                $this->invalid($field.'.placements', 'Provide at most 20 placement identifiers.');
            }
            foreach ($placements as $placement) {
                if (! is_string($placement) || ! preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $placement)) {
                    $this->invalid($field.'.placements', 'A placement identifier is invalid.');
                }
            }

            $item = [
                'key' => $key,
                'enabled' => $this->boolean($banner, 'enabled', true, $field.'.enabled'),
                'placements' => array_values($placements),
            ];
            if (array_key_exists('shape', $banner) && $banner['shape'] !== null) {
                $item['shape'] = $this->safeIdentifier(
                    $this->string($banner, 'shape', '', 32, $field.'.shape'),
                    $field.'.shape',
                );
            }
            foreach (['width' => 'width', 'height' => 'height', 'aspectRatio' => 'aspectRatio'] as $keyName => $label) {
                if (array_key_exists($keyName, $banner) && $banner[$keyName] !== null) {
                    if (! is_numeric($banner[$keyName]) || ! is_finite((float) $banner[$keyName])) {
                        $this->invalid($field.'.'.$label, 'The dimension must be a finite number.');
                    }
                    $number = (float) $banner[$keyName];
                    $maximum = $keyName === 'aspectRatio' ? 10.0 : 2000.0;
                    if ($number <= 0 || $number > $maximum) {
                        $this->invalid($field.'.'.$label, 'The dimension is outside its supported range.');
                    }
                    $item[$keyName] = $number;
                }
            }
            $normalizedBanners[] = $item;
        }

        $theme = $this->normalizeTheme($payload['occasional_theme'] ?? []);

        return [
            'features' => $features,
            'branding' => $branding,
            'network' => $network,
            'ads' => $ads,
            'banners' => $normalizedBanners,
            'occasional_theme' => $theme,
        ];
    }

    private function normalizeTheme(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->invalid('occasional_theme', 'The theme catalog must be an object.');
        }
        $defaults = [
            'schema_version' => 2,
            'enabled' => false,
            'allow_user_selection' => false,
            'effects_enabled' => true,
            'allow_user_effects_toggle' => false,
            'default_theme_id' => '',
            'active_theme_id' => '',
            'themes' => [],
        ];
        $theme = $this->section(
            ['occasional_theme' => $value],
            'occasional_theme',
            $defaults,
            array_keys($defaults),
        );
        if ((int) $theme['schema_version'] !== 2) {
            $this->invalid('occasional_theme.schema_version', 'Only theme schema version 2 is supported.');
        }
        foreach (['enabled', 'allow_user_selection', 'effects_enabled', 'allow_user_effects_toggle'] as $key) {
            $theme[$key] = $this->boolean($theme, $key, $defaults[$key], 'occasional_theme.'.$key);
        }

        $themes = $theme['themes'];
        if (! is_array($themes) || ! array_is_list($themes) || count($themes) > 24) {
            $this->invalid('occasional_theme.themes', 'Provide at most 24 theme entries.');
        }
        $ids = [];
        $normalized = [];
        foreach ($themes as $index => $item) {
            $field = 'occasional_theme.themes.'.$index;
            if (! is_array($item) || ($item !== [] && array_is_list($item))) {
                $this->invalid($field, 'Each theme must be an object.');
            }
            $allowed = [
                'id', 'display_name', 'description', 'enabled', 'user_selectable', 'priority',
                'primary_color', 'secondary_color', 'tertiary_color', 'logo_url',
                'light_background_color', 'dark_background_color', 'starts_at', 'ends_at',
                'auto_activate', 'effect',
            ];
            $this->knownKeys($item, $allowed, $field);
            $id = strtolower($this->string($item, 'id', '', 64, $field.'.id'));
            if (! preg_match('/^[a-z0-9_-]{1,64}$/', $id) || in_array($id, $ids, true)) {
                $this->invalid($field.'.id', 'Theme IDs must be unique lowercase identifiers.');
            }
            $ids[] = $id;

            $entry = [
                'id' => $id,
                'display_name' => $this->string($item, 'display_name', '', 120, $field.'.display_name'),
                'description' => $this->string($item, 'description', '', 500, $field.'.description'),
                'enabled' => $this->boolean($item, 'enabled', false, $field.'.enabled'),
                'user_selectable' => $this->boolean($item, 'user_selectable', false, $field.'.user_selectable'),
                'priority' => $this->integer($item, 'priority', 0, -1000, 1000, $field.'.priority'),
                'primary_color' => $this->color($item, 'primary_color', $field),
                'secondary_color' => $this->color($item, 'secondary_color', $field),
                'tertiary_color' => $this->color($item, 'tertiary_color', $field),
                'logo_url' => $this->httpsUrl($this->string($item, 'logo_url', '', 2048, $field.'.logo_url'), $field.'.logo_url'),
                'auto_activate' => $this->boolean($item, 'auto_activate', true, $field.'.auto_activate'),
                'effect' => $this->normalizeEffect($item['effect'] ?? [], $field.'.effect'),
            ];
            foreach (['light_background_color', 'dark_background_color'] as $colorKey) {
                if (array_key_exists($colorKey, $item) && $item[$colorKey] !== null) {
                    $entry[$colorKey] = $this->color($item, $colorKey, $field);
                }
            }
            foreach (['starts_at', 'ends_at'] as $dateKey) {
                if (array_key_exists($dateKey, $item) && $item[$dateKey] !== null && $item[$dateKey] !== '') {
                    $entry[$dateKey] = $this->date($item[$dateKey], $field.'.'.$dateKey);
                }
            }
            if (isset($entry['starts_at'], $entry['ends_at'])
                && new DateTimeImmutable($entry['ends_at']) < new DateTimeImmutable($entry['starts_at'])) {
                $this->invalid($field.'.ends_at', 'The theme end must not be earlier than its start.');
            }
            $normalized[] = $entry;
        }

        foreach (['default_theme_id', 'active_theme_id'] as $key) {
            $id = strtolower($this->string($theme, $key, '', 64, 'occasional_theme.'.$key));
            if ($id !== '' && ! in_array($id, $ids, true)) {
                $this->invalid('occasional_theme.'.$key, 'The selected theme ID must exist in the catalog.');
            }
            $theme[$key] = $id;
        }
        if ($theme['enabled'] && $normalized === []) {
            $this->invalid('occasional_theme.themes', 'An enabled theme catalog needs at least one theme.');
        }
        $theme['schema_version'] = 2;
        $theme['themes'] = $normalized;

        return $theme;
    }

    private function normalizeEffect(mixed $value, string $field): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->invalid($field, 'The visual effect must be an object.');
        }
        $allowed = ['enabled', 'type', 'density', 'speed', 'opacity', 'colors', 'tv_density', 'tv_speed', 'tv_opacity'];
        $this->knownKeys($value, $allowed, $field);
        $type = strtolower($this->string($value, 'type', 'none', 24, $field.'.type'));
        if (! in_array($type, self::EFFECT_TYPES, true)) {
            $this->invalid($field.'.type', 'The selected visual effect is not supported.');
        }
        $colors = $value['colors'] ?? [];
        if (! is_array($colors) || ! array_is_list($colors) || count($colors) > 8) {
            $this->invalid($field.'.colors', 'Provide at most eight effect colors.');
        }
        $normalizedColors = [];
        foreach ($colors as $index => $color) {
            $normalizedColors[] = $this->validateColor($color, $field.'.colors.'.$index);
        }

        $effect = [
            'enabled' => $this->boolean($value, 'enabled', false, $field.'.enabled'),
            'type' => $type,
            'density' => $this->integer($value, 'density', 28, 4, 80, $field.'.density'),
            'speed' => $this->decimal($value, 'speed', 1.0, 0.2, 3.0, $field.'.speed'),
            'opacity' => $this->decimal($value, 'opacity', 0.65, 0.1, 1.0, $field.'.opacity'),
            'colors' => $normalizedColors,
        ];
        foreach (['tv_density' => [4, 80], 'tv_speed' => [0.2, 3.0], 'tv_opacity' => [0.1, 1.0]] as $key => $range) {
            if (array_key_exists($key, $value) && $value[$key] !== null) {
                $effect[$key] = $key === 'tv_density'
                    ? $this->integer($value, $key, 28, $range[0], $range[1], $field.'.'.$key)
                    : $this->decimal($value, $key, 1.0, $range[0], $range[1], $field.'.'.$key);
            }
        }

        return $effect;
    }

    private function section(array $payload, string $name, array $defaults, array $allowed): array
    {
        $value = $payload[$name] ?? [];
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->invalid($name, 'The configuration section must be an object.');
        }
        $this->knownKeys($value, $allowed, $name);

        return array_merge($defaults, $value);
    }

    private function knownKeys(array $value, array $allowed, string $field): void
    {
        $unknown = array_diff(array_map('strval', array_keys($value)), $allowed);
        if ($unknown !== []) {
            $this->invalid($field.'.'.array_values($unknown)[0], 'This configuration key is not supported for public publication.');
        }
    }

    private function boolean(array $data, string $key, bool $default, string $field): bool
    {
        $value = $data[$key] ?? $default;
        if (! is_bool($value)) {
            $this->invalid($field, 'A boolean value is required.');
        }

        return $value;
    }

    private function string(array $data, string $key, string $default, int $max, string $field): string
    {
        $value = $data[$key] ?? $default;
        if (! is_string($value) || mb_strlen($value) > $max) {
            $this->invalid($field, 'A string within the supported length is required.');
        }

        return trim($value);
    }

    private function safeIdentifier(string $value, string $field): string
    {
        if ($value !== '' && ! preg_match('/^[a-zA-Z0-9_-]+$/', $value)) {
            $this->invalid($field, 'Use only letters, numbers, underscores and hyphens.');
        }

        return $value;
    }

    private function httpsUrl(string $value, string $field): string
    {
        if ($value === '') {
            return '';
        }
        $parts = parse_url($value);
        if (filter_var($value, FILTER_VALIDATE_URL) === false
            || ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            $this->invalid($field, 'Only absolute HTTPS URLs without embedded credentials are accepted.');
        }

        return $value;
    }

    private function color(array $data, string $key, string $field): string
    {
        return $this->validateColor($data[$key] ?? null, $field.'.'.$key);
    }

    private function validateColor(mixed $value, string $field): string
    {
        if (! is_string($value) || ! preg_match('/^#?(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value)) {
            $this->invalid($field, 'A six- or eight-digit hexadecimal color is required.');
        }

        return '#'.strtoupper(ltrim($value, '#'));
    }

    private function date(mixed $value, string $field): string
    {
        if (! is_string($value) || trim($value) === '') {
            $this->invalid($field, 'Use a valid ISO-8601 timestamp.');
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
        } catch (\Throwable) {
            $this->invalid($field, 'Use a valid ISO-8601 timestamp.');
        }
    }

    private function integer(array $data, string $key, int $default, int $min, int $max, string $field): int
    {
        $value = $data[$key] ?? $default;
        if (! is_int($value) || $value < $min || $value > $max) {
            $this->invalid($field, 'An integer within the supported range is required.');
        }

        return $value;
    }

    private function decimal(array $data, string $key, float $default, float $min, float $max, string $field): float
    {
        $value = $data[$key] ?? $default;
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < $min || (float) $value > $max) {
            $this->invalid($field, 'A number within the supported range is required.');
        }

        return (float) $value;
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
