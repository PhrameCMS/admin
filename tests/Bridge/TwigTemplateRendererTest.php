<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Bridge\TwigTemplateRenderer;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminTemplateException;
use PhrameCms\Admin\Tests\Support\CountingConfigStorage;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\AdminThemeRegistry;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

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
                } elseif ($paramType instanceof ReflectionUnionType) {
                    foreach ($paramType->getTypes() as $innerType) {
                        if ($innerType instanceof ReflectionNamedType) {
                            self::assertStringNotContainsString('Twig\\', $innerType->getName());
                        }
                    }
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
        self::assertCount(5, $files);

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

        $oneTimeHtml = $renderer->render('login_one_time.html.twig', [
            'page_title' => 'One-time sign in',
            'valid' => true,
            'error' => null,
            'token' => 'tok123',
            'csrf_token' => 'csrf_tok_123',
            'username' => '<script>alert(1)</script>',
            'expires_at' => '2026-11-25T12:15:00+00:00',
            'login_path' => '/admin/login',
            'submit_path' => '/admin/login/one-time',
        ]);
        self::assertStringContainsString('<input type="hidden" name="_csrf" value="csrf_tok_123">', $oneTimeHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $oneTimeHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $oneTimeHtml);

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

    public function testCustomModuleNamespacesExtendLayoutAndAdminBaseWithEscapingAndStrictVariables(): void
    {
        $moduleDir = $this->createTempDir();
        $themeDir = $this->createTempDir();

        file_put_contents(
            $themeDir . '/layout.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block brand %}
                <a class="admin-brand-link" href="/admin">Theme Brand</a>
            {% endblock %}
            TWIG,
        );

        file_put_contents(
            $moduleDir . '/dashboard.html.twig',
            <<<'TWIG'
            {% extends 'layout.html.twig' %}

            {% block content %}
                <section class="mod-panel">{{ message }}</section>
            {% endblock %}
            TWIG,
        );

        file_put_contents(
            $moduleDir . '/base_only.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block content %}
                <section class="base-panel">{{ message }}</section>
            {% endblock %}
            TWIG,
        );

        file_put_contents($moduleDir . '/strict.html.twig', '<p>{{ undefined_module_var }}</p>');

        $provider = self::createNamespaceProvider([
            'a' => $moduleDir,
            'my_module_01' => $moduleDir,
        ]);

        $renderer = TwigTemplateRenderer::fromLayers(
            activeThemePaths: [$themeDir],
            namespaceProviders: [$provider],
        );

        $context = [
            'page_title' => 'Module Page',
            'current_path' => '/admin/my-module',
            'csrf_token' => 'tok',
            'actor' => ['id' => 'user_1', 'type' => 'human', 'display_name' => 'admin'],
            'nav_groups' => [],
            'message' => '<script>alert("xss")</script>',
        ];

        // Extending layout.html.twig inherits active theme layout override and preserves HTML auto-escaping
        $html = $renderer->render('@my_module_01/dashboard.html.twig', $context);
        self::assertStringContainsString('Theme Brand', $html);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert("xss")</script>', $html);

        // Extending @admin_base/layout.html.twig resolves directly to built-in layout; single-letter namespace works
        $baseHtml = $renderer->render('@a/base_only.html.twig', $context);
        self::assertStringContainsString('PhrameCMS', $baseHtml);
        self::assertStringNotContainsString('Theme Brand', $baseHtml);
        self::assertStringContainsString('<section class="base-panel">', $baseHtml);

        // strict_variables: true remains enforced in module namespace templates
        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Failed to render template "@my_module_01/strict.html.twig"');
        $renderer->render('@my_module_01/strict.html.twig');
    }

    public function testProjectOverridePrecedenceForModuleNamespacesWithCleanFallback(): void
    {
        $moduleDir = $this->createTempDir();
        $primaryOverride = $this->createTempDir();
        $secondaryOverride = $this->createTempDir();
        $themeDir = $this->createTempDir();

        mkdir($primaryOverride . '/modules/my_module', 0o777, true);
        mkdir($secondaryOverride . '/modules/my_module', 0o777, true);
        mkdir($themeDir . '/modules/my_module', 0o777, true);

        // Non-directory file under modules/other_module must be ignored without error
        file_put_contents($primaryOverride . '/modules/other_module', 'not-a-directory');
        $otherModuleDir = $this->createTempDir();
        file_put_contents($otherModuleDir . '/info.html.twig', '<span>Other Module</span>');

        file_put_contents($moduleDir . '/page.html.twig', '<div data-src="module">Module Page</div>');
        file_put_contents($moduleDir . '/partial.html.twig', '<div data-src="module">Module Partial</div>');
        file_put_contents($moduleDir . '/fallback.html.twig', '<div data-src="module">Module Fallback</div>');

        file_put_contents($secondaryOverride . '/modules/my_module/page.html.twig', '<div data-src="secondary">Secondary Page</div>');
        file_put_contents($secondaryOverride . '/modules/my_module/partial.html.twig', '<div data-src="secondary">Secondary Partial</div>');

        file_put_contents($primaryOverride . '/modules/my_module/page.html.twig', '<div data-src="primary">Primary Page</div>');

        // Theme directory's modules/my_module MUST NOT override module namespace (only projectOverridePaths do)
        file_put_contents($themeDir . '/modules/my_module/fallback.html.twig', '<div data-src="theme">Theme Should Not Win</div>');

        $renderer = TwigTemplateRenderer::fromLayers(
            projectOverridePaths: [$primaryOverride . '/', $secondaryOverride],
            activeThemePaths: [$themeDir],
            namespaces: [
                'my_module' => $moduleDir,
                'other_module' => $otherModuleDir,
            ],
        );

        self::assertSame('<div data-src="primary">Primary Page</div>', $renderer->render('@my_module/page.html.twig'));
        self::assertSame('<div data-src="secondary">Secondary Partial</div>', $renderer->render('@my_module/partial.html.twig'));
        self::assertSame('<div data-src="module">Module Fallback</div>', $renderer->render('@my_module/fallback.html.twig'));
        self::assertSame('<span>Other Module</span>', $renderer->render('@other_module/info.html.twig'));
    }

    public function testDynamicSettingsResolverPreservesModuleNamespacesAndOverridesAcrossThemeSwitches(): void
    {
        $defaultTemplates = $this->createTempDir();
        $darkTemplates = $this->createTempDir();
        $projectOverride = $this->createTempDir();
        $moduleDir = $this->createTempDir();

        file_put_contents($defaultTemplates . '/layout.html.twig', '[DEFAULT]{% block body %}{% endblock %}');
        file_put_contents($darkTemplates . '/layout.html.twig', '[DARK]{% block body %}{% endblock %}');

        file_put_contents($moduleDir . '/view.html.twig', '{% extends "layout.html.twig" %}{% block body %}MODULE_VIEW{% endblock %}');
        file_put_contents($moduleDir . '/unoverridden.html.twig', '{% extends "layout.html.twig" %}{% block body %}MODULE_FALLBACK{% endblock %}');

        mkdir($projectOverride . '/modules/acme_mod', 0o777, true);
        file_put_contents($projectOverride . '/modules/acme_mod/view.html.twig', '{% extends "layout.html.twig" %}{% block body %}OVERRIDE_VIEW{% endblock %}');

        $defaultTheme = new DefaultAdminTheme(templatesDir: $defaultTemplates);
        $darkTheme = new class ($darkTemplates) implements AdminThemeInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function id(): string
            {
                return 'dark';
            }

            public function label(): string
            {
                return 'Dark';
            }

            public function templatePaths(): array
            {
                return [$this->templatesDir];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return [];
            }

            public function scripts(): array
            {
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };

        $storage = new InMemoryConfigStorage();
        $resolver = new AdminSettingsResolver(new AdminThemeRegistry([$defaultTheme, $darkTheme]), $storage);

        $renderer = TwigTemplateRenderer::fromSettingsResolver(
            settingsResolver: $resolver,
            projectOverridePaths: [$projectOverride],
            builtInTemplatesDir: $defaultTemplates,
            namespaceProviders: [self::createNamespaceProvider(['acme_mod' => $moduleDir])],
        );

        self::assertSame('[DEFAULT]OVERRIDE_VIEW', $renderer->render('@acme_mod/view.html.twig'));
        self::assertSame('[DEFAULT]MODULE_FALLBACK', $renderer->render('@acme_mod/unoverridden.html.twig'));

        $storage->write('admin.settings', ['theme' => 'dark', 'brand_name' => 'Dark']);

        self::assertSame('[DARK]OVERRIDE_VIEW', $renderer->render('@acme_mod/view.html.twig'));
        self::assertSame('[DARK]MODULE_FALLBACK', $renderer->render('@acme_mod/unoverridden.html.twig'));
    }

    public function testDirectConstructorWithSettingsResolverHonorsProjectOverridePathsAndLegacyTemplatePaths(): void
    {
        $defaultTemplates = $this->createTempDir();
        $darkTemplates = $this->createTempDir();
        $overrideDir = $this->createTempDir();
        $legacyDir = $this->createTempDir();
        $moduleDir = $this->createTempDir();

        file_put_contents($defaultTemplates . '/layout.html.twig', '[DEFAULT]{% block body %}{% endblock %}');
        file_put_contents($darkTemplates . '/layout.html.twig', '[DARK]{% block body %}{% endblock %}');
        file_put_contents($defaultTemplates . '/root.html.twig', 'DEFAULT_ROOT');
        file_put_contents($overrideDir . '/root.html.twig', 'OVERRIDE_ROOT');
        file_put_contents($legacyDir . '/root.html.twig', 'LEGACY_ROOT');
        file_put_contents($legacyDir . '/legacy_only.html.twig', 'LEGACY_ONLY');

        file_put_contents($moduleDir . '/view.html.twig', '{% extends "layout.html.twig" %}{% block body %}MODULE_VIEW{% endblock %}');
        file_put_contents($moduleDir . '/fallback.html.twig', '{% extends "layout.html.twig" %}{% block body %}MODULE_FALLBACK{% endblock %}');

        mkdir($overrideDir . '/modules/acme_mod', 0o777, true);
        file_put_contents($overrideDir . '/modules/acme_mod/view.html.twig', '{% extends "layout.html.twig" %}{% block body %}OVERRIDE_MOD{% endblock %}');

        $defaultTheme = new DefaultAdminTheme(templatesDir: $defaultTemplates);
        $darkTheme = self::createTheme('dark', 'Dark', [$darkTemplates]);

        $storage = new InMemoryConfigStorage();
        $resolver = new AdminSettingsResolver(new AdminThemeRegistry([$defaultTheme, $darkTheme]), $storage);

        // 1. Direct constructor with settingsResolver + projectOverridePaths honors overrideDir for root & module namespaces
        $directRenderer = new TwigTemplateRenderer(
            baseTemplatesDir: $defaultTemplates,
            settingsResolver: $resolver,
            namespaces: ['acme_mod' => $moduleDir],
            projectOverridePaths: [$overrideDir],
        );

        self::assertInstanceOf(ThemeAwareTemplateRendererInterface::class, $directRenderer);
        self::assertSame('OVERRIDE_ROOT', $directRenderer->render('root.html.twig'));
        self::assertSame('[DEFAULT]OVERRIDE_MOD', $directRenderer->render('@acme_mod/view.html.twig'));
        self::assertSame('[DEFAULT]MODULE_FALLBACK', $directRenderer->render('@acme_mod/fallback.html.twig'));

        $storage->write('admin.settings', ['theme' => 'dark', 'brand_name' => 'Dark']);
        self::assertSame('[DARK]OVERRIDE_MOD', $directRenderer->render('@acme_mod/view.html.twig'));
        self::assertSame('[DARK]MODULE_FALLBACK', $directRenderer->render('@acme_mod/fallback.html.twig'));

        // 2. Legacy constructor passing templatePaths alongside settingsResolver continues working
        $legacyRenderer = new TwigTemplateRenderer(
            templatePaths: [$legacyDir],
            baseTemplatesDir: $defaultTemplates,
            settingsResolver: $resolver,
        );
        self::assertSame('LEGACY_ROOT', $legacyRenderer->render('root.html.twig'));

        // 3. When both projectOverridePaths and templatePaths are passed, projectOverridePaths takes precedence
        $combinedRenderer = new TwigTemplateRenderer(
            templatePaths: [$legacyDir],
            baseTemplatesDir: $defaultTemplates,
            settingsResolver: $resolver,
            projectOverridePaths: [$overrideDir],
        );
        self::assertSame('OVERRIDE_ROOT', $combinedRenderer->render('root.html.twig'));
        self::assertSame('LEGACY_ONLY', $combinedRenderer->render('legacy_only.html.twig'));

        // 4. Blank projectOverridePaths fails fast even when settingsResolver is non-null
        try {
            new TwigTemplateRenderer(
                settingsResolver: $resolver,
                projectOverridePaths: ['   '],
            );
            self::fail('Expected AdminTemplateException for blank projectOverridePaths with settingsResolver.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Template directory path must be a non-empty string.', $exception->getMessage());
        }

        // 5. Blank legacy templatePaths also fails fast when settingsResolver is non-null
        try {
            new TwigTemplateRenderer(
                templatePaths: ['   '],
                settingsResolver: $resolver,
            );
            self::fail('Expected AdminTemplateException for blank templatePaths with settingsResolver.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Template directory path must be a non-empty string.', $exception->getMessage());
        }
    }

    public function testRenderWithThemePathsUsesExplicitPathsWithoutReadingSettingsStorage(): void
    {
        $defaultTemplates = $this->createTempDir();
        $darkTemplates = $this->createTempDir();
        $overrideTemplates = $this->createTempDir();

        file_put_contents($defaultTemplates . '/probe.html.twig', 'DEFAULT_PROBE:{{ label }}');
        file_put_contents($darkTemplates . '/probe.html.twig', 'DARK_PROBE:{{ label }}');
        file_put_contents($defaultTemplates . '/base_only.html.twig', 'BASE_ONLY:{{ label }}');
        file_put_contents($overrideTemplates . '/override_only.html.twig', 'OVERRIDE_ONLY:{{ label }}');
        file_put_contents($darkTemplates . '/override_only.html.twig', 'DARK_SHOULD_NOT_WIN');

        $defaultTheme = new DefaultAdminTheme(templatesDir: $defaultTemplates);
        $darkTheme = self::createTheme('dark', 'Dark', [$darkTemplates]);
        $spyStorage = new CountingConfigStorage();
        $resolver = new AdminSettingsResolver(new AdminThemeRegistry([$defaultTheme, $darkTheme]), $spyStorage);

        $renderer = TwigTemplateRenderer::fromSettingsResolver(
            settingsResolver: $resolver,
            projectOverridePaths: [$overrideTemplates],
            builtInTemplatesDir: $defaultTemplates,
        );

        // renderWithThemePaths() uses the supplied theme paths without calling ConfigStorageInterface::read()
        self::assertSame('DARK_PROBE:ok', $renderer->renderWithThemePaths('probe.html.twig', ['label' => 'ok'], [$darkTemplates]));
        self::assertSame('DEFAULT_PROBE:ok', $renderer->renderWithThemePaths('probe.html.twig', ['label' => 'ok'], [$defaultTemplates]));
        self::assertSame('OVERRIDE_ONLY:ok', $renderer->renderWithThemePaths('override_only.html.twig', ['label' => 'ok'], [$darkTemplates]));
        self::assertSame('BASE_ONLY:ok', $renderer->renderWithThemePaths('base_only.html.twig', ['label' => 'ok'], []));
        self::assertSame(0, $spyStorage->readCount('admin.settings'));

        // Direct render() still resolves dynamically from settingsResolver
        $spyStorage->write('admin.settings', ['theme' => 'dark', 'brand_name' => 'Dark']);
        self::assertSame('DARK_PROBE:live', $renderer->render('probe.html.twig', ['label' => 'live']));
        self::assertSame(1, $spyStorage->readCount('admin.settings'));

        // Empty template name still throws AdminTemplateException
        try {
            $renderer->renderWithThemePaths('   ', [], [$darkTemplates]);
            self::fail('Expected AdminTemplateException for blank template name in renderWithThemePaths.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Template name must be a non-empty string.', $exception->getMessage());
        }

        // Static renderer also supports renderWithThemePaths() using static layers
        $staticRenderer = TwigTemplateRenderer::fromLayers(
            projectOverridePaths: [$overrideTemplates],
            activeThemePaths: [$darkTemplates],
            builtInTemplatesDir: $defaultTemplates,
        );
        self::assertSame('DARK_PROBE:static', $staticRenderer->renderWithThemePaths('probe.html.twig', ['label' => 'static'], [$defaultTemplates]));
    }

    public function testInvalidReservedDuplicateAndMissingNamespacesFailFast(): void
    {
        $validDir = $this->createTempDir();
        $regularFile = $validDir . '/not_a_dir.twig';
        file_put_contents($regularFile, 'hi');

        // Reserved namespace "admin_base"
        try {
            new TwigTemplateRenderer(namespaces: ['admin_base' => $validDir]);
            self::fail('Expected AdminTemplateException for reserved admin_base namespace.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Template namespace "admin_base" is reserved.', $exception->getMessage());
        }

        // Reserved namespace fails fast even with fromSettingsResolver (before render)
        try {
            TwigTemplateRenderer::fromSettingsResolver(
                settingsResolver: new AdminSettingsResolver(new AdminThemeRegistry()),
                namespaceProviders: [self::createNamespaceProvider(['admin_base' => $validDir])],
            );
            self::fail('Expected fast failure for reserved namespace in fromSettingsResolver.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Template namespace "admin_base" is reserved.', $exception->getMessage());
        }

        // Malformed namespaces (including leading digit, trailing newline, uppercase, hyphen, @ prefix, traversal, blank)
        $invalidNames = [
            '',
            '   ',
            '@my_module',
            'MyModule',
            'my-module',
            '1module',
            'my_module!',
            "my_module\n",
            '../evil',
            'foo/bar',
        ];
        foreach ($invalidNames as $invalidName) {
            try {
                new TwigTemplateRenderer(namespaces: [$invalidName => $validDir]);
                self::fail(sprintf('Expected AdminTemplateException for invalid namespace "%s".', $invalidName));
            } catch (AdminTemplateException $exception) {
                self::assertStringContainsString('Invalid template namespace', $exception->getMessage());
            }
        }

        // Duplicate namespace across two providers
        try {
            TwigTemplateRenderer::fromLayers(namespaceProviders: [
                self::createNamespaceProvider(['dup_mod' => $validDir]),
                self::createNamespaceProvider(['dup_mod' => $validDir]),
            ]);
            self::fail('Expected AdminTemplateException for duplicate namespace across providers.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Duplicate template namespace "dup_mod".', $exception->getMessage());
        }

        // Duplicate namespace colliding between explicit namespaces and provider
        try {
            TwigTemplateRenderer::fromLayers(
                namespaces: ['dup_mod' => $validDir],
                namespaceProviders: [self::createNamespaceProvider(['dup_mod' => $validDir])],
            );
            self::fail('Expected AdminTemplateException for duplicate namespace between map and provider.');
        } catch (AdminTemplateException $exception) {
            self::assertSame('Duplicate template namespace "dup_mod".', $exception->getMessage());
        }

        // Blank / whitespace directory path
        foreach (['', '   '] as $blankPath) {
            try {
                new TwigTemplateRenderer(namespaces: ['my_module' => $blankPath]);
                self::fail('Expected AdminTemplateException for blank namespace directory.');
            } catch (AdminTemplateException $exception) {
                self::assertSame(
                    'Template namespace "my_module" directory must be a non-empty string.',
                    $exception->getMessage(),
                );
            }
        }

        // Non-existent directory path
        try {
            new TwigTemplateRenderer(namespaces: ['my_module' => '/nonexistent/phrame/module/templates']);
            self::fail('Expected AdminTemplateException for missing namespace directory.');
        } catch (AdminTemplateException $exception) {
            self::assertSame(
                'Template namespace "my_module" directory "/nonexistent/phrame/module/templates" must be an existing directory.',
                $exception->getMessage(),
            );
        }

        // Regular file path instead of directory
        try {
            new TwigTemplateRenderer(namespaces: ['my_module' => $regularFile]);
            self::fail('Expected AdminTemplateException when namespace path is a regular file.');
        } catch (AdminTemplateException $exception) {
            self::assertStringContainsString('must be an existing directory.', $exception->getMessage());
        }
    }

    /**
     * @param list<string> $templatePaths
     */
    private static function createTheme(string $id, string $label, array $templatePaths): AdminThemeInterface
    {
        return new class ($id, $label, $templatePaths) implements AdminThemeInterface {
            /**
             * @param list<string> $templatePaths
             */
            public function __construct(
                private readonly string $id,
                private readonly string $label,
                private readonly array $templatePaths,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return $this->label;
            }

            public function templatePaths(): array
            {
                return $this->templatePaths;
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return [];
            }

            public function scripts(): array
            {
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };
    }

    public function testRegistersInternalAdminPresenterFiltersWithoutLeakingTwigOrDisablingAutoEscape(): void
    {
        $tempDir = $this->createTempDir();
        file_put_contents(
            $tempDir . '/presenter.html.twig',
            <<<'TWIG'
            state={{ state|admin_state }}
            verb={{ state|admin_transition_verb }}
            enum={{ enum_val|admin_enum_label }}
            time_text={{ ts|admin_time_text }}
            time_html={{ ts|admin_time }}
            xss={{ xss_ts|admin_time }}
            TWIG,
        );

        $renderer = new TwigTemplateRenderer(templatePaths: [$tempDir]);
        $html = $renderer->render('presenter.html.twig', [
            'state' => 'in_review',
            'enum_val' => 'extra_large',
            'ts' => '2026-11-28T06:25:42+00:00',
            'xss_ts' => '"><script>alert(1)</script>',
        ]);

        self::assertStringContainsString('state=In Review', $html);
        self::assertStringContainsString('verb=Submit for Review', $html);
        self::assertStringContainsString('enum=Extra Large', $html);
        self::assertStringContainsString('time_text=Nov 28, 2026 · 06:25', $html);
        self::assertStringContainsString(
            'time_html=<time datetime="2026-11-28T06:25:42+00:00" title="2026-11-28 06:25:42 UTC" class="admin-time">Nov 28, 2026 · 06:25</time>',
            $html,
        );
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    /**
     * @param array<string, string> $namespaces
     */
    private static function createNamespaceProvider(array $namespaces): AdminTemplateNamespaceProviderInterface
    {
        return new class ($namespaces) implements AdminTemplateNamespaceProviderInterface {
            /**
             * @param array<string, string> $namespaces
             */
            public function __construct(private readonly array $namespaces) {}

            public function namespaces(): array
            {
                return $this->namespaces;
            }
        };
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
