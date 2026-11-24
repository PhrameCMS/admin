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
        ];

        self::assertSame($expected, $descriptor->toArray());
        self::assertSame($expected, $descriptor->jsonSerialize());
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
