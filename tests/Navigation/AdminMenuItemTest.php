<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Navigation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Navigation\AdminMenuItem;

final class AdminMenuItemTest extends TestCase
{
    public function testValidMenuItemWithDefaultsAndSerialization(): void
    {
        $item = new AdminMenuItem(
            id: 'dashboard',
            label: 'Dashboard',
            path: '/admin',
            group: 'system',
        );

        self::assertSame('dashboard', $item->id);
        self::assertSame('Dashboard', $item->label);
        self::assertSame('/admin', $item->path);
        self::assertSame('system', $item->group);
        self::assertSame(0, $item->weight);
        self::assertNull($item->requiredPermission);
        self::assertNull($item->icon);
        self::assertNull($item->badge);
        self::assertFalse($item->external);
        self::assertSame([], $item->children);

        $expected = [
            'id' => 'dashboard',
            'label' => 'Dashboard',
            'path' => '/admin',
            'group' => 'system',
            'weight' => 0,
            'requiredPermission' => null,
            'icon' => null,
            'badge' => null,
            'external' => false,
            'children' => [],
        ];

        self::assertSame($expected, $item->toArray());
        self::assertSame($expected, $item->jsonSerialize());
    }

    public function testEnrichedMenuItemWithIconBadgeExternalAndNestedChildren(): void
    {
        $child = new AdminMenuItem(
            id: 'content.article',
            label: 'Articles',
            path: '/admin/content/content/article',
            group: 'content',
            weight: 10,
            requiredPermission: 'entity.content.read',
            icon: 'file',
            badge: '12',
        );

        $parent = new AdminMenuItem(
            id: 'content',
            label: 'Content',
            path: '/admin/content',
            group: 'content',
            weight: 5,
            requiredPermission: 'schema.read',
            icon: 'content',
            badge: 'New',
            external: false,
            children: [$child],
        );

        $externalHttps = new AdminMenuItem(
            id: 'live_site',
            label: 'View Live Site',
            path: 'https://example.test/',
            group: 'overview',
            weight: 99,
            icon: 'globe',
            external: true,
        );

        $externalRelative = new AdminMenuItem(
            id: 'local_site',
            label: 'View Site',
            path: '/',
            group: 'overview',
            external: true,
        );

        self::assertSame('content', $parent->icon);
        self::assertSame('New', $parent->badge);
        self::assertFalse($parent->external);
        self::assertCount(1, $parent->children);
        self::assertSame('Articles', $parent->toArray()['children'][0]['label']);
        self::assertSame('12', $parent->toArray()['children'][0]['badge']);
        self::assertTrue($externalHttps->external);
        self::assertSame('https://example.test/', $externalHttps->path);
        self::assertTrue($externalRelative->external);
        self::assertSame('/', $externalRelative->path);
    }

    #[DataProvider('invalidExternalPathProvider')]
    public function testRejectsUnsafeExternalPath(string $path): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('External admin menu item path');

        new AdminMenuItem(
            id: 'ext',
            label: 'External',
            path: $path,
            group: 'overview',
            external: true,
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidExternalPathProvider(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,hi'];
        yield 'protocol-relative' => ['//evil.example/x'];
        yield 'backslash protocol-relative' => ['/\\evil.example/x'];
        yield 'missing scheme or slash' => ['example.test'];
        yield 'newline' => ["https://example.test/\n"];
    }

    public function testRejectsInvalidIconAndBadge(): void
    {
        try {
            new AdminMenuItem(id: 'x', label: 'X', path: '/admin/x', group: 'system', icon: 'Invalid Icon!');
            self::fail('Expected AdminException for invalid icon.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('icon', $exception->getMessage());
        }

        try {
            new AdminMenuItem(id: 'x', label: 'X', path: '/admin/x', group: 'system', badge: '   ');
            self::fail('Expected AdminException for blank badge.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('badge', $exception->getMessage());
        }

        try {
            new AdminMenuItem(id: 'x', label: 'X', path: '/admin/x', group: 'system', badge: "3\n");
            self::fail('Expected AdminException for control characters in badge.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('badge', $exception->getMessage());
        }
    }

    public function testValidMenuItemWithExplicitWeightAndPermission(): void
    {
        $item = new AdminMenuItem(
            id: 'audit',
            label: 'Audit Log',
            path: '/admin/audit',
            group: 'system',
            weight: 50,
            requiredPermission: 'audit.read',
        );

        self::assertSame(50, $item->weight);
        self::assertSame('audit.read', $item->requiredPermission);
        self::assertSame('audit.read', $item->toArray()['requiredPermission']);
    }

    #[DataProvider('invalidIdProvider')]
    public function testRejectsEmptyId(string $id): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('ID');

        new AdminMenuItem(id: $id, label: 'Content', path: '/admin/content', group: 'content');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidIdProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
    }

    #[DataProvider('invalidLabelProvider')]
    public function testRejectsEmptyLabel(string $label): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('label');

        new AdminMenuItem(id: 'content', label: $label, path: '/admin/content', group: 'content');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidLabelProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ["\t\n"];
    }

    #[DataProvider('invalidPathProvider')]
    public function testRejectsInvalidPath(string $path): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('path');

        new AdminMenuItem(id: 'content', label: 'Content', path: $path, group: 'content');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidPathProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'missing leading slash' => ['admin/content'];
        yield 'absolute url' => ['https://example.com/admin'];
        yield 'protocol-relative url' => ['//evil.example/admin'];
        yield 'crlf injection' => ["/admin\r\nLocation: https://evil.example"];
        yield 'null byte' => ["/admin\x00"];
    }

    public function testRejectsEmptyGroup(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('group');

        new AdminMenuItem(id: 'content', label: 'Content', path: '/admin/content', group: '   ');
    }

    public function testRejectsBlankRequiredPermission(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('permission');

        new AdminMenuItem(
            id: 'content',
            label: 'Content',
            path: '/admin/content',
            group: 'content',
            requiredPermission: '  ',
        );
    }
}
