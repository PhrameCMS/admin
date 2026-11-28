<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\FieldWidgetContext;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final class FieldWidgetContextTest extends TestCase
{
    public function testDefaultsWhenConstructedWithMinimalArguments(): void
    {
        $context = new FieldWidgetContext(
            fieldName: 'hero_image',
            fieldType: 'entity_reference',
        );

        self::assertSame('hero_image', $context->fieldName);
        self::assertSame('entity_reference', $context->fieldType);
        self::assertFalse($context->multiple);
        self::assertSame(1, $context->cardinality);
        self::assertNull($context->schemaType);
        self::assertNull($context->targetEntityType);
        self::assertSame([], $context->targetBundles);
        self::assertSame([], $context->enumOptions);
        self::assertNull($context->pattern);
        self::assertFalse($context->required);
    }

    public function testFromDescriptorCopiesAllRelevantMetadata(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'gallery',
            label: 'Gallery',
            fieldType: 'entity_reference',
            inputType: 'text',
            required: true,
            multiple: true,
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
            description: 'Attached media items.',
            pattern: '^ent_[a-z0-9]+$',
            enumOptions: ['ent_a', 'ent_b'],
            widgetTemplate: '@media/widgets/media_picker.html.twig',
            schemaType: 'string',
            targetEntityType: 'media',
            targetBundles: ['image', 'document'],
        );

        $context = FieldWidgetContext::fromDescriptor($descriptor);

        self::assertSame('gallery', $context->fieldName);
        self::assertSame('entity_reference', $context->fieldType);
        self::assertTrue($context->multiple);
        self::assertSame(FieldStorageDefinition::UNLIMITED_CARDINALITY, $context->cardinality);
        self::assertSame('string', $context->schemaType);
        self::assertSame('media', $context->targetEntityType);
        self::assertSame(['image', 'document'], $context->targetBundles);
        self::assertSame(['ent_a', 'ent_b'], $context->enumOptions);
        self::assertSame('^ent_[a-z0-9]+$', $context->pattern);
        self::assertTrue($context->required);
    }

    public function testRejectsEmptyFieldName(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('fieldName');

        new FieldWidgetContext(fieldName: '', fieldType: 'string');
    }

    public function testRejectsWhitespaceOnlyFieldName(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('fieldName');

        new FieldWidgetContext(fieldName: '   ', fieldType: 'string');
    }

    public function testRejectsEmptyFieldType(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('fieldType');

        new FieldWidgetContext(fieldName: 'title', fieldType: '');
    }

    public function testRejectsWhitespaceOnlyFieldType(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('fieldType');

        new FieldWidgetContext(fieldName: 'title', fieldType: '   ');
    }
}
