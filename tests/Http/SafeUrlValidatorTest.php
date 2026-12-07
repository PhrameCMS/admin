<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\SafeUrlValidator;

final class SafeUrlValidatorTest extends TestCase
{
    #[DataProvider('validRelativePathsProvider')]
    public function testAcceptsValidRelativePaths(string $path): void
    {
        self::assertTrue(SafeUrlValidator::isSafeRelativePath($path));
        self::assertTrue(SafeUrlValidator::isSafeUrl($path));
        self::assertSame($path, SafeUrlValidator::sanitizeUrl('  ' . $path . '  '));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validRelativePathsProvider(): iterable
    {
        yield 'root' => ['/'];
        yield 'admin path' => ['/admin/content/node/article'];
        yield 'query and fragment' => ['/posts/hello?preview=1#top'];
    }

    #[DataProvider('validExternalUrlsProvider')]
    public function testAcceptsValidHttpAndHttpsUrls(string $url): void
    {
        self::assertFalse(SafeUrlValidator::isSafeRelativePath($url));
        self::assertTrue(SafeUrlValidator::isSafeUrl($url));
        self::assertSame($url, SafeUrlValidator::sanitizeUrl(' ' . $url . ' '));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validExternalUrlsProvider(): iterable
    {
        yield 'https' => ['https://example.test/posts/hello'];
        yield 'http with port' => ['http://localhost:8080/blog/1'];
        yield 'uppercase scheme' => ['HTTPS://EXAMPLE.TEST/article'];
    }

    #[DataProvider('unsafeUrlsProvider')]
    public function testRejectsUnsafeUrlsAndSchemes(string $url): void
    {
        self::assertFalse(SafeUrlValidator::isSafeRelativePath($url));
        self::assertFalse(SafeUrlValidator::isSafeUrl($url));
        self::assertNull(SafeUrlValidator::sanitizeUrl($url));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsafeUrlsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'relative without slash' => ['posts/hello'];
        yield 'protocol-relative' => ['//evil.example/phish'];
        yield 'backslash protocol-relative' => ['/\\evil.example/phish'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'uppercase javascript' => ['JAVASCRIPT:alert(1)'];
        yield 'data scheme' => ['data:text/html,<script>alert(1)</script>'];
        yield 'vbscript scheme' => ['vbscript:msgbox(1)'];
        yield 'ftp scheme' => ['ftp://files.example.test/a.txt'];
        yield 'https without host' => ['https:///no-host'];
        yield 'https with space' => ['https://example.test/a b'];
        yield 'crlf injection' => ["/admin\r\nX-Injected: 1"];
        yield 'trailing newline' => ["/admin/content\n"];
        yield 'null byte' => ["/admin\x00"];
    }

    public function testSanitizeUrlHandlesNull(): void
    {
        self::assertNull(SafeUrlValidator::sanitizeUrl(null));
    }
}
