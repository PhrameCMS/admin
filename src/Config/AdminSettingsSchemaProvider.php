<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Config;

use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class AdminSettingsSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string CONFIG_NAME = 'admin.settings';
    public const string JSON_SCHEMA_DRAFT = 'https://json-schema.org/draft/2020-12/schema';
    public const string THEME_PATTERN = '^[a-z][a-z0-9_]*$';
    public const int BRAND_NAME_MIN_LENGTH = 1;
    public const int BRAND_NAME_MAX_LENGTH = 100;

    /** @var list<string> */
    public const array COLOR_SCHEMES = ['auto', 'light', 'dark'];
    public const string DEFAULT_COLOR_SCHEME = 'light';

    /** @var list<string> */
    public const array ACCENTS = ['blue', 'indigo', 'teal', 'emerald', 'violet', 'amber', 'rose'];
    public const string DEFAULT_ACCENT = 'blue';

    public function prefix(): string
    {
        return self::CONFIG_NAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            '$schema' => self::JSON_SCHEMA_DRAFT,
            'title' => 'Admin Appearance Settings',
            'type' => 'object',
            'properties' => [
                'theme' => [
                    'type' => 'string',
                    'pattern' => self::THEME_PATTERN,
                    'default' => DefaultAdminTheme::ID,
                ],
                'brand_name' => [
                    'type' => 'string',
                    'minLength' => self::BRAND_NAME_MIN_LENGTH,
                    'maxLength' => self::BRAND_NAME_MAX_LENGTH,
                    'default' => AdminResponder::DEFAULT_BRAND_NAME,
                ],
                'color_scheme' => [
                    'type' => 'string',
                    'enum' => self::COLOR_SCHEMES,
                    'default' => self::DEFAULT_COLOR_SCHEME,
                ],
                'accent' => [
                    'type' => 'string',
                    'enum' => self::ACCENTS,
                    'default' => self::DEFAULT_ACCENT,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public static function normalizeColorScheme(mixed $value, string $fallback = self::DEFAULT_COLOR_SCHEME): string
    {
        return self::normalizeEnumValue($value, self::COLOR_SCHEMES, $fallback);
    }

    public static function normalizeAccent(mixed $value, string $fallback = self::DEFAULT_ACCENT): string
    {
        return self::normalizeEnumValue($value, self::ACCENTS, $fallback);
    }

    /**
     * @param list<string> $allowed
     */
    private static function normalizeEnumValue(mixed $value, array $allowed, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }

        $trimmed = trim($value);

        return in_array($trimmed, $allowed, true) ? $trimmed : $fallback;
    }
}
