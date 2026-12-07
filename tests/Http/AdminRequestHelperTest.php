<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AdminRequestHelper;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;

final class AdminRequestHelperTest extends TestCase
{
    public function testExtractFormDataPrefersNonEmptyParsedBody(): void
    {
        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('POST', 'http://localhost/admin/test')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($psr17->createStream('reason=from-raw'))
            ->withParsedBody(['reason' => 'from-parsed']);

        self::assertSame(['reason' => 'from-parsed'], AdminRequestHelper::extractFormData($request));
    }

    public function testExtractFormDataFallsBackToUrlEncodedBody(): void
    {
        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('POST', 'http://localhost/admin/test')
            ->withHeader('Content-Type', 'APPLICATION/X-WWW-FORM-URLENCODED; charset=utf-8')
            ->withBody($psr17->createStream('reason=Nightly+run&dry_run=1'));

        self::assertSame(
            ['reason' => 'Nightly run', 'dry_run' => '1'],
            AdminRequestHelper::extractFormData($request),
        );
    }

    public function testExtractFormDataReturnsEmptyArrayWhenBodyIsMissingOrUnsupported(): void
    {
        $psr17 = new Psr17Factory();

        $emptyUrlEncoded = $psr17->createServerRequest('POST', 'http://localhost/admin/test')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        self::assertSame([], AdminRequestHelper::extractFormData($emptyUrlEncoded));

        $jsonRequest = $psr17->createServerRequest('POST', 'http://localhost/admin/test')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($psr17->createStream('{"a":1}'));
        self::assertSame([], AdminRequestHelper::extractFormData($jsonRequest));
    }

    public function testStringParamTrimsStringsAndReturnsEmptyForNonStrings(): void
    {
        $params = [
            'name' => '  Alice  ',
            'count' => 42,
            'list' => ['a'],
        ];

        self::assertSame('Alice', AdminRequestHelper::stringParam($params, 'name'));
        self::assertSame('', AdminRequestHelper::stringParam($params, 'count'));
        self::assertSame('', AdminRequestHelper::stringParam($params, 'list'));
        self::assertSame('', AdminRequestHelper::stringParam($params, 'missing'));
    }

    public function testIsTruthyFlagRecognizesStandardTruthyAndFalsyValues(): void
    {
        self::assertTrue(AdminRequestHelper::isTruthyFlag(true));
        self::assertTrue(AdminRequestHelper::isTruthyFlag(1));
        self::assertTrue(AdminRequestHelper::isTruthyFlag('1'));
        self::assertTrue(AdminRequestHelper::isTruthyFlag(' true '));
        self::assertTrue(AdminRequestHelper::isTruthyFlag('ON'));
        self::assertTrue(AdminRequestHelper::isTruthyFlag('Yes'));

        self::assertFalse(AdminRequestHelper::isTruthyFlag(false));
        self::assertFalse(AdminRequestHelper::isTruthyFlag(0));
        self::assertFalse(AdminRequestHelper::isTruthyFlag(2));
        self::assertFalse(AdminRequestHelper::isTruthyFlag('0'));
        self::assertFalse(AdminRequestHelper::isTruthyFlag('false'));
        self::assertFalse(AdminRequestHelper::isTruthyFlag('off'));
        self::assertFalse(AdminRequestHelper::isTruthyFlag(''));
        self::assertFalse(AdminRequestHelper::isTruthyFlag(null));
        self::assertFalse(AdminRequestHelper::isTruthyFlag(['1']));
    }

    public function testExtractValidationMessagesFormatsPathAndRootErrorsAndFallback(): void
    {
        $withErrors = ValidationException::fromResult(
            new ValidationResult([
                new ValidationError('/title', 'Must not be empty.', 'required'),
                new ValidationError('', 'Payload invalid.', 'type'),
            ]),
            'Validation failed.',
        );

        self::assertSame(
            [
                '/title: Must not be empty.',
                'Payload invalid.',
            ],
            AdminRequestHelper::extractValidationMessages($withErrors),
        );

        $withoutErrors = new ValidationException('Fallback validation message.');
        self::assertSame(
            ['Fallback validation message.'],
            AdminRequestHelper::extractValidationMessages($withoutErrors),
        );
    }
}
