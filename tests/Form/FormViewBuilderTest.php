<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\FormViewBuilder;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final class FormViewBuilderTest extends TestCase
{
    public function testBuildsFieldViewsForAllTypesWithDefaultsAndStoredValues(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true, defaultValue: 'Untitled'),
            new FormFieldDescriptor('body', 'Body', 'text', 'textarea'),
            new FormFieldDescriptor('views', 'Views', 'integer', 'number', min: 0, max: 1000),
            new FormFieldDescriptor('rating', 'Rating', 'float', 'number', min: 0.5, max: 5.0),
            new FormFieldDescriptor('featured', 'Featured', 'boolean', 'checkbox', defaultValue: true),
            new FormFieldDescriptor('published_at', 'Published At', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY),
            new FormFieldDescriptor('flags', 'Flags', 'boolean', 'checkbox', multiple: true, cardinality: 3),
        ];

        // Defaults when no values provided
        $defaults = $builder->buildFieldViews($descriptors);
        self::assertSame('Untitled', $defaults[0]['value']);
        self::assertTrue($defaults[4]['checked']);
        self::assertSame('1', $defaults[4]['value']);
        self::assertSame([''], $defaults[7]['values']);

        // Stored values formatted cleanly for inputs
        $stored = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'title' => 'My Post',
                'body' => 'Hello',
                'views' => 42,
                'rating' => 4.5,
                'featured' => false,
                'published_at' => '2026-11-24T14:30:00Z',
                'meta' => ['seo' => ['noindex' => false]],
                'tags' => ['php', 'cms'],
                'flags' => [true, false],
            ],
            fieldErrors: [
                'title' => ['Too short.'],
            ],
            isRawSubmission: false,
        );

        self::assertSame('My Post', $stored[0]['value']);
        self::assertSame(['Too short.'], $stored[0]['errors']);
        self::assertSame('42', $stored[2]['value']);
        self::assertSame('4.5', $stored[3]['value']);
        self::assertFalse($stored[4]['checked']);
        self::assertSame('0', $stored[4]['value']);
        self::assertSame('2026-11-24T14:30:00', $stored[5]['value']);
        self::assertStringContainsString('"noindex": false', $stored[6]['value']);
        self::assertSame(['php', 'cms'], $stored[7]['values']);
        self::assertSame(['1', '0'], $stored[8]['values']);
    }

    public function testPreservesRawSubmissionValuesWithoutOverwritingWithDefaults(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true, defaultValue: 'Default Title'),
            new FormFieldDescriptor('featured', 'Featured', 'boolean', 'checkbox', defaultValue: true),
            new FormFieldDescriptor('published_at', 'Published At', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
        ];

        $raw = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'title' => '',
                'featured' => '0',
                'published_at' => '2026-11-24T14:30:00Z',
                'meta' => '{broken json',
                'tags' => [],
            ],
            fieldErrors: [],
            isRawSubmission: true,
        );

        self::assertSame('', $raw[0]['value']);
        self::assertFalse($raw[1]['checked']);
        // Raw submission preserves exact string instead of reformatting datetime
        self::assertSame('2026-11-24T14:30:00Z', $raw[2]['value']);
        self::assertSame('{broken json', $raw[3]['value']);
        self::assertSame([''], $raw[4]['values']);
    }

    public function testMapsValidationExceptionPointersToFieldAndFormErrors(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
        ];

        $exception = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('/slug', 'Invalid slug format.'),
            new ValidationError('/fields/slug', 'Pattern mismatch.'),
            new ValidationError('/tags/1', 'Tag cannot be empty.'),
            new ValidationError('/state', 'Invalid workflow state.'),
            new ValidationError('', 'General failure.'),
        ]));

        $mapped = $builder->mapValidationException($exception, $descriptors);

        self::assertSame(
            [
                'slug' => ['Invalid slug format.', 'Pattern mismatch.'],
                'tags' => ['Tag cannot be empty.'],
            ],
            $mapped['field_errors'],
        );
        self::assertSame(
            [
                '/state: Invalid workflow state.',
                'General failure.',
            ],
            $mapped['form_errors'],
        );
    }

    public function testMapsStructuredEntityExceptionMessagesToPerFieldErrors(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text', required: true),
            new FormFieldDescriptor('author', 'Author', 'entity_reference', 'text'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
        ];

        // Multi-error JSON Schema message from DatabaseEntityRepository
        $schemaErr = new EntityException(
            'Entity fields validation failed for "content.article": /slug: Must match pattern "^[a-z0-9]+$".; /title: Required property "title" is missing.; /: Unexpected root error.',
        );
        $mappedSchema = $builder->mapEntityException($schemaErr, $descriptors);
        self::assertSame(
            [
                'slug' => ['Must match pattern "^[a-z0-9]+$".'],
                'title' => ['Required property "title" is missing.'],
            ],
            $mappedSchema['field_errors'],
        );
        self::assertSame(['/: Unexpected root error.'], $mappedSchema['form_errors']);

        // Single field validation error
        $singleFieldErr = new EntityException('Field "slug" validation failed: Must match pattern.');
        self::assertSame(
            ['slug' => ['Must match pattern.']],
            $builder->mapEntityException($singleFieldErr, $descriptors)['field_errors'],
        );

        // Multi-value indexed field error
        $indexedFieldErr = new EntityException('Field "tags[0]" validation failed: Too long.');
        self::assertSame(
            ['tags' => ['Too long.']],
            $builder->mapEntityException($indexedFieldErr, $descriptors)['field_errors'],
        );

        // Entity reference target error
        $refErr = new EntityException('Referenced entity "ent_missing" for field "author" does not exist.');
        self::assertSame(
            ['author' => ['Referenced entity "ent_missing" for field "author" does not exist.']],
            $builder->mapEntityException($refErr, $descriptors)['field_errors'],
        );

        // Unrecognized exception falls back to general form error
        $genericErr = new EntityException('Storage engine unavailable.');
        $mappedGeneric = $builder->mapEntityException($genericErr, $descriptors);
        self::assertSame([], $mappedGeneric['field_errors']);
        self::assertSame(['Storage engine unavailable.'], $mappedGeneric['form_errors']);
    }

    public function testBuildsDiffPreviewForCreateUpdateAndDelete(): void
    {
        $builder = new FormViewBuilder();

        $updateDiff = $builder->buildDiffPreview(
            'Update',
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'Old Title',
                    'subtitle' => 'Removed Sub',
                    'featured' => true,
                ],
            ],
            [
                'state' => 'published',
                'fields' => [
                    'title' => 'New Title',
                    'featured' => true,
                    'tags' => ['php'],
                ],
            ],
        );

        self::assertSame('Update', $updateDiff['action']);
        self::assertSame('draft', $updateDiff['state_before']);
        self::assertSame('published', $updateDiff['state_after']);
        self::assertNotNull($updateDiff['before_json']);
        self::assertNotNull($updateDiff['after_json']);

        $rowsByField = [];
        foreach ($updateDiff['rows'] as $row) {
            $rowsByField[$row['field']] = $row;
        }

        self::assertSame('changed', $rowsByField['title']['status']);
        self::assertSame('Old Title', $rowsByField['title']['before']);
        self::assertSame('New Title', $rowsByField['title']['after']);

        self::assertSame('removed', $rowsByField['subtitle']['status']);
        self::assertSame('—', $rowsByField['subtitle']['after']);

        self::assertSame('unchanged', $rowsByField['featured']['status']);
        self::assertSame('true', $rowsByField['featured']['before']);

        self::assertSame('added', $rowsByField['tags']['status']);
        self::assertSame('—', $rowsByField['tags']['before']);
        self::assertStringContainsString('php', $rowsByField['tags']['after']);

        $deleteDiff = $builder->buildDiffPreview('Delete', ['state' => 'draft', 'fields' => ['title' => 'Bye']], null);
        self::assertSame('draft', $deleteDiff['state_before']);
        self::assertNull($deleteDiff['state_after']);
        self::assertNull($deleteDiff['after_json']);
        self::assertSame('removed', $deleteDiff['rows'][0]['status']);
    }

    public function testFormatsDisplayValues(): void
    {
        self::assertSame('—', FormViewBuilder::formatDisplayValue(null));
        self::assertSame('true', FormViewBuilder::formatDisplayValue(true));
        self::assertSame('false', FormViewBuilder::formatDisplayValue(false));
        self::assertSame('42', FormViewBuilder::formatDisplayValue(42));
        self::assertSame('3.14', FormViewBuilder::formatDisplayValue(3.14));
        self::assertSame('hello', FormViewBuilder::formatDisplayValue('hello'));
        self::assertStringContainsString('"a": 1', FormViewBuilder::formatDisplayValue(['a' => 1]));
        self::assertSame('stdClass', FormViewBuilder::formatDisplayValue(new \stdClass()));
    }

    public function testHandlesAdditionalEdgeCasesInFormViewBuilder(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('flag', 'Flag', 'boolean', 'checkbox'),
            new FormFieldDescriptor('author', 'Author', 'entity_reference', 'text'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
        ];

        // Boolean truthy variants (int 1, string 'on', 'yes', 'true')
        foreach ([1, '1', 'true', 'on', 'yes'] as $truthy) {
            $views = $builder->buildFieldViews($descriptors, ['flag' => $truthy]);
            self::assertTrue($views[0]['checked']);
        }
        $falseViews = $builder->buildFieldViews($descriptors, ['flag' => 'no']);
        self::assertFalse($falseViews[0]['checked']);

        // Scalar passed to multi-value field wraps into single-item list
        $scalarMulti = $builder->buildFieldViews($descriptors, ['tags' => 'single-tag']);
        self::assertSame(['single-tag'], $scalarMulti[2]['values']);

        // Empty ValidationException falls back to exception message
        $emptyValidation = new ValidationException('Empty validation failure.');
        $mappedEmpty = $builder->mapValidationException($emptyValidation, $descriptors);
        self::assertSame([], $mappedEmpty['field_errors']);
        self::assertSame(['Empty validation failure.'], $mappedEmpty['form_errors']);

        // Entity reference & multi-value prefix messages
        $refPrefixErr = new EntityException('Entity reference field "author" expects a non-empty target entity ID.');
        self::assertSame(
            ['author' => ['Entity reference field "author" expects a non-empty target entity ID.']],
            $builder->mapEntityException($refPrefixErr, $descriptors)['field_errors'],
        );

        $multiPrefixErr = new EntityException('Multi-value field "tags" expects a list array, got string.');
        self::assertSame(
            ['tags' => ['Multi-value field "tags" expects a list array, got string.']],
            $builder->mapEntityException($multiPrefixErr, $descriptors)['field_errors'],
        );
    }
}
