<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Core\Schema\ValidationError;

final class FieldCoercionResultTest extends TestCase
{
    public function testValueFactoryRepresentsValidNonEmptyCoercedValue(): void
    {
        $scalar = FieldCoercionResult::value('#ff00aa');
        self::assertSame('#ff00aa', $scalar->value);
        self::assertTrue($scalar->hasValue);
        self::assertSame([], $scalar->errors);
        self::assertTrue($scalar->isValid());
        self::assertFalse($scalar->isEmpty());

        $explicitNull = FieldCoercionResult::value(null);
        self::assertNull($explicitNull->value);
        self::assertTrue($explicitNull->hasValue);
        self::assertTrue($explicitNull->isValid());
        self::assertFalse($explicitNull->isEmpty());

        $explicitFalse = FieldCoercionResult::value(false);
        self::assertFalse($explicitFalse->value);
        self::assertTrue($explicitFalse->hasValue);
        self::assertFalse($explicitFalse->isEmpty());

        $structured = FieldCoercionResult::value(['lat' => 55.6761, 'lng' => 12.5683]);
        self::assertSame(['lat' => 55.6761, 'lng' => 12.5683], $structured->value);
        self::assertTrue($structured->hasValue);
        self::assertTrue($structured->isValid());
        self::assertFalse($structured->isEmpty());
    }

    public function testEmptyFactoryRepresentsValidEmptyInput(): void
    {
        $result = FieldCoercionResult::empty();

        self::assertNull($result->value);
        self::assertFalse($result->hasValue);
        self::assertSame([], $result->errors);
        self::assertTrue($result->isValid());
        self::assertTrue($result->isEmpty());
    }

    public function testErrorsFactoryRepresentsInvalidCoercion(): void
    {
        $error = new ValidationError('/accent_color', 'Must be a valid hex color.', 'pattern');
        $result = FieldCoercionResult::errors([$error]);

        self::assertNull($result->value);
        self::assertFalse($result->hasValue);
        self::assertSame([$error], $result->errors);
        self::assertFalse($result->isValid());
        self::assertFalse($result->isEmpty());
    }

    public function testErrorsFactoryRejectsEmptyErrorList(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('must contain at least one ValidationError');

        FieldCoercionResult::errors([]);
    }
}
