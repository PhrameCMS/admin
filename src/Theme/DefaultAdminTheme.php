<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Contract\AdminThemeInterface;

final readonly class DefaultAdminTheme implements AdminThemeInterface
{
    public const string ID = 'default';
    public const string LABEL = 'PhrameCMS Default';

    private string $templatesDir;
    private string $assetsDir;

    public function __construct(
        ?string $templatesDir = null,
        ?string $assetsDir = null,
    ) {
        $this->templatesDir = $templatesDir ?? dirname(__DIR__, 2) . '/templates';
        $this->assetsDir = $assetsDir ?? dirname(__DIR__, 2) . '/assets';
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return self::LABEL;
    }

    /**
     * @return list<string>
     */
    public function templatePaths(): array
    {
        return [$this->templatesDir];
    }

    /**
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array
    {
        return [
            'admin.css' => [
                'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'admin.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
            'admin.js' => [
                'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'admin.js',
                'contentType' => 'application/javascript; charset=utf-8',
            ],
            'logo.svg' => [
                'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'logo.svg',
                'contentType' => 'image/svg+xml',
            ],
            'favicon.svg' => [
                'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'favicon.svg',
                'contentType' => 'image/svg+xml',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function stylesheets(): array
    {
        return ['/admin/assets/admin.css'];
    }

    /**
     * @return list<string>
     */
    public function scripts(): array
    {
        return ['/admin/assets/admin.js'];
    }

    /**
     * @return array<string, mixed>
     */
    public function variables(): array
    {
        return [];
    }
}
