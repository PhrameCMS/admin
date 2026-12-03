<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\FormFieldDescriptor;

final class FormFieldDescriptorTest extends TestCase
{
    public function testValidDescriptorAndSerialization(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'rating',
            label: 'Rating',
            fieldType: 'integer',
            inputType: 'number',
            required: true,
            multiple: false,
            cardinality: 1,
            description: 'Score from 1 to 5.',
            pattern: null,
            min: 1,
            max: 5,
            enumOptions: [],
            defaultValue: 3,
            widgetTemplate: '@my_module/widgets/rating.html.twig',
            schemaType: 'integer',
            targetEntityType: 'taxonomy',
            targetBundles: ['category', 'tag'],
            textFormat: 'markdown',
            minLength: 3,
            maxLength: 120,
            weight: -10,
        );

        $expected = [
            'name' => 'rating',
            'label' => 'Rating',
            'fieldType' => 'integer',
            'inputType' => 'number',
            'required' => true,
            'multiple' => false,
            'cardinality' => 1,
            'description' => 'Score from 1 to 5.',
            'pattern' => null,
            'min' => 1,
            'max' => 5,
            'enumOptions' => [],
            'defaultValue' => 3,
            'widgetTemplate' => '@my_module/widgets/rating.html.twig',
            'schemaType' => 'integer',
            'targetEntityType' => 'taxonomy',
            'targetBundles' => ['category', 'tag'],
            'textFormat' => 'markdown',
            'minLength' => 3,
            'maxLength' => 120,
            'weight' => -10,
        ];

        self::assertSame($expected, $descriptor->toArray());
        self::assertSame($expected, $descriptor->jsonSerialize());
    }

    public function testAcceptsCustomHtmlInputTypesAndDefaultsOptionalWidgetMetadataToNull(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'accent',
            label: 'Accent Color',
            fieldType: 'color',
            inputType: 'color',
        );

        self::assertSame('color', $descriptor->inputType);
        self::assertNull($descriptor->widgetTemplate);
        self::assertNull($descriptor->schemaType);
        self::assertNull($descriptor->targetEntityType);
        self::assertSame([], $descriptor->targetBundles);
        self::assertNull($descriptor->textFormat);
        self::assertNull($descriptor->minLength);
        self::assertNull($descriptor->maxLength);
        self::assertSame(0, $descriptor->weight);
    }

    public function testEqualAndZeroLengthBoundsAreAllowed(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'website',
            label: 'Website',
            fieldType: 'url',
            inputType: 'url',
            minLength: 0,
            maxLength: 0,
        );

        self::assertSame(0, $descriptor->minLength);
        self::assertSame(0, $descriptor->maxLength);
    }

    public function testRejectsNegativeMinLength(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Form field "website" minLength (-1) must be non-negative.');
        new FormFieldDescriptor(
            name: 'website',
            label: 'Website',
            fieldType: 'url',
            inputType: 'url',
            minLength: -1,
        );
    }

    public function testRejectsNegativeMaxLength(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Form field "website" maxLength (-1) must be non-negative.');
        new FormFieldDescriptor(
            name: 'website',
            label: 'Website',
            fieldType: 'url',
            inputType: 'url',
            maxLength: -1,
        );
    }

    public function testRejectsMinLengthGreaterThanMaxLength(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Form field "website" minLength (50) cannot exceed maxLength (10).');
        new FormFieldDescriptor(
            name: 'website',
            label: 'Website',
            fieldType: 'url',
            inputType: 'url',
            minLength: 50,
            maxLength: 10,
        );
    }

    public function testRejectsInvalidTextFormat(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Invalid textFormat "rst" for form field "body".');
        new FormFieldDescriptor(
            name: 'body',
            label: 'Body',
            fieldType: 'text',
            inputType: 'textarea',
            textFormat: 'rst',
        );
    }

    public function testRejectsBlankTargetEntityType(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'category',
            label: 'Category',
            fieldType: 'entity_reference',
            inputType: 'text',
            targetEntityType: '   ',
        );
    }

    public function testRejectsBlankWidgetTemplate(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'body',
            label: 'Body',
            fieldType: 'markdown',
            inputType: 'textarea',
            widgetTemplate: '   ',
        );
    }

    public function testRejectsInvalidSchemaType(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'body',
            label: 'Body',
            fieldType: 'custom',
            inputType: 'text',
            schemaType: 'null',
        );
    }

    public function testEqualMinAndMaxBoundsAreAllowed(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'fixed',
            label: 'Fixed',
            fieldType: 'integer',
            inputType: 'number',
            min: 5,
            max: 5,
        );

        self::assertSame(5, $descriptor->min);
        self::assertSame(5, $descriptor->max);
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(name: ' ', label: 'Title', fieldType: 'string', inputType: 'text');
    }

    public function testRejectsEmptyLabel(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(name: 'title', label: '', fieldType: 'string', inputType: 'text');
    }

    public function testRejectsEmptyFieldType(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: ' ', inputType: 'text');
    }

    public function testRejectsUnsupportedInputType(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: 'string', inputType: 'password');
    }

    public function testRejectsZeroCardinality(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: 'string', inputType: 'text', cardinality: 0);
    }

    public function testRejectsCardinalityLessThanUnlimited(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'tags',
            label: 'Tags',
            fieldType: 'string',
            inputType: 'text',
            multiple: true,
            cardinality: -2,
        );
    }

    public function testRejectsInconsistentMultipleAndSingleCardinality(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'title',
            label: 'Title',
            fieldType: 'string',
            inputType: 'text',
            multiple: true,
            cardinality: 1,
        );
    }

    public function testRejectsInconsistentSingleAndMultipleCardinality(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'tags',
            label: 'Tags',
            fieldType: 'string',
            inputType: 'text',
            multiple: false,
            cardinality: 3,
        );
    }

    public function testRejectsMinGreaterThanMax(): void
    {
        $this->expectException(AdminException::class);
        new FormFieldDescriptor(
            name: 'score',
            label: 'Score',
            fieldType: 'float',
            inputType: 'number',
            min: 10.5,
            max: 2.5,
        );
    }
}
