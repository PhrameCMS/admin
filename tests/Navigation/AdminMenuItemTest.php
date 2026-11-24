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

        $expected = [
            'id' => 'dashboard',
            'label' => 'Dashboard',
            'path' => '/admin',
            'group' => 'system',
            'weight' => 0,
            'requiredPermission' => null,
        ];

        self::assertSame($expected, $item->toArray());
        self::assertSame($expected, $item->jsonSerialize());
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
