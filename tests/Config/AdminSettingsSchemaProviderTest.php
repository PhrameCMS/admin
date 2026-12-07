<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Schema\JsonSchemaValidator;

final class AdminSettingsSchemaProviderTest extends TestCase
{
    public function testProviderMetadataAndSchemaDefinition(): void
    {
        $provider = new AdminSettingsSchemaProvider();
        $schema = $provider->schema();

        self::assertSame('admin.settings', $provider->prefix());
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        self::assertSame('object', $schema['type']);
        self::assertFalse($schema['additionalProperties']);
        self::assertIsArray($schema['properties']);
        self::assertSame([
            'type' => 'string',
            'pattern' => '^[a-z][a-z0-9_]*$',
            'default' => 'default',
        ], $schema['properties']['theme']);
        self::assertSame([
            'type' => 'string',
            'minLength' => 1,
            'maxLength' => 100,
            'default' => 'PhrameCMS',
        ], $schema['properties']['brand_name']);
        self::assertSame([
            'type' => 'string',
            'enum' => ['auto', 'light', 'dark'],
            'default' => 'light',
        ], $schema['properties']['color_scheme']);
        self::assertSame([
            'type' => 'string',
            'enum' => ['blue', 'indigo', 'teal', 'emerald', 'violet', 'amber', 'rose'],
            'default' => 'blue',
        ], $schema['properties']['accent']);
    }

    public function testAcceptsValidAdminSettingsAndSupportsConfigManagerLifecycle(): void
    {
        $activeStorage = new InMemoryConfigStorage();
        $syncStorage = new InMemoryConfigStorage();
        $manager = new ConfigManager(
            storage: $activeStorage,
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [new AdminSettingsSchemaProvider()],
            syncStorage: $syncStorage,
        );

        // Full valid payload
        $result = $manager->set(
            name: 'admin.settings',
            data: [
                'theme' => 'custom_dark',
                'brand_name' => 'Acme Editorial',
            ],
            actorId: 'user_admin',
        );
        self::assertFalse($result->diff->isEmpty());
        self::assertNotNull($result->snapshotId);
        self::assertSame(
            ['brand_name' => 'Acme Editorial', 'theme' => 'custom_dark'],
            $manager->get('admin.settings'),
        );

        // Export & diff with sync storage
        $export = $manager->export();
        self::assertCount(1, $export->diff->created);
        self::assertSame('admin.settings', $export->diff->created[0]->name);
        self::assertTrue($manager->diffWithSync()->isEmpty());

        // Boundary brand_name lengths (1 and 100), legacy {theme, brand_name}, and color_scheme/accent payloads are valid
        $manager->validate('admin.settings', ['theme' => 'a', 'brand_name' => 'X']);
        $manager->validate('admin.settings', ['theme' => 'theme_2', 'brand_name' => str_repeat('B', 100)]);
        $manager->validate('admin.settings', ['theme' => 'default']);
        $manager->validate('admin.settings', ['brand_name' => 'Only Brand']);
        $manager->validate('admin.settings', [
            'theme' => 'default',
            'brand_name' => 'Dark Mode Brand',
            'color_scheme' => 'dark',
            'accent' => 'emerald',
        ]);
        $manager->validate('admin.settings', [
            'color_scheme' => 'auto',
            'accent' => 'rose',
        ]);

        // Rollback cleanly restores previous empty state
        $rollback = $manager->rollback($result->snapshotId, actorId: 'user_admin');
        self::assertCount(1, $rollback->diff->deleted);
        self::assertNull($manager->get('admin.settings'));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloadsProvider(): iterable
    {
        yield 'uppercase theme name' => [
            ['theme' => 'CustomDark', 'brand_name' => 'Acme'],
            '/theme',
        ];
        yield 'hyphen in theme name' => [
            ['theme' => 'custom-dark', 'brand_name' => 'Acme'],
            '/theme',
        ];
        yield 'leading digit in theme name' => [
            ['theme' => '2dark', 'brand_name' => 'Acme'],
            '/theme',
        ];
        yield 'empty theme name' => [
            ['theme' => '', 'brand_name' => 'Acme'],
            '/theme',
        ];
        yield 'non-string theme name' => [
            ['theme' => 42, 'brand_name' => 'Acme'],
            '/theme',
        ];
        yield 'empty brand_name' => [
            ['theme' => 'default', 'brand_name' => ''],
            '/brand_name',
        ];
        yield 'overly long brand_name (101 ASCII chars)' => [
            ['theme' => 'default', 'brand_name' => str_repeat('A', 101)],
            '/brand_name',
        ];
        yield 'non-string brand_name' => [
            ['theme' => 'default', 'brand_name' => ['Acme']],
            '/brand_name',
        ];
        yield 'invalid color_scheme value' => [
            ['theme' => 'default', 'brand_name' => 'Acme', 'color_scheme' => 'midnight'],
            '/color_scheme',
        ];
        yield 'non-string color_scheme value' => [
            ['theme' => 'default', 'brand_name' => 'Acme', 'color_scheme' => true],
            '/color_scheme',
        ];
        yield 'invalid accent value' => [
            ['theme' => 'default', 'brand_name' => 'Acme', 'accent' => '#ff00ff'],
            '/accent',
        ];
        yield 'non-string accent value' => [
            ['theme' => 'default', 'brand_name' => 'Acme', 'accent' => 123],
            '/accent',
        ];
        yield 'unknown additional property' => [
            ['theme' => 'default', 'brand_name' => 'Acme', 'unexpected' => true],
            '/unexpected',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadsProvider')]
    public function testRejectsInvalidAdminSettingsViaConfigManager(array $payload, string $expectedErrorPath): void
    {
        $manager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [new AdminSettingsSchemaProvider()],
        );

        try {
            $manager->validate('admin.settings', $payload);
            self::fail('Expected ConfigValidationException to be thrown.');
        } catch (ConfigValidationException $exception) {
            self::assertSame('admin.settings', $exception->configName());
            $paths = array_map(
                static fn($error): string => $error->path,
                $exception->validationResult()->errors,
            );
            self::assertContains($expectedErrorPath, $paths);
        }
    }
}
