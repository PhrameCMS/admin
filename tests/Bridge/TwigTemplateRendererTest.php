<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Bridge\TwigTemplateRenderer;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminTemplateException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

final class TwigTemplateRendererTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testImplementsTemplateRendererInterfaceWithoutLeakingTwigTypes(): void
    {
        $renderer = new TwigTemplateRenderer();
        self::assertInstanceOf(TemplateRendererInterface::class, $renderer);

        $reflection = new ReflectionClass(TwigTemplateRenderer::class);
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $returnType = $method->getReturnType();
            if ($returnType instanceof ReflectionNamedType) {
                self::assertStringNotContainsString('Twig\\', $returnType->getName());
            }

            foreach ($method->getParameters() as $parameter) {
                $paramType = $parameter->getType();
                if ($paramType instanceof ReflectionNamedType) {
                    self::assertStringNotContainsString('Twig\\', $paramType->getName());
                }
            }
        }
    }

    public function testHtmlAutoEscapingEscapesScriptInjection(): void
    {
        $templatesDir = $this->createTempDir();
        file_put_contents($templatesDir . '/xss.html.twig', '<p>{{ payload }}</p><input value="{{ attr }}">');

        $renderer = new TwigTemplateRenderer($templatesDir);
        $html = $renderer->render('xss.html.twig', [
            'payload' => '<script>alert(1)</script>',
            'attr' => '" onmouseover="alert(2)',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&quot; onmouseover=&quot;alert(2)', $html);
    }

    public function testStrictVariablesRejectsUndefinedVariables(): void
    {
        $templatesDir = $this->createTempDir();
        file_put_contents($templatesDir . '/strict.html.twig', '<p>{{ missing_var }}</p>');

        $renderer = new TwigTemplateRenderer($templatesDir);

        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Failed to render template "strict.html.twig"');

        $renderer->render('strict.html.twig');
    }

    public function testMissingTemplateThrowsAdminTemplateException(): void
    {
        $templatesDir = $this->createTempDir();
        $renderer = new TwigTemplateRenderer($templatesDir);

        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Failed to render template "does_not_exist.html.twig"');

        $renderer->render('does_not_exist.html.twig');
    }

    public function testEmptyTemplateNameThrowsAdminTemplateException(): void
    {
        $renderer = new TwigTemplateRenderer();

        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Template name must be a non-empty string.');

        $renderer->render('   ');
    }

    public function testInvalidConstructorConfigurationThrowsAdminTemplateException(): void
    {
        try {
            new TwigTemplateRenderer([]);
            self::fail('Expected AdminTemplateException for empty template paths.');
        } catch (AdminTemplateException $exception) {
            self::assertStringContainsString('At least one template directory', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer(['   ']);
            self::fail('Expected AdminTemplateException for whitespace template path.');
        } catch (AdminTemplateException $exception) {
            self::assertStringContainsString('non-empty string', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer(null, '   ');
            self::fail('Expected AdminTemplateException for whitespace cache directory.');
        } catch (AdminTemplateException $exception) {
            self::assertStringContainsString('Template cache directory', $exception->getMessage());
        }

        try {
            new TwigTemplateRenderer('/nonexistent/phrame/templates/dir');
            self::fail('Expected AdminTemplateException for missing directory.');
        } catch (AdminTemplateException $exception) {
            self::assertStringContainsString('Failed to initialize template loader', $exception->getMessage());
        }
    }

    public function testSupportsTemplateCachingDirectoryAndMultipleTemplatePaths(): void
    {
        $primaryDir = $this->createTempDir();
        $fallbackDir = $this->createTempDir();
        $cacheDir = $this->createTempDir();

        file_put_contents($fallbackDir . '/hello.html.twig', '<span>Hello {{ name }}</span>');

        $renderer = new TwigTemplateRenderer([$primaryDir, $fallbackDir], $cacheDir, debug: false);
        $output = $renderer->render('hello.html.twig', ['name' => 'World']);

        self::assertSame('<span>Hello World</span>', $output);

        $cacheEntries = glob($cacheDir . '/*');
        self::assertIsArray($cacheEntries);
        self::assertNotEmpty($cacheEntries);
    }

    public function testBundledTemplatesRenderWithoutInlineScriptsStylesOrRawFilters(): void
    {
        $templatesDir = dirname(__DIR__, 2) . '/templates';
        $files = glob($templatesDir . '/*.html.twig');
        self::assertIsArray($files);
        self::assertCount(4, $files);

        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            self::assertStringNotContainsString('|raw', $source, sprintf('Template "%s" must not use |raw.', $file));
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $source);
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $source);
            self::assertStringNotContainsString('https://', $source);
            self::assertStringNotContainsString('http://', $source);
        }

        $renderer = new TwigTemplateRenderer();
        $loginHtml = $renderer->render('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '<script>alert(1)</script>',
            'error' => 'Invalid credentials',
            'csrf_token' => '',
        ]);

        self::assertStringContainsString('name="_csrf"', $loginHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $loginHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $loginHtml);

        $errorHtml = $renderer->render('error.html.twig', [
            'page_title' => 'Forbidden',
            'status_code' => 403,
            'error_title' => 'Forbidden',
            'error_message' => '<b>Denied</b>',
            'back_path' => '/admin',
            'back_label' => 'Back',
        ]);

        self::assertStringContainsString('403 — Forbidden', $errorHtml);
        self::assertStringContainsString('&lt;b&gt;Denied&lt;/b&gt;', $errorHtml);
    }

    public function testBaseNamespaceAllowsExtendingAdminBaseLayoutAndOverridingSingleBlockWithFallback(): void
    {
        $overrideDir = $this->createTempDir();
        file_put_contents(
            $overrideDir . '/layout.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block head_extra %}
                <link rel="stylesheet" href="/admin/assets/custom.css">
            {% endblock %}

            {% block brand %}
                <a class="admin-brand-link" href="/admin">Custom Brand: {{ theme.brand_name }}</a>
            {% endblock %}

            {% block topbar_actions %}
                <span class="custom-topbar-badge">Beta</span>
                {{ parent() }}
            {% endblock %}

            {% block scripts_extra %}
                <script src="/admin/assets/extra.js" defer></script>
            {% endblock %}
            TWIG,
        );

        $renderer = TwigTemplateRenderer::fromLayers(projectOverridePaths: [$overrideDir]);

        // dashboard.html.twig is NOT in $overrideDir: falls back to built-in dashboard,
        // which extends layout.html.twig -> resolves to $overrideDir/layout.html.twig -> extends @admin_base/layout.html.twig
        $dashboardHtml = $renderer->render('dashboard.html.twig', [
            'page_title' => 'Dashboard',
            'current_path' => '/admin',
            'csrf_token' => 'tok',
            'actor' => ['id' => 'user_1', 'type' => 'human'],
            'nav_groups' => [],
            'theme' => [
                'id' => 'custom',
                'label' => 'Custom',
                'brand_name' => 'Acme',
                'stylesheets' => ['/admin/assets/admin.css', '/admin/assets/theme.css'],
                'scripts' => ['/admin/assets/admin.js'],
                'variables' => [],
            ],
            'schema' => [
                'permitted' => true,
                'entity_type_count' => 0,
                'bundle_count' => 0,
                'bundles' => [],
            ],
            'queue' => [
                'permitted' => true,
                'draft_count' => 0,
                'in_review_count' => 0,
                'skipped_bundles' => 0,
                'items' => [],
            ],
            'audit' => [
                'permitted' => true,
                'agent_count' => 0,
                'denied_count' => 0,
                'agent_activity' => [],
                'denied_attempts' => [],
            ],
        ]);

        self::assertStringContainsString('<title>Dashboard — Acme Admin</title>', $dashboardHtml);
        self::assertStringContainsString('href="/admin/assets/theme.css"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/assets/custom.css"', $dashboardHtml);
        self::assertStringContainsString('Custom Brand: Acme', $dashboardHtml);
        self::assertStringContainsString('<span class="custom-topbar-badge">Beta</span>', $dashboardHtml);
        self::assertStringContainsString('src="/admin/assets/extra.js" defer', $dashboardHtml);

        // Non-overridden login.html.twig still falls back cleanly to built-in templates/
        $loginHtml = $renderer->render('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => '',
            'theme' => [
                'id' => 'custom',
                'label' => 'Custom',
                'brand_name' => 'Acme',
                'stylesheets' => ['/admin/assets/theme.css'],
                'scripts' => [],
                'variables' => [],
            ],
        ]);

        self::assertStringContainsString('<title>Sign in — Acme Admin</title>', $loginHtml);
        self::assertStringContainsString('Acme Admin', $loginHtml);
        self::assertStringContainsString('href="/admin/assets/theme.css"', $loginHtml);
        self::assertStringNotContainsString('<script', $loginHtml);
    }

    public function testLayeredTemplatePrecedenceProjectOverridesThemeOverridesBuiltIn(): void
    {
        $projectDir = $this->createTempDir();
        $themeDir = $this->createTempDir();

        file_put_contents($themeDir . '/dashboard.html.twig', '<div data-source="theme-dashboard">Theme</div>');
        file_put_contents($projectDir . '/dashboard.html.twig', '<div data-source="project-dashboard">Project</div>');
        file_put_contents($themeDir . '/error.html.twig', '<div data-source="theme-error">{{ status_code }}</div>');

        $renderer = TwigTemplateRenderer::fromLayers(
            projectOverridePaths: [$projectDir . '/'],
            activeThemePaths: [$themeDir, $projectDir],
        );

        self::assertSame('<div data-source="project-dashboard">Project</div>', $renderer->render('dashboard.html.twig'));
        self::assertSame('<div data-source="theme-error">404</div>', $renderer->render('error.html.twig', ['status_code' => 404]));

        // Built-in login.html.twig still resolves via final fallback
        $loginHtml = $renderer->render('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => '',
        ]);
        self::assertStringContainsString('PhrameCMS Admin', $loginHtml);

        // Empty layers cleanly use built-in templates and @admin_base
        $defaultRenderer = TwigTemplateRenderer::fromLayers();
        self::assertStringContainsString('PhrameCMS Admin', $defaultRenderer->render('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => '',
        ]));
    }

    public function testBlankBaseTemplatesDirThrowsAdminTemplateException(): void
    {
        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Base template directory must be a non-empty string or null.');

        new TwigTemplateRenderer(null, null, false, '   ');
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_twig_' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
