<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Admin\Form\EntityReferenceOptions;
use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Admin\Form\FieldWidgetContext;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\FormViewBuilder;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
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
        self::assertCount(1, $deleteDiff['changed_rows']);
        self::assertSame([], $deleteDiff['unchanged_rows']);

        // Changed vs unchanged separation + human field label mapping
        $labeledDiff = $builder->buildDiffPreview(
            'Update',
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'Old Title',
                    'slug' => 'same-slug',
                    'body' => "Line 1\nLine 2",
                ],
            ],
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'New Title',
                    'slug' => 'same-slug',
                    'body' => "Line 1\nLine 2",
                    'summary' => 'Added summary',
                ],
            ],
            [
                'title' => 'Headline',
                'slug' => 'URL Slug',
                'body' => 'Body (Markdown)',
                'summary' => 'Summary',
            ],
        );

        self::assertCount(4, $labeledDiff['rows']);
        self::assertCount(2, $labeledDiff['changed_rows']);
        self::assertCount(2, $labeledDiff['unchanged_rows']);
        self::assertSame(['title', 'summary'], array_column($labeledDiff['changed_rows'], 'field'));
        self::assertSame(['Headline', 'Summary'], array_column($labeledDiff['changed_rows'], 'label'));
        self::assertSame(['slug', 'body'], array_column($labeledDiff['unchanged_rows'], 'field'));
        self::assertSame(['URL Slug', 'Body (Markdown)'], array_column($labeledDiff['unchanged_rows'], 'label'));

        $revisionDiff = $builder->buildRevisionFieldDiff(
            previousFields: [
                'title' => 'First Title',
                'slug' => 'unchanged-slug',
                'body' => "Line 1\nLine 2",
                'legacy' => 'Removed note',
            ],
            currentFields: [
                'title' => 'Updated Title',
                'slug' => 'unchanged-slug',
                'body' => "Line 1\nLine 2\nLine 3",
                'summary' => 'New summary',
            ],
            fieldLabels: [
                'title' => 'Headline',
                'summary' => 'Summary',
                'body' => 'Body (Markdown)',
                'legacy' => 'Legacy Note',
            ],
        );

        self::assertSame(['title', 'summary', 'body', 'legacy'], array_column($revisionDiff, 'field'));
        self::assertSame(['Headline', 'Summary', 'Body (Markdown)', 'Legacy Note'], array_column($revisionDiff, 'label'));
        self::assertSame(['changed', 'added', 'changed', 'removed'], array_column($revisionDiff, 'status'));
        self::assertSame("Line 1\nLine 2", $revisionDiff[2]['before']);
        self::assertSame("Line 1\nLine 2\nLine 3", $revisionDiff[2]['after']);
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

    public function testFormatsCustomWidgetsAndUnregisteredCustomFieldFallbacks(): void
    {
        $highPriorityMoneyWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'money';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@billing/widgets/money.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                if (is_array($value)) {
                    $amount = is_int($value['amount'] ?? null) ? $value['amount'] : 0;
                    $currency = is_string($value['currency'] ?? null) ? $value['currency'] : 'USD';

                    return sprintf('%s %.2f', $currency, $amount / 100);
                }

                return '';
            }
        };

        $lowPriorityMoneyWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'money';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return 'LOW_PRIORITY';
            }
        };

        $customToggleWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'custom_toggle';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'checkbox';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::value(true);
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return $value === 'enabled' ? '1' : '0';
            }
        };

        $builder = new FormViewBuilder([$highPriorityMoneyWidget, $lowPriorityMoneyWidget, $customToggleWidget]);
        $descriptors = [
            new FormFieldDescriptor('price', 'Price', 'money', 'text', widgetTemplate: '@billing/widgets/money.html.twig', schemaType: 'object'),
            new FormFieldDescriptor('prices', 'Prices', 'money', 'text', multiple: true, cardinality: -1, widgetTemplate: '@billing/widgets/money.html.twig', schemaType: 'object'),
            new FormFieldDescriptor('location', 'Location', 'geopoint', 'json', schemaType: 'object'),
            new FormFieldDescriptor('consent', 'Consent', 'consent_flag', 'checkbox', schemaType: 'boolean'),
            new FormFieldDescriptor('consents', 'Consents', 'consent_flag', 'checkbox', multiple: true, cardinality: -1, schemaType: 'boolean'),
            new FormFieldDescriptor('toggle', 'Toggle', 'custom_toggle', 'checkbox', schemaType: 'string'),
        ];

        $stored = $builder->buildFieldViews($descriptors, [
            'price' => ['amount' => 1999, 'currency' => 'EUR'],
            'prices' => [['amount' => 500, 'currency' => 'USD']],
            'location' => ['lat' => 55.6761, 'lng' => 12.5683],
            'consent' => true,
            'consents' => [true, false],
            'toggle' => 'enabled',
        ]);

        self::assertSame('@billing/widgets/money.html.twig', $stored[0]['widget_template']);
        self::assertSame('object', $stored[0]['schema_type']);
        self::assertSame('EUR 19.99', $stored[0]['value']);
        self::assertSame(['USD 5.00'], $stored[1]['values']);

        self::assertNull($stored[2]['widget_template']);
        self::assertSame('object', $stored[2]['schema_type']);
        self::assertStringContainsString('"lat": 55.6761', $stored[2]['value']);

        self::assertTrue($stored[3]['checked']);
        self::assertSame('1', $stored[3]['value']);
        self::assertSame(['1', '0'], $stored[4]['values']);

        self::assertTrue($stored[5]['checked']);
        self::assertSame('1', $stored[5]['value']);

        // Raw submission preserves invalid strings verbatim for both custom widget and unregistered JSON fallback
        $raw = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'price' => 'not-valid-money',
                'location' => '{broken json',
                'consent' => '0',
                'toggle' => 'disabled',
            ],
            isRawSubmission: true,
        );

        self::assertSame('not-valid-money', $raw[0]['value']);
        self::assertSame('{broken json', $raw[2]['value']);
        self::assertFalse($raw[3]['checked']);
        self::assertFalse($raw[5]['checked']);

        // Raw submission with non-string array still delegates to widget formatter
        $rawStructured = $builder->buildFieldViews(
            descriptors: [$descriptors[0]],
            values: ['price' => ['amount' => 2500, 'currency' => 'DKK']],
            isRawSubmission: true,
        );
        self::assertSame('DKK 25.00', $rawStructured[0]['value']);
    }

    public function testBuildsEntityReferenceViewMetadataAndPreservesMissingCurrentValuesInSelectMode(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor(
                name: 'category',
                label: 'Category',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
            new FormFieldDescriptor(
                name: 'related_categories',
                label: 'Related Categories',
                fieldType: 'entity_reference',
                inputType: 'text',
                multiple: true,
                cardinality: -1,
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
            new FormFieldDescriptor(
                name: 'large_ref',
                label: 'Large Ref',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'content',
                targetBundles: ['article'],
            ),
            new FormFieldDescriptor(
                name: 'restricted_ref',
                label: 'Restricted Ref',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'taxonomy',
                targetBundles: ['secret'],
            ),
        ];

        $referenceOptions = [
            'category' => EntityReferenceOptions::select([
                ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
            ]),
            'related_categories' => EntityReferenceOptions::select([
                ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
            ]),
            'large_ref' => EntityReferenceOptions::datalist(
                options: [
                    ['value' => 'ent_art_1', 'label' => 'Article 1 (ent_art_1)'],
                ],
                helpText: 'Showing 1 of 105 content (article) targets.',
            ),
            'restricted_ref' => EntityReferenceOptions::text('Read permission required.'),
        ];

        // 1. Existing values outside loaded select options are preserved without duplicates
        $views = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'category' => 'ent_cat_legacy',
                'related_categories' => ['ent_cat_1', 'ent_cat_missing', 'ent_cat_missing', '   '],
                'large_ref' => 'ent_art_105',
                'restricted_ref' => 'ent_secret_1',
            ],
            referenceOptions: $referenceOptions,
        );

        self::assertSame('taxonomy', $views[0]['target_entity_type']);
        self::assertSame(['category'], $views[0]['target_bundles']);
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $views[0]['reference_mode']);
        self::assertNull($views[0]['reference_help']);
        self::assertSame([
            ['value' => 'ent_cat_legacy', 'label' => 'ent_cat_legacy (current value)'],
            ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
        ], $views[0]['reference_options']);

        self::assertSame(EntityReferenceOptions::MODE_SELECT, $views[1]['reference_mode']);
        self::assertSame([
            ['value' => 'ent_cat_missing', 'label' => 'ent_cat_missing (current value)'],
            ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
        ], $views[1]['reference_options']);

        // Datalist mode does NOT inject "(current value)" options; input value preserves ID directly
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $views[2]['reference_mode']);
        self::assertSame('ent_art_105', $views[2]['value']);
        self::assertSame('Showing 1 of 105 content (article) targets.', $views[2]['reference_help']);
        self::assertSame([
            ['value' => 'ent_art_1', 'label' => 'Article 1 (ent_art_1)'],
        ], $views[2]['reference_options']);

        // Text RBAC fallback mode
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $views[3]['reference_mode']);
        self::assertSame([], $views[3]['reference_options']);
        self::assertSame('Read permission required.', $views[3]['reference_help']);

        // 2. Known/blank current values do NOT add extra options in select mode
        $cleanViews = $builder->buildFieldViews(
            descriptors: [$descriptors[0]],
            values: ['category' => '   '],
            isRawSubmission: true,
            referenceOptions: $referenceOptions,
        );
        self::assertSame([
            ['value' => 'ent_cat_1', 'label' => 'Dog Breeds (ent_cat_1)'],
        ], $cleanViews[0]['reference_options']);

        // 3. Default behavior when referenceOptions omitted falls back to text mode
        $defaultViews = $builder->buildFieldViews([$descriptors[0]]);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $defaultViews[0]['reference_mode']);
        self::assertSame([], $defaultViews[0]['reference_options']);
        self::assertNull($defaultViews[0]['reference_help']);
    }

    public function testResolvesContextAwareWidgetsConsistentlyForFormatForFormAndLegacyFallback(): void
    {
        $mediaPickerWidget = new class implements ContextAwareFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return $context->fieldType === 'entity_reference'
                    && $context->targetEntityType === 'media';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@media/widgets/media_picker.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? 'media-formatted:' . $value : '';
            }
        };

        $legacyRefWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'entity_reference';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? 'legacy-ref:' . $value : '';
            }
        };

        $descriptors = [
            new FormFieldDescriptor(
                name: 'hero_image',
                label: 'Hero Image',
                fieldType: 'entity_reference',
                inputType: 'text',
                widgetTemplate: '@media/widgets/media_picker.html.twig',
                targetEntityType: 'media',
                targetBundles: ['image'],
            ),
            new FormFieldDescriptor(
                name: 'gallery',
                label: 'Gallery',
                fieldType: 'entity_reference',
                inputType: 'text',
                multiple: true,
                cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
                widgetTemplate: '@media/widgets/media_picker.html.twig',
                targetEntityType: 'media',
                targetBundles: ['image', 'document'],
            ),
            new FormFieldDescriptor(
                name: 'category',
                label: 'Category',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
        ];

        // 1. Context-aware widget formats matching media references (single + multi) and leaves taxonomy untouched
        $mediaOnlyBuilder = new FormViewBuilder([$mediaPickerWidget]);
        $views = $mediaOnlyBuilder->buildFieldViews($descriptors, [
            'hero_image' => 'ent_med_1',
            'gallery' => ['ent_med_2', 'ent_med_3'],
            'category' => 'ent_cat_1',
        ]);

        self::assertSame('media-formatted:ent_med_1', $views[0]['value']);
        self::assertSame(['media-formatted:ent_med_2', 'media-formatted:ent_med_3'], $views[1]['values']);
        self::assertSame('ent_cat_1', $views[2]['value']);

        // 2. When a legacy type-only entity_reference widget is registered BEFORE the context-aware widget,
        //    the context-aware widget still handles media and the legacy widget formats non-media references
        $combinedBuilder = new FormViewBuilder([$legacyRefWidget, $mediaPickerWidget]);
        $combinedViews = $combinedBuilder->buildFieldViews($descriptors, [
            'hero_image' => 'ent_med_1',
            'gallery' => ['ent_med_2'],
            'category' => 'ent_cat_1',
        ]);

        self::assertSame('media-formatted:ent_med_1', $combinedViews[0]['value']);
        self::assertSame(['media-formatted:ent_med_2'], $combinedViews[1]['values']);
        self::assertSame('legacy-ref:ent_cat_1', $combinedViews[2]['value']);
    }

    public function testPropagatesTextFormatAndResolvesAutoSlugSourceBinding(): void
    {
        $builder = new FormViewBuilder();

        $articleDescriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text', required: true),
            new FormFieldDescriptor('body', 'Body', 'text', 'textarea', textFormat: 'markdown'),
            new FormFieldDescriptor('summary', 'Summary', 'text', 'textarea', textFormat: 'plain'),
            new FormFieldDescriptor('notes', 'Notes', 'text', 'textarea'),
            new FormFieldDescriptor('extra_slugs', 'Extra Slugs', 'slug', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('widget_slug', 'Widget Slug', 'slug', 'text', widgetTemplate: '@custom/slug.html.twig'),
        ];

        // 1. Create mode: auto-slug binds to field_title even when slug has raw value (422 re-render),
        //    multi-value and custom-widget slug fields do not bind, and text_format is propagated.
        $createViews = $builder->buildFieldViews(
            descriptors: $articleDescriptors,
            values: ['slug' => 'INVALID SLUG'],
            isRawSubmission: true,
            autoSlug: true,
        );
        self::assertNull($createViews[0]['slug_source_id']);
        self::assertSame('field_title', $createViews[1]['slug_source_id']);
        self::assertSame('markdown', $createViews[2]['text_format']);
        self::assertSame('plain', $createViews[3]['text_format']);
        self::assertNull($createViews[4]['text_format']);
        self::assertNull($createViews[5]['slug_source_id']);
        self::assertNull($createViews[6]['slug_source_id']);

        // 2. Edit mode with populated slug: MUST NOT attach auto-slug source binding
        $editPopulated = $builder->buildFieldViews(
            descriptors: $articleDescriptors,
            values: ['title' => 'Existing Title', 'slug' => 'existing-slug'],
            autoSlug: false,
        );
        self::assertNull($editPopulated[1]['slug_source_id']);

        // 3. Edit mode when slug starts empty: binds to field_title
        $editEmptySlug = $builder->buildFieldViews(
            descriptors: $articleDescriptors,
            values: ['title' => 'Existing Title', 'slug' => ''],
            autoSlug: false,
        );
        self::assertSame('field_title', $editEmptySlug[1]['slug_source_id']);

        // 4. Label template token takes precedence over fallback fields and skips metadata/ineligible fields
        $templatedDescriptors = [
            new FormFieldDescriptor('author', 'Author', 'entity_reference', 'text', targetEntityType: 'content'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('headline', 'Headline', 'string', 'text'),
            new FormFieldDescriptor('name', 'Name', 'string', 'text'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
        ];

        $templatedViews = $builder->buildFieldViews(
            descriptors: $templatedDescriptors,
            labelTemplate: '{id} {author} {tags} {headline}',
            autoSlug: true,
        );
        self::assertSame('field_headline', $templatedViews[4]['slug_source_id']);

        // 5. Fallback to `name` when `title` is absent and template has no matching eligible token
        $fallbackNameViews = $builder->buildFieldViews(
            descriptors: $templatedDescriptors,
            labelTemplate: '{id}',
            autoSlug: true,
        );
        self::assertSame('field_name', $fallbackNameViews[4]['slug_source_id']);

        // 6. Returns null when no eligible source field exists (e.g. only integer/textarea/slug fields)
        $noSourceDescriptors = [
            new FormFieldDescriptor('count', 'Count', 'integer', 'number'),
            new FormFieldDescriptor('body', 'Body', 'text', 'textarea'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
        ];
        $noSourceViews = $builder->buildFieldViews($noSourceDescriptors, autoSlug: true);
        self::assertNull($noSourceViews[2]['slug_source_id']);
    }

    public function testFormatsUrlEmailAndColorViewsIncludingOptionalColorStatesLengthBoundsAndCustomWidgets(): void
    {
        $descriptors = [
            new FormFieldDescriptor('website', 'Website', 'url', 'url', required: true, minLength: 10, maxLength: 200),
            new FormFieldDescriptor('contact_email', 'Contact Email', 'email', 'email', required: false, minLength: 5, maxLength: 120),
            new FormFieldDescriptor('brand_color', 'Brand Color', 'color', 'color', required: true, defaultValue: '#2563EB'),
            new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false),
            new FormFieldDescriptor('palette', 'Palette', 'color', 'color', required: false, multiple: true, cardinality: -1),
        ];

        $builder = new FormViewBuilder();

        // 1. Defaults on create form: optional color is disabled with empty value; required color default is lowercase
        $defaults = $builder->buildFieldViews($descriptors);
        self::assertSame(10, $defaults[0]['min_length']);
        self::assertSame(200, $defaults[0]['max_length']);
        self::assertFalse($defaults[0]['has_custom_widget']);
        self::assertSame(5, $defaults[1]['min_length']);
        self::assertSame(120, $defaults[1]['max_length']);
        self::assertSame('#2563eb', $defaults[2]['value']);
        self::assertTrue($defaults[2]['color_enabled']);
        self::assertSame('', $defaults[3]['value']);
        self::assertFalse($defaults[3]['color_enabled']);
        self::assertSame([''], $defaults[4]['values']);

        // 2. Stored values: uppercase hex values normalize to lowercase for HTML5 <input type="color">
        $stored = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'website' => 'https://example.com',
                'contact_email' => 'team@example.com',
                'brand_color' => '#AABBCC',
                'accent_color' => '#112233',
                'palette' => ['#FF00AA', '#00BB11'],
            ],
            isRawSubmission: false,
        );
        self::assertSame('https://example.com', $stored[0]['value']);
        self::assertSame('team@example.com', $stored[1]['value']);
        self::assertSame('#aabbcc', $stored[2]['value']);
        self::assertTrue($stored[2]['color_enabled']);
        self::assertSame('#112233', $stored[3]['value']);
        self::assertTrue($stored[3]['color_enabled']);
        self::assertSame(['#ff00aa', '#00bb11'], $stored[4]['values']);

        // 3. Raw submissions: disabled optional color stays unset (never #000000), enabled preserves raw value
        $rawDisabled = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'brand_color' => '#AABBCC',
                'accent_color' => ['enabled' => '0', 'value' => '#000000'],
                'palette' => ['#AABBCC', 'bad-hex'],
            ],
            isRawSubmission: true,
        );
        self::assertSame('#AABBCC', $rawDisabled[2]['value']);
        self::assertTrue($rawDisabled[2]['color_enabled']);
        self::assertSame('', $rawDisabled[3]['value']);
        self::assertFalse($rawDisabled[3]['color_enabled']);
        self::assertSame(['#AABBCC', 'bad-hex'], $rawDisabled[4]['values']);

        $rawEnabledBad = $builder->buildFieldViews(
            descriptors: [new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false)],
            values: ['accent_color' => ['enabled' => '1', 'value' => 'not-a-hex']],
            isRawSubmission: true,
        );
        self::assertSame('not-a-hex', $rawEnabledBad[0]['value']);
        self::assertTrue($rawEnabledBad[0]['color_enabled']);

        $rawEnabledEmpty = $builder->buildFieldViews(
            descriptors: [new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false)],
            values: ['accent_color' => ['enabled' => '1', 'value' => '   ']],
            isRawSubmission: true,
        );
        self::assertSame('', $rawEnabledEmpty[0]['value']);
        self::assertFalse($rawEnabledEmpty[0]['color_enabled']);

        $rawMissingEnabled = $builder->buildFieldViews(
            descriptors: [new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false)],
            values: ['accent_color' => ['value' => '#000000']],
            isRawSubmission: true,
        );
        self::assertSame('', $rawMissingEnabled[0]['value']);
        self::assertFalse($rawMissingEnabled[0]['color_enabled']);

        // 4. Custom widget overrides color formatting and marks has_custom_widget = true
        $customColorWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'color';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'color';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? strtoupper($value) : '';
            }
        };

        $customBuilder = new FormViewBuilder([$customColorWidget]);
        $customViews = $customBuilder->buildFieldViews(
            descriptors: [new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false)],
            values: ['accent_color' => '#1a2b3c'],
        );
        self::assertTrue($customViews[0]['has_custom_widget']);
        self::assertSame('#1A2B3C', $customViews[0]['value']);
        self::assertFalse($customViews[0]['color_enabled']);
    }
}
