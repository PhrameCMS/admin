<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Admin\Form\FieldWidgetContext;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\SchemaFormMapper;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\BooleanFieldType;
use PhrameCms\Entity\Field\Type\ColorFieldType;
use PhrameCms\Entity\Field\Type\DateTimeFieldType;
use PhrameCms\Entity\Field\Type\EntityReferenceFieldType;
use PhrameCms\Entity\Field\Type\FloatFieldType;
use PhrameCms\Entity\Field\Type\IntegerFieldType;
use PhrameCms\Entity\Field\Type\JsonFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;

final class SchemaFormMapperTest extends TestCase
{
    public function testMapsAllNineBuiltInFieldTypesWithMetadataAndSchemaOnlyInference(): void
    {
        [$schema, $instances, $storages] = $this->compileFullArticleBundle();
        $mapper = new SchemaFormMapper();

        $withMetadata = $mapper->mapFields($schema, $instances, $storages);
        $fromSchemaOnly = $mapper->mapFields($schema);

        foreach ([$withMetadata, $fromSchemaOnly] as $descriptors) {
            self::assertCount(11, $descriptors);

            $byName = [];
            foreach ($descriptors as $descriptor) {
                $byName[$descriptor->name] = $descriptor;
            }

            // 1. string (with enum)
            self::assertSame('string', $byName['title']->fieldType);
            self::assertSame('text', $byName['title']->inputType);
            self::assertTrue($byName['title']->required);
            self::assertFalse($byName['title']->multiple);
            self::assertSame(1, $byName['title']->cardinality);
            self::assertSame('Title', $byName['title']->label);
            self::assertSame('Headline shown on cards.', $byName['title']->description);
            self::assertSame('Untitled', $byName['title']->defaultValue);

            self::assertSame('string', $byName['category']->fieldType);
            self::assertSame('text', $byName['category']->inputType);
            self::assertSame(['news', 'tutorial', 'release'], $byName['category']->enumOptions);

            // 2. text
            self::assertSame('text', $byName['body']->fieldType);
            self::assertSame('textarea', $byName['body']->inputType);
            self::assertFalse($byName['body']->required);
            self::assertSame('markdown', $byName['body']->textFormat);

            // 3. integer (with min/max)
            self::assertSame('integer', $byName['reading_minutes']->fieldType);
            self::assertSame('number', $byName['reading_minutes']->inputType);
            self::assertSame(1, $byName['reading_minutes']->min);
            self::assertSame(120, $byName['reading_minutes']->max);

            // 4. float (with min/max)
            self::assertSame('float', $byName['rating']->fieldType);
            self::assertSame('number', $byName['rating']->inputType);
            self::assertSame(0.5, $byName['rating']->min);
            self::assertSame(5.0, $byName['rating']->max);

            // 5. boolean
            self::assertSame('boolean', $byName['featured']->fieldType);
            self::assertSame('checkbox', $byName['featured']->inputType);

            // 6. datetime
            self::assertSame('datetime', $byName['published_at']->fieldType);
            self::assertSame('datetime-local', $byName['published_at']->inputType);
            self::assertSame(DateTimeFieldType::JSON_SCHEMA_PATTERN, $byName['published_at']->pattern);

            // 7. json
            self::assertSame('json', $byName['metadata']->fieldType);
            self::assertSame('json', $byName['metadata']->inputType);

            // 8. slug
            self::assertSame('slug', $byName['slug']->fieldType);
            self::assertSame('text', $byName['slug']->inputType);
            self::assertTrue($byName['slug']->required);
            self::assertSame(SlugFieldType::JSON_SCHEMA_PATTERN, $byName['slug']->pattern);

            // 9. entity_reference (bounded multi-value cardinality 3)
            self::assertSame('entity_reference', $byName['authors']->fieldType);
            self::assertSame('text', $byName['authors']->inputType);
            self::assertTrue($byName['authors']->multiple);
            self::assertSame(3, $byName['authors']->cardinality);
            self::assertSame('node', $byName['authors']->targetEntityType);
            self::assertSame([], $byName['authors']->targetBundles);

            // 10. unlimited multi-value string (cardinality -1)
            self::assertSame('string', $byName['tags']->fieldType);
            self::assertSame('text', $byName['tags']->inputType);
            self::assertTrue($byName['tags']->multiple);
            self::assertSame(FieldStorageDefinition::UNLIMITED_CARDINALITY, $byName['tags']->cardinality);
        }
    }

    public function testSchemaOnlyInferenceHandlesPlainTextWithoutFormatAndLongText(): void
    {
        $mapper = new SchemaFormMapper();

        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'summary_notes' => ['type' => 'string'],
                'max_255_string' => ['type' => 'string', 'maxLength' => 255],
                'long_notes' => ['type' => 'string', 'maxLength' => 256],
                'short_code' => ['type' => 'string', 'maxLength' => 32, 'pattern' => '^[A-Z]+$'],
                'custom_json_obj' => ['type' => 'object'],
            ],
        ]);

        self::assertCount(5, $descriptors);
        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('Summary Notes', $byName['summary_notes']->label);
        self::assertSame('text', $byName['summary_notes']->fieldType);
        self::assertSame('textarea', $byName['summary_notes']->inputType);

        self::assertSame('string', $byName['max_255_string']->fieldType);
        self::assertSame('text', $byName['max_255_string']->inputType);

        self::assertSame('text', $byName['long_notes']->fieldType);
        self::assertSame('textarea', $byName['long_notes']->inputType);

        self::assertSame('string', $byName['short_code']->fieldType);
        self::assertSame('text', $byName['short_code']->inputType);
        self::assertSame('^[A-Z]+$', $byName['short_code']->pattern);

        self::assertSame('json', $byName['custom_json_obj']->fieldType);
        self::assertSame('json', $byName['custom_json_obj']->inputType);
    }

    public function testMapFieldsOrdersByWeightAndFallsBackToConstraintsAndStorageSettings(): void
    {
        $mapper = new SchemaFormMapper();

        $instances = [
            new FieldInstanceDefinition(
                entityType: 'node',
                bundle: 'article',
                fieldName: 'second_in_schema',
                label: 'First By Weight',
                description: 'Instance description',
                required: true,
                defaultValue: 'alpha',
                constraints: ['enum' => ['alpha', 'beta']],
                weight: -5,
            ),
            new FieldInstanceDefinition(
                entityType: 'node',
                bundle: 'article',
                fieldName: 'first_in_schema',
                label: '',
                weight: 0,
            ),
        ];

        $storages = [
            new FieldStorageDefinition('node', 'second_in_schema', 'string', 1),
            new FieldStorageDefinition('node', 'first_in_schema', 'integer', 1, ['minimum' => 0, 'maximum' => 10]),
        ];

        $descriptors = $mapper->mapFields(
            bundleSchema: [
                'type' => 'object',
                'properties' => [
                    'first_in_schema' => ['type' => 'integer', 'title' => 'Schema Title'],
                    'second_in_schema' => ['type' => 'string'],
                ],
            ],
            instances: $instances,
            storages: $storages,
        );

        self::assertSame(['second_in_schema', 'first_in_schema'], array_map(
            static fn(FormFieldDescriptor $d): string => $d->name,
            $descriptors,
        ));
        self::assertSame('First By Weight', $descriptors[0]->label);
        self::assertSame(-5, $descriptors[0]->weight);
        self::assertSame('Instance description', $descriptors[0]->description);
        self::assertTrue($descriptors[0]->required);
        self::assertSame(['alpha', 'beta'], $descriptors[0]->enumOptions);
        self::assertSame('alpha', $descriptors[0]->defaultValue);

        self::assertSame('Schema Title', $descriptors[1]->label);
        self::assertSame(0, $descriptors[1]->weight);
        self::assertSame(0, $descriptors[1]->min);
        self::assertSame(10, $descriptors[1]->max);
    }

    public function testOrdersFieldsByXPhramWeightWithAlphabeticalTieBreakerAndFallback(): void
    {
        $mapper = new SchemaFormMapper();

        // 1. Explicit x-phrame-weight values in scrambled key order -> sorted by (weight ASC, name ASC)
        $weighted = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'body' => ['type' => 'string', 'x-phrame-weight' => 10],
                'tags' => ['type' => 'string', 'x-phrame-weight' => 0],
                'title' => ['type' => 'string', 'maxLength' => 255, 'x-phrame-weight' => -10],
                'summary' => ['type' => 'string', 'x-phrame-weight' => 0],
            ],
        ]);

        self::assertSame(['title', 'summary', 'tags', 'body'], array_map(
            static fn(FormFieldDescriptor $d): string => $d->name,
            $weighted,
        ));
        self::assertSame([-10, 0, 0, 10], array_map(
            static fn(FormFieldDescriptor $d): int => $d->weight,
            $weighted,
        ));

        // 2. Schemas without x-phrame-weight (or non-int x-phrame-weight) default to 0 + alphabetical tie-breaker
        $unweighted = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'zeta' => ['type' => 'string', 'maxLength' => 100],
                'alpha' => ['type' => 'string', 'maxLength' => 100, 'x-phrame-weight' => '5'],
                'beta' => ['type' => 'string', 'maxLength' => 100],
            ],
        ]);

        self::assertSame(['alpha', 'beta', 'zeta'], array_map(
            static fn(FormFieldDescriptor $d): string => $d->name,
            $unweighted,
        ));
        self::assertSame([0, 0, 0], array_map(
            static fn(FormFieldDescriptor $d): int => $d->weight,
            $unweighted,
        ));

        // 3. Schema x-phrame-weight takes precedence over FieldInstanceDefinition::$weight when both exist
        $overrideDescriptors = $mapper->mapFields(
            bundleSchema: [
                'type' => 'object',
                'properties' => [
                    'body' => ['type' => 'string', 'x-phrame-weight' => -20],
                    'title' => ['type' => 'string', 'maxLength' => 255, 'x-phrame-weight' => 5],
                ],
            ],
            instances: [
                new FieldInstanceDefinition('content', 'article', 'body', 'Body', weight: 50),
                new FieldInstanceDefinition('content', 'article', 'title', 'Title', weight: -50),
            ],
        );

        self::assertSame(['body', 'title'], array_map(
            static fn(FormFieldDescriptor $d): string => $d->name,
            $overrideDescriptors,
        ));
        self::assertSame([-20, 5], array_map(
            static fn(FormFieldDescriptor $d): int => $d->weight,
            $overrideDescriptors,
        ));
    }

    public function testMapsEntityReferenceTargetsFromSchemaConstraintsAndStorageSettings(): void
    {
        $mapper = new SchemaFormMapper();

        $storages = [
            new FieldStorageDefinition('content', 'schema_ref', 'entity_reference', 1),
            new FieldStorageDefinition('content', 'instance_ref', 'entity_reference', 1, [
                'target_entity_type' => 'content',
                'target_bundles' => ['author'],
            ]),
            new FieldStorageDefinition('content', 'storage_ref', 'entity_reference', -1, [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => [' category ', 'tag', 'category', '', 123],
            ]),
            new FieldStorageDefinition('content', 'unrestricted_ref', 'entity_reference', 1, [
                'target_entity_type' => 'media',
            ]),
            new FieldStorageDefinition('content', 'blank_target', 'entity_reference', 1, [
                'target_entity_type' => '   ',
            ]),
        ];

        $instances = [
            new FieldInstanceDefinition('content', 'article', 'schema_ref', 'Schema Ref'),
            new FieldInstanceDefinition('content', 'article', 'instance_ref', 'Instance Ref', constraints: [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ]),
            new FieldInstanceDefinition('content', 'article', 'storage_ref', 'Storage Ref'),
            new FieldInstanceDefinition('content', 'article', 'unrestricted_ref', 'Unrestricted Ref'),
            new FieldInstanceDefinition('content', 'article', 'blank_target', 'Blank Target'),
        ];

        $schema = [
            'type' => 'object',
            'properties' => [
                'schema_ref' => [
                    'type' => 'string',
                    'x-target-entity-type' => ' taxonomy ',
                    'x-target-bundles' => ['category', 'tag', 'category'],
                ],
                'instance_ref' => ['type' => 'string'],
                'storage_ref' => ['type' => 'array', 'items' => ['type' => 'string']],
                'unrestricted_ref' => ['type' => 'string'],
                'blank_target' => ['type' => 'string'],
            ],
        ];

        $descriptors = $mapper->mapFields($schema, $instances, $storages);
        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('taxonomy', $byName['schema_ref']->targetEntityType);
        self::assertSame(['category', 'tag'], $byName['schema_ref']->targetBundles);

        self::assertSame('taxonomy', $byName['instance_ref']->targetEntityType);
        self::assertSame(['category'], $byName['instance_ref']->targetBundles);

        self::assertSame('taxonomy', $byName['storage_ref']->targetEntityType);
        self::assertSame(['category', 'tag'], $byName['storage_ref']->targetBundles);

        self::assertSame('media', $byName['unrestricted_ref']->targetEntityType);
        self::assertSame([], $byName['unrestricted_ref']->targetBundles);

        self::assertNull($byName['blank_target']->targetEntityType);
        self::assertSame([], $byName['blank_target']->targetBundles);
    }

    public function testCoercesAllNineFieldTypesIntoJsonSchemaCompliantPayload(): void
    {
        [$schema, $instances, $storages] = $this->compileFullArticleBundle();
        $mapper = new SchemaFormMapper();
        $descriptors = $mapper->mapFields($schema, $instances, $storages);

        $payload = $mapper->coerceSubmission($descriptors, [
            'title' => '  Hello PhrameCMS  ',
            'slug' => '  hello-phramecms  ',
            'category' => 'tutorial',
            'body' => "# Intro\n\nBody text",
            'reading_minutes' => '42',
            'rating' => '4.5',
            'featured' => 'on',
            'published_at' => '2026-11-24T14:30',
            'metadata' => '{"seo":{"noindex":false},"keywords":["cms","php"]}',
            'authors' => ['ent_author_1', '', '  ent_author_2  '],
            'tags' => ['php', '  ', 'cms'],
        ]);

        self::assertSame('  Hello PhrameCMS  ', $payload['title']);
        self::assertSame('hello-phramecms', $payload['slug']);
        self::assertSame('tutorial', $payload['category']);
        self::assertSame("# Intro\n\nBody text", $payload['body']);
        self::assertSame(42, $payload['reading_minutes']);
        self::assertSame(4.5, $payload['rating']);
        self::assertTrue($payload['featured']);
        self::assertSame('2026-11-24T14:30:00Z', $payload['published_at']);
        self::assertSame(['seo' => ['noindex' => false], 'keywords' => ['cms', 'php']], $payload['metadata']);
        self::assertSame(['ent_author_1', 'ent_author_2'], $payload['authors']);
        self::assertSame(['php', 'cms'], $payload['tags']);

        $validationResult = (new JsonSchemaValidator())->validate($payload, $schema);
        self::assertTrue($validationResult->isValid(), json_encode($validationResult->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testCoercesBooleanVariantsAndUncheckedCheckboxes(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('flag', 'Flag', 'boolean', 'checkbox'),
        ];

        foreach (['1', 'true', 'TRUE', 'on', 'yes', true, 1] as $truthy) {
            self::assertSame(['flag' => true], $mapper->coerceSubmission($descriptors, ['flag' => $truthy]));
        }

        foreach (['0', 'false', 'FALSE', 'off', 'no', '', false, 0, null] as $falsy) {
            self::assertSame(['flag' => false], $mapper->coerceSubmission($descriptors, ['flag' => $falsy]));
        }

        // Unchecked HTML checkbox is absent from $_POST.
        self::assertSame(['flag' => false], $mapper->coerceSubmission($descriptors, []));
    }

    public function testCoercesNumericAndDatetimeAndMultiValueEdgeCases(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('neg_int', 'Neg Int', 'integer', 'number'),
            new FormFieldDescriptor('pos_int', 'Pos Int', 'integer', 'number'),
            new FormFieldDescriptor('zero_int', 'Zero', 'integer', 'number'),
            new FormFieldDescriptor('sci_float', 'Sci Float', 'float', 'number'),
            new FormFieldDescriptor('dot_float', 'Dot Float', 'float', 'number'),
            new FormFieldDescriptor('dt_seconds', 'DT Seconds', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('dt_tz', 'DT TZ', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('scores', 'Scores', 'integer', 'number', multiple: true, cardinality: -1),
            new FormFieldDescriptor('lines', 'Lines', 'string', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('blocks', 'Blocks', 'json', 'json', multiple: true, cardinality: -1),
            new FormFieldDescriptor('single_block', 'Single Block', 'json', 'json', multiple: true, cardinality: -1),
        ];

        $payload = $mapper->coerceSubmission($descriptors, [
            'neg_int' => '-7',
            'pos_int' => '+15',
            'zero_int' => '0',
            'sci_float' => '1.5e2',
            'dot_float' => '.25',
            'dt_seconds' => '2026-11-24t09:15:30',
            'dt_tz' => '2026-11-24T09:15:30+02:00',
            'scores' => ['10', '', '20'],
            'lines' => "first\r\n\nsecond\n",
            'blocks' => ['{"a":1}', '  ', '[1,2]'],
            'single_block' => '{"single":true}',
        ]);

        self::assertSame(-7, $payload['neg_int']);
        self::assertSame(15, $payload['pos_int']);
        self::assertSame(0, $payload['zero_int']);
        self::assertSame(150.0, $payload['sci_float']);
        self::assertSame(0.25, $payload['dot_float']);
        self::assertSame('2026-11-24T09:15:30Z', $payload['dt_seconds']);
        self::assertSame('2026-11-24T09:15:30+02:00', $payload['dt_tz']);
        self::assertSame([10, 20], $payload['scores']);
        self::assertSame(['first', 'second'], $payload['lines']);
        self::assertSame([['a' => 1], [1, 2]], $payload['blocks']);
        self::assertSame([['single' => true]], $payload['single_block']);
    }

    public function testEmptyOptionalFieldsOmittedByDefaultOrNullWhenRequested(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('required_title', 'Title', 'string', 'text', required: true),
            new FormFieldDescriptor('optional_subtitle', 'Subtitle', 'string', 'text', required: false),
            new FormFieldDescriptor('optional_count', 'Count', 'integer', 'number', required: false),
            new FormFieldDescriptor('optional_tags', 'Tags', 'string', 'text', required: false, multiple: true, cardinality: -1),
            new FormFieldDescriptor('required_tags', 'Required Tags', 'string', 'text', required: true, multiple: true, cardinality: -1),
        ];

        $submitted = [
            'required_title' => '',
            'optional_subtitle' => '',
            'optional_count' => '   ',
            'optional_tags' => ['', '  '],
            'required_tags' => '',
        ];

        // Default (create mode): omit empty fields so JSON Schema catches missing required fields and accepts omitted optionals.
        self::assertSame([], $mapper->coerceSubmission($descriptors, $submitted));

        // Update mode: include explicit null for cleared optional fields, never null for required fields.
        self::assertSame([
            'optional_subtitle' => null,
            'optional_count' => null,
            'optional_tags' => null,
        ], $mapper->coerceSubmission($descriptors, $submitted, includeNullForEmptyOptional: true));
    }

    public function testCollectsAllCoercionErrorsIntoValidationException(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('count', 'Count', 'integer', 'number'),
            new FormFieldDescriptor('overflow', 'Overflow', 'integer', 'number'),
            new FormFieldDescriptor('price', 'Price', 'float', 'number'),
            new FormFieldDescriptor('huge_float', 'Huge Float', 'float', 'number'),
            new FormFieldDescriptor('active', 'Active', 'boolean', 'checkbox'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('scalar_json', 'Scalar JSON', 'json', 'json'),
            new FormFieldDescriptor('scores', 'Scores', 'integer', 'number', multiple: true, cardinality: -1),
            new FormFieldDescriptor('title', 'Title', 'string', 'text'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('published_at', 'Published At', 'datetime', 'datetime-local'),
        ];

        try {
            $mapper->coerceSubmission($descriptors, [
                'count' => '3.14',
                'overflow' => '999999999999999999999999999999',
                'price' => 'not-a-float',
                'huge_float' => '1e999',
                'active' => 'maybe',
                'meta' => '{broken json',
                'scalar_json' => '42',
                'scores' => ['10', 'bad-int'],
                'title' => ['array-not-string'],
                'slug' => ['array-not-string'],
                'published_at' => ['array-not-string'],
            ]);
            self::fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();

            self::assertArrayHasKey('/count', $errorsByPath);
            self::assertArrayHasKey('/overflow', $errorsByPath);
            self::assertArrayHasKey('/price', $errorsByPath);
            self::assertArrayHasKey('/huge_float', $errorsByPath);
            self::assertArrayHasKey('/active', $errorsByPath);
            self::assertArrayHasKey('/meta', $errorsByPath);
            self::assertArrayHasKey('/scalar_json', $errorsByPath);
            self::assertArrayHasKey('/scores/1', $errorsByPath);
            self::assertArrayHasKey('/title', $errorsByPath);
            self::assertArrayHasKey('/slug', $errorsByPath);
            self::assertArrayHasKey('/published_at', $errorsByPath);
            self::assertCount(11, $exception->errors());
        }
    }

    public function testCoercesNativeTypesAndRejectsNonFiniteFloatAndNonStringJson(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('count', 'Count', 'integer', 'number'),
            new FormFieldDescriptor('ratio', 'Ratio', 'float', 'number'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('multi_int', 'Multi Int', 'integer', 'number', multiple: true, cardinality: -1),
        ];

        $payload = $mapper->coerceSubmission($descriptors, [
            'count' => 7,
            'ratio' => 2,
            'meta' => ['already' => 'decoded'],
            'multi_int' => 9,
        ]);

        self::assertSame([
            'count' => 7,
            'ratio' => 2.0,
            'meta' => ['already' => 'decoded'],
            'multi_int' => [9],
        ], $payload);

        try {
            $mapper->coerceSubmission($descriptors, [
                'ratio' => INF,
                'meta' => 123,
            ]);
            self::fail('Expected ValidationException.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertArrayHasKey('/ratio', $errorsByPath);
            self::assertArrayHasKey('/meta', $errorsByPath);
        }
    }

    public function testCustomWidgetPriorityMappingCoercionEmptyAndErrors(): void
    {
        $highPriorityColorWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'color';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'color';
            }

            public function template(): string
            {
                return '@brand/widgets/color.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                    return FieldCoercionResult::empty();
                }

                if (!is_string($rawValue) || preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($rawValue)) !== 1) {
                    return FieldCoercionResult::errors([
                        new ValidationError($path, 'Must be a 6-digit hex color.', 'pattern'),
                    ]);
                }

                return FieldCoercionResult::value(strtolower(trim($rawValue)));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? strtolower($value) : '';
            }
        };

        $lowPriorityColorWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'color';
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
                return FieldCoercionResult::value('LOW_PRIORITY_SHOULD_NOT_WIN');
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return 'LOW';
            }
        };

        $mapper = new SchemaFormMapper([$highPriorityColorWidget, $lowPriorityColorWidget]);

        $storages = [
            new FieldStorageDefinition('content', 'accent', 'color', 1),
            new FieldStorageDefinition('content', 'required_color', 'color', 1),
            new FieldStorageDefinition('content', 'palette', 'color', FieldStorageDefinition::UNLIMITED_CARDINALITY),
        ];
        $instances = [
            new FieldInstanceDefinition('content', 'card', 'accent', 'Accent', required: false),
            new FieldInstanceDefinition('content', 'card', 'required_color', 'Required Color', required: true),
            new FieldInstanceDefinition('content', 'card', 'palette', 'Palette', required: false),
        ];
        $schema = [
            'type' => 'object',
            'required' => ['required_color'],
            'properties' => [
                'accent' => ['type' => 'string'],
                'required_color' => ['type' => 'string'],
                'palette' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];

        $descriptors = $mapper->mapFields($schema, $instances, $storages);

        self::assertCount(3, $descriptors);
        self::assertSame('color', $descriptors[0]->inputType);
        self::assertSame('@brand/widgets/color.html.twig', $descriptors[0]->widgetTemplate);
        self::assertSame('string', $descriptors[0]->schemaType);

        // Schema-only mapping (no storage/instance) keeps template and falls back cleanly for inputType
        $schemaOnlyMapper = new SchemaFormMapper([
            new class implements FieldFormWidgetInterface {
                public function supports(string $fieldType): bool
                {
                    return $fieldType === 'text';
                }

                public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
                {
                    return 'text';
                }

                public function template(): string
                {
                    return '@editor/widgets/markdown.html.twig';
                }

                public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
                {
                    return is_string($rawValue) && $rawValue !== ''
                        ? FieldCoercionResult::value($rawValue)
                        : FieldCoercionResult::empty();
                }

                public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
                {
                    return is_string($value) ? $value : '';
                }
            },
        ]);
        $schemaOnlyDescriptors = $schemaOnlyMapper->mapFields([
            'type' => 'object',
            'properties' => [
                'body' => ['type' => 'string'],
            ],
        ]);
        self::assertSame('textarea', $schemaOnlyDescriptors[0]->inputType);
        self::assertSame('@editor/widgets/markdown.html.twig', $schemaOnlyDescriptors[0]->widgetTemplate);

        // Coercion: valid values + empty optional handling (create vs edit) + multi-value
        $created = $mapper->coerceSubmission($descriptors, [
            'accent' => '',
            'required_color' => ' #AABBCC ',
            'palette' => ['#112233', '', '#FF00AA'],
        ]);
        self::assertSame([
            'palette' => ['#112233', '#ff00aa'],
            'required_color' => '#aabbcc',
        ], $created);

        $clearedOnEdit = $mapper->coerceSubmission($descriptors, [
            'accent' => '   ',
            'required_color' => '',
            'palette' => ['', '  '],
        ], includeNullForEmptyOptional: true);
        self::assertSame([
            'accent' => null,
            'palette' => null,
        ], $clearedOnEdit);

        // Coercion errors on both single-value and multi-value custom widgets
        try {
            $mapper->coerceSubmission($descriptors, [
                'accent' => 'not-hex',
                'required_color' => '#123456',
                'palette' => ['#112233', 'bad-color'],
            ]);
            self::fail('Expected ValidationException for custom widget coercion errors.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertSame(['Must be a 6-digit hex color.'], $errorsByPath['/accent']);
            self::assertSame(['Must be a 6-digit hex color.'], $errorsByPath['/palette/1']);
            self::assertCount(2, $exception->errors());
        }
    }

    public function testSmarterFallbackMapsAndCoercesUnregisteredCustomFieldTypes(): void
    {
        $mapper = new SchemaFormMapper();

        $storages = [
            new FieldStorageDefinition('content', 'location', 'geopoint', 1),
            new FieldStorageDefinition('content', 'waypoints', 'geopoint', FieldStorageDefinition::UNLIMITED_CARDINALITY),
            new FieldStorageDefinition('content', 'matrix', 'matrix', 1),
            new FieldStorageDefinition('content', 'nullable_obj', 'nullable_obj', 1),
            new FieldStorageDefinition('content', 'cents', 'cents', 1),
            new FieldStorageDefinition('content', 'nullable_int', 'nullable_int', 1),
            new FieldStorageDefinition('content', 'weight', 'weight', 1),
            new FieldStorageDefinition('content', 'union_num', 'union_num', 1),
            new FieldStorageDefinition('content', 'consent', 'consent_flag', 1),
            new FieldStorageDefinition('content', 'nullable_bool', 'nullable_bool', 1),
            new FieldStorageDefinition('content', 'nullable_str', 'nullable_str', 1),
            new FieldStorageDefinition('content', 'badge', 'badge_code', 1),
            new FieldStorageDefinition('content', 'untyped', 'untyped_custom', 1),
            new FieldStorageDefinition('content', 'null_only', 'null_custom', 1),
        ];
        $instances = array_map(
            static fn(FieldStorageDefinition $s): FieldInstanceDefinition => new FieldInstanceDefinition('content', 'place', $s->name, ucfirst($s->name)),
            $storages,
        );

        $schema = [
            'type' => 'object',
            'properties' => [
                'location' => [
                    'type' => 'object',
                    'properties' => [
                        'lat' => ['type' => 'number'],
                        'lng' => ['type' => 'number'],
                    ],
                    'required' => ['lat', 'lng'],
                ],
                'waypoints' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['lat' => ['type' => 'number'], 'lng' => ['type' => 'number']],
                    ],
                ],
                'matrix' => ['type' => 'array', 'items' => ['type' => 'number']],
                'nullable_obj' => ['type' => ['object', 'null']],
                'cents' => ['type' => 'integer'],
                'nullable_int' => ['type' => ['integer', 'null']],
                'weight' => ['type' => 'number'],
                'union_num' => ['type' => ['integer', 'number']],
                'consent' => ['type' => 'boolean'],
                'nullable_bool' => ['type' => ['boolean', 'null']],
                'nullable_str' => ['type' => ['string', 'null']],
                'badge' => ['type' => 'string'],
                'untyped' => [],
                'null_only' => ['type' => ['null']],
            ],
        ];

        $descriptors = $mapper->mapFields($schema, $instances, $storages);
        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('json', $byName['location']->inputType);
        self::assertSame('object', $byName['location']->schemaType);
        self::assertNull($byName['location']->widgetTemplate);

        self::assertSame('json', $byName['waypoints']->inputType);
        self::assertSame('object', $byName['waypoints']->schemaType);
        self::assertTrue($byName['waypoints']->multiple);

        self::assertSame('json', $byName['matrix']->inputType);
        self::assertSame('array', $byName['matrix']->schemaType);

        self::assertSame('json', $byName['nullable_obj']->inputType);
        self::assertSame('object', $byName['nullable_obj']->schemaType);

        self::assertSame('number', $byName['cents']->inputType);
        self::assertSame('integer', $byName['cents']->schemaType);

        self::assertSame('number', $byName['nullable_int']->inputType);
        self::assertSame('integer', $byName['nullable_int']->schemaType);

        self::assertSame('number', $byName['weight']->inputType);
        self::assertSame('number', $byName['weight']->schemaType);

        self::assertSame('number', $byName['union_num']->inputType);
        self::assertSame('number', $byName['union_num']->schemaType);

        self::assertSame('checkbox', $byName['consent']->inputType);
        self::assertSame('boolean', $byName['consent']->schemaType);

        self::assertSame('checkbox', $byName['nullable_bool']->inputType);
        self::assertSame('boolean', $byName['nullable_bool']->schemaType);

        self::assertSame('text', $byName['nullable_str']->inputType);
        self::assertSame('string', $byName['nullable_str']->schemaType);

        self::assertSame('text', $byName['badge']->inputType);
        self::assertSame('string', $byName['badge']->schemaType);

        self::assertSame('text', $byName['untyped']->inputType);
        self::assertNull($byName['untyped']->schemaType);

        self::assertSame('text', $byName['null_only']->inputType);
        self::assertNull($byName['null_only']->schemaType);

        // Schema-only inference also treats bare array without items as json
        $bareArray = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'raw_array' => ['type' => 'array'],
            ],
        ]);
        self::assertSame('json', $bareArray[0]->fieldType);
        self::assertSame('json', $bareArray[0]->inputType);

        // Coerce all unregistered custom field types cleanly
        $payload = $mapper->coerceSubmission($descriptors, [
            'location' => '{"lat":55.6761,"lng":12.5683}',
            'waypoints' => "{\n\"lat\": 1,\n\"lng\": 2\n}",
            'matrix' => '[1, 2, 3]',
            'cents' => '1999',
            'weight' => '12.75',
            'consent' => '1',
            'badge' => 'GOLD',
        ]);

        self::assertSame(['lat' => 55.6761, 'lng' => 12.5683], $payload['location']);
        self::assertSame([['lat' => 1, 'lng' => 2]], $payload['waypoints']);
        self::assertSame([1, 2, 3], $payload['matrix']);
        self::assertSame(1999, $payload['cents']);
        self::assertSame(12.75, $payload['weight']);
        self::assertTrue($payload['consent']);
        self::assertFalse($payload['nullable_bool']); // omitted unchecked custom boolean -> false
        self::assertSame('GOLD', $payload['badge']);

        // Validate against compiled JSON Schema
        $validation = (new JsonSchemaValidator())->validate($payload, $schema);
        self::assertTrue($validation->isValid(), json_encode($validation->toArray(), JSON_THROW_ON_ERROR));

        // Coercion errors for invalid unregistered custom field types
        try {
            $mapper->coerceSubmission($descriptors, [
                'location' => '{broken',
                'cents' => '19.99',
                'weight' => 'abc',
                'consent' => 'maybe',
            ]);
            self::fail('Expected ValidationException for invalid unregistered custom types.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertArrayHasKey('/location', $errorsByPath);
            self::assertArrayHasKey('/cents', $errorsByPath);
            self::assertArrayHasKey('/weight', $errorsByPath);
            self::assertArrayHasKey('/consent', $errorsByPath);
        }

        // Manual FormFieldDescriptors without schemaType fall back based on inputType
        $manualDescriptors = [
            new FormFieldDescriptor('custom_json', 'Custom JSON', 'custom_obj', 'json'),
            new FormFieldDescriptor('custom_num', 'Custom Num', 'custom_num', 'number'),
            new FormFieldDescriptor('custom_bool', 'Custom Bool', 'custom_bool', 'checkbox'),
            new FormFieldDescriptor('custom_str', 'Custom Str', 'custom_str', 'text'),
        ];
        $manualPayload = $mapper->coerceSubmission($manualDescriptors, [
            'custom_json' => '{"ok":true}',
            'custom_num' => '3.5',
            'custom_str' => 'hello',
        ]);
        self::assertSame([
            'custom_json' => ['ok' => true],
            'custom_num' => 3.5,
            'custom_bool' => false,
            'custom_str' => 'hello',
        ], $manualPayload);
    }

    public function testCoerceFullUpdateSubmissionRejectsClearedRequiredFieldsAndAllowsClearedOptionals(): void
    {
        $widget = new class implements FieldFormWidgetInterface {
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
                if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                    return FieldCoercionResult::empty();
                }

                if (!is_string($rawValue) || preg_match('/\A#[0-9a-fA-F]{6}\z/', trim($rawValue)) !== 1) {
                    return FieldCoercionResult::errors([
                        new ValidationError($path, 'Must be a 6-digit hex color.', 'pattern'),
                    ]);
                }

                return FieldCoercionResult::value(strtolower(trim($rawValue)));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? strtolower($value) : '';
            }
        };

        $mapper = new SchemaFormMapper([$widget]);

        $descriptors = [
            new FormFieldDescriptor('req_string', 'Req String', 'string', 'text', required: true),
            new FormFieldDescriptor('req_text', 'Req Text', 'text', 'textarea', required: true),
            new FormFieldDescriptor('req_slug', 'Req Slug', 'slug', 'text', required: true),
            new FormFieldDescriptor('req_ref', 'Req Ref', 'entity_reference', 'text', required: true),
            new FormFieldDescriptor('req_int', 'Req Int', 'integer', 'number', required: true),
            new FormFieldDescriptor('req_float', 'Req Float', 'float', 'number', required: true),
            new FormFieldDescriptor('req_datetime', 'Req Datetime', 'datetime', 'datetime-local', required: true),
            new FormFieldDescriptor('req_json', 'Req Json', 'json', 'json', required: true),
            new FormFieldDescriptor('req_custom', 'Req Custom', 'badge_code', 'text', required: true, schemaType: 'string'),
            new FormFieldDescriptor('req_widget', 'Req Widget', 'color', 'color', required: true),
            new FormFieldDescriptor('req_tags', 'Req Tags', 'string', 'text', required: true, multiple: true, cardinality: -1),
            new FormFieldDescriptor('req_multi_widget', 'Req Multi Widget', 'color', 'color', required: true, multiple: true, cardinality: -1),
            new FormFieldDescriptor('opt_string', 'Opt String', 'string', 'text', required: false),
            new FormFieldDescriptor('opt_widget', 'Opt Widget', 'color', 'color', required: false),
            new FormFieldDescriptor('opt_tags', 'Opt Tags', 'string', 'text', required: false, multiple: true, cardinality: -1),
        ];

        // Blank ('') / empty / absent submission rejects all 12 required non-boolean fields
        try {
            $mapper->coerceFullUpdateSubmission($descriptors, [
                'req_string' => '',
                'req_text' => '',
                'req_slug' => '',
                'req_ref' => '',
                'req_int' => '',
                'req_float' => '',
                'req_datetime' => '',
                'req_json' => '',
                'req_custom' => '',
                'req_widget' => '',
                // req_tags intentionally absent (e.g. all repeater rows removed)
                'req_multi_widget' => ['', '   '],
                'opt_string' => '',
                'opt_widget' => '',
                'opt_tags' => [],
            ]);
            self::fail('Expected ValidationException for cleared required fields.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();

            foreach ([
                '/req_string',
                '/req_text',
                '/req_slug',
                '/req_ref',
                '/req_int',
                '/req_float',
                '/req_datetime',
                '/req_json',
                '/req_custom',
                '/req_widget',
                '/req_tags',
                '/req_multi_widget',
            ] as $expectedPath) {
                self::assertArrayHasKey($expectedPath, $errorsByPath);
                self::assertSame(['Field "' . substr($expectedPath, 1) . '" is required.'], $errorsByPath[$expectedPath]);
            }

            foreach ($exception->errors() as $error) {
                self::assertSame('required', $error->keyword);
            }

            self::assertArrayNotHasKey('/opt_string', $errorsByPath);
            self::assertArrayNotHasKey('/opt_widget', $errorsByPath);
            self::assertArrayNotHasKey('/opt_tags', $errorsByPath);
            self::assertCount(12, $exception->errors());
        }

        // Whitespace-only ('   ') on non-string/non-text scalars and empty string on multi-value must also fail
        try {
            $mapper->coerceFullUpdateSubmission($descriptors, [
                'req_string' => '   ',
                'req_text' => '   ',
                'req_slug' => '   ',
                'req_ref' => '   ',
                'req_int' => '   ',
                'req_float' => '   ',
                'req_datetime' => '   ',
                'req_json' => '   ',
                'req_custom' => '   ',
                'req_widget' => '   ',
                'req_tags' => '',
                'req_multi_widget' => [],
            ]);
            self::fail('Expected ValidationException for whitespace-cleared non-string/text required fields.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertArrayNotHasKey('/req_string', $errorsByPath);
            self::assertArrayNotHasKey('/req_text', $errorsByPath);

            foreach ([
                '/req_slug',
                '/req_ref',
                '/req_int',
                '/req_float',
                '/req_datetime',
                '/req_json',
                '/req_custom',
                '/req_widget',
                '/req_tags',
                '/req_multi_widget',
            ] as $expectedPath) {
                self::assertArrayHasKey($expectedPath, $errorsByPath);
            }
            self::assertCount(10, $exception->errors());
        }

        // Valid required fields + cleared optional fields -> optional fields set to null cleanly
        $validPayload = $mapper->coerceFullUpdateSubmission($descriptors, [
            'req_string' => 'Title',
            'req_text' => 'Body',
            'req_slug' => 'title',
            'req_ref' => 'ent_123',
            'req_int' => '7',
            'req_float' => '1.5',
            'req_datetime' => '2026-11-26T10:00',
            'req_json' => '{"k":"v"}',
            'req_custom' => 'GOLD',
            'req_widget' => '#AABBCC',
            'req_tags' => ['cms'],
            'req_multi_widget' => ['#112233'],
            'opt_string' => '',
            'opt_widget' => '   ',
            'opt_tags' => ['', '  '],
        ]);

        self::assertSame('Title', $validPayload['req_string']);
        self::assertSame('Body', $validPayload['req_text']);
        self::assertSame('title', $validPayload['req_slug']);
        self::assertSame('ent_123', $validPayload['req_ref']);
        self::assertSame(7, $validPayload['req_int']);
        self::assertSame(1.5, $validPayload['req_float']);
        self::assertSame('2026-11-26T10:00:00Z', $validPayload['req_datetime']);
        self::assertSame(['k' => 'v'], $validPayload['req_json']);
        self::assertSame('GOLD', $validPayload['req_custom']);
        self::assertSame('#aabbcc', $validPayload['req_widget']);
        self::assertSame(['cms'], $validPayload['req_tags']);
        self::assertSame(['#112233'], $validPayload['req_multi_widget']);
        self::assertNull($validPayload['opt_string']);
        self::assertNull($validPayload['opt_widget']);
        self::assertNull($validPayload['opt_tags']);
    }

    public function testCoerceFullUpdateSubmissionPreservesWhitespaceStringTextRequiredBooleanAndCombinesErrors(): void
    {
        $widget = new class implements FieldFormWidgetInterface {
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
                if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                    return FieldCoercionResult::empty();
                }

                if ($rawValue === '#112233') {
                    return FieldCoercionResult::value('#112233');
                }

                return FieldCoercionResult::errors([
                    new ValidationError($path, 'Invalid color format.', 'pattern'),
                ]);
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? $value : '';
            }
        };

        $mapper = new SchemaFormMapper([$widget]);

        $descriptors = [
            new FormFieldDescriptor('req_title', 'Title', 'string', 'text', required: true),
            new FormFieldDescriptor('req_body', 'Body', 'text', 'textarea', required: true),
            new FormFieldDescriptor('req_bool', 'Consent', 'boolean', 'checkbox', required: true),
            new FormFieldDescriptor('req_bool_empty_str', 'Consent Empty Str', 'boolean', 'checkbox', required: true),
            new FormFieldDescriptor('req_custom_bool', 'Custom Consent', 'consent_flag', 'checkbox', required: true, schemaType: 'boolean'),
            new FormFieldDescriptor('req_color', 'Color', 'color', 'color', required: true),
            new FormFieldDescriptor('req_scores', 'Scores', 'integer', 'number', required: true, multiple: true, cardinality: -1),
            new FormFieldDescriptor('req_tags', 'Tags', 'string', 'text', required: true, multiple: true, cardinality: -1),
            new FormFieldDescriptor('req_slug', 'Slug', 'slug', 'text', required: true),
        ];

        // 1. Whitespace-only string/text + '0'/''/absent required booleans succeed
        $whitespacePayload = $mapper->coerceFullUpdateSubmission($descriptors, [
            'req_title' => '   ',
            'req_body' => '   ',
            'req_bool' => '0',
            'req_bool_empty_str' => '',
            // req_custom_bool absent -> false
            'req_color' => '#112233',
            'req_scores' => ['10'],
            'req_tags' => ['alpha'],
            'req_slug' => 'ok-slug',
        ]);

        self::assertSame([
            'req_title' => '   ',
            'req_body' => '   ',
            'req_bool' => false,
            'req_bool_empty_str' => false,
            'req_custom_bool' => false,
            'req_color' => '#112233',
            'req_scores' => [10],
            'req_tags' => ['alpha'],
            'req_slug' => 'ok-slug',
        ], $whitespacePayload);

        // 2. Combines coercion errors (widget + multi-value item) with cleared-required errors (even when $errorCountBefore > 0),
        //    and does NOT emit duplicate /req_scores required error when item coercion already failed.
        try {
            $mapper->coerceFullUpdateSubmission($descriptors, [
                'req_title' => 'Valid',
                'req_body' => 'Valid',
                'req_bool' => '1',
                'req_bool_empty_str' => '1',
                'req_color' => 'bad-color',
                'req_scores' => ['bad-int', ''],
                'req_tags' => [],
                'req_slug' => '',
            ]);
            self::fail('Expected ValidationException combining coercion and required errors.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();

            self::assertSame(['Invalid color format.'], $errorsByPath['/req_color']);
            self::assertArrayHasKey('/req_scores/0', $errorsByPath);
            self::assertArrayNotHasKey('/req_scores', $errorsByPath);
            self::assertSame(['Field "req_tags" is required.'], $errorsByPath['/req_tags']);
            self::assertSame(['Field "req_slug" is required.'], $errorsByPath['/req_slug']);
            self::assertCount(4, $exception->errors());
        }
    }

    public function testResolvesTextFormatAcrossSchemaMetadataConstraintsAndStorageSettings(): void
    {
        $mapper = new SchemaFormMapper();

        // 1. Schema-only inference for format, x-phrame-text-format, contentMediaType, plain, and non-text fields
        $schemaOnly = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'md_standard' => ['type' => 'string', 'format' => 'markdown', 'maxLength' => 120],
                'md_x_ext' => ['type' => 'string', 'x-phrame-text-format' => 'markdown', 'maxLength' => 120],
                'md_media_type' => ['type' => 'string', 'contentMediaType' => 'text/markdown', 'maxLength' => 120],
                'plain_text' => ['type' => 'string', 'format' => 'plain'],
                'html_text' => ['type' => 'string', 'format' => 'html'],
                'unformatted_text' => ['type' => 'string'],
                'invalid_format_text' => ['type' => 'string', 'format' => 'rst'],
                'datetime_field' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ]);

        $byName = [];
        foreach ($schemaOnly as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('text', $byName['md_standard']->fieldType);
        self::assertSame('textarea', $byName['md_standard']->inputType);
        self::assertSame('markdown', $byName['md_standard']->textFormat);

        self::assertSame('text', $byName['md_x_ext']->fieldType);
        self::assertSame('textarea', $byName['md_x_ext']->inputType);
        self::assertSame('markdown', $byName['md_x_ext']->textFormat);

        self::assertSame('text', $byName['md_media_type']->fieldType);
        self::assertSame('textarea', $byName['md_media_type']->inputType);
        self::assertSame('markdown', $byName['md_media_type']->textFormat);

        self::assertSame('text', $byName['plain_text']->fieldType);
        self::assertSame('plain', $byName['plain_text']->textFormat);

        self::assertSame('text', $byName['html_text']->fieldType);
        self::assertSame('html', $byName['html_text']->textFormat);

        self::assertSame('text', $byName['unformatted_text']->fieldType);
        self::assertNull($byName['unformatted_text']->textFormat);

        self::assertSame('text', $byName['invalid_format_text']->fieldType);
        self::assertNull($byName['invalid_format_text']->textFormat);

        self::assertSame('datetime', $byName['datetime_field']->fieldType);
        self::assertNull($byName['datetime_field']->textFormat);

        // 2. Fallback to instance constraints & storage settings when schema omits format,
        //    and ensure non-text storage never receives textFormat even if schema has format.
        $storages = [
            new FieldStorageDefinition('content', 'from_instance', 'text', 1, ['format' => 'plain']),
            new FieldStorageDefinition('content', 'from_storage', 'text', 1, ['format' => 'markdown']),
            new FieldStorageDefinition('content', 'non_text_string', 'string', 1),
        ];
        $instances = [
            new FieldInstanceDefinition('content', 'article', 'from_instance', 'From Instance', constraints: ['format' => 'markdown']),
            new FieldInstanceDefinition('content', 'article', 'from_storage', 'From Storage'),
            new FieldInstanceDefinition('content', 'article', 'non_text_string', 'Non Text String'),
        ];

        $withDefs = $mapper->mapFields(
            bundleSchema: [
                'type' => 'object',
                'properties' => [
                    'from_instance' => ['type' => 'string'],
                    'from_storage' => ['type' => 'string'],
                    'non_text_string' => ['type' => 'string', 'format' => 'markdown'],
                ],
            ],
            instances: $instances,
            storages: $storages,
        );

        self::assertSame('markdown', $withDefs[0]->textFormat);
        self::assertSame('markdown', $withDefs[1]->textFormat);
        self::assertSame('string', $withDefs[2]->fieldType);
        self::assertNull($withDefs[2]->textFormat);
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<FieldInstanceDefinition>, 2: list<FieldStorageDefinition>}
     */
    private function compileFullArticleBundle(): array
    {
        $configManager = new ConfigManager(
            new InMemoryConfigStorage(),
            new InMemorySnapshotStore(),
            new JsonSchemaValidator(),
        );
        $registry = new ConfigEntitySchemaRegistry($configManager);
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Content Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));

        $storages = [
            new FieldStorageDefinition('node', 'title', 'string', 1),
            new FieldStorageDefinition('node', 'slug', 'slug', 1),
            new FieldStorageDefinition('node', 'category', 'string', 1, ['enum' => ['news', 'tutorial', 'release']]),
            new FieldStorageDefinition('node', 'body', 'text', 1, ['format' => 'markdown']),
            new FieldStorageDefinition('node', 'reading_minutes', 'integer', 1, ['minimum' => 1, 'maximum' => 120]),
            new FieldStorageDefinition('node', 'rating', 'float', 1, ['minimum' => 0.5, 'maximum' => 5.0]),
            new FieldStorageDefinition('node', 'featured', 'boolean', 1),
            new FieldStorageDefinition('node', 'published_at', 'datetime', 1),
            new FieldStorageDefinition('node', 'metadata', 'json', 1),
            new FieldStorageDefinition('node', 'authors', 'entity_reference', 3, ['target_entity_type' => 'node']),
            new FieldStorageDefinition('node', 'tags', 'string', FieldStorageDefinition::UNLIMITED_CARDINALITY),
        ];

        $instances = [
            new FieldInstanceDefinition('node', 'article', 'title', 'Title', 'Headline shown on cards.', required: true, defaultValue: 'Untitled'),
            new FieldInstanceDefinition('node', 'article', 'slug', 'Slug', 'URL slug.', required: true),
            new FieldInstanceDefinition('node', 'article', 'category', 'Category'),
            new FieldInstanceDefinition('node', 'article', 'body', 'Body'),
            new FieldInstanceDefinition('node', 'article', 'reading_minutes', 'Reading Minutes'),
            new FieldInstanceDefinition('node', 'article', 'rating', 'Rating'),
            new FieldInstanceDefinition('node', 'article', 'featured', 'Featured'),
            new FieldInstanceDefinition('node', 'article', 'published_at', 'Published At'),
            new FieldInstanceDefinition('node', 'article', 'metadata', 'Metadata'),
            new FieldInstanceDefinition('node', 'article', 'authors', 'Authors'),
            new FieldInstanceDefinition('node', 'article', 'tags', 'Tags'),
        ];

        foreach ($storages as $storage) {
            $registry->saveFieldStorage($storage);
        }
        foreach ($instances as $instance) {
            $registry->saveFieldInstance($instance);
        }

        $fieldTypes = new FieldTypeRegistry([
            new StringFieldType(),
            new TextFieldType(),
            new IntegerFieldType(),
            new FloatFieldType(),
            new BooleanFieldType(),
            new DateTimeFieldType(),
            new JsonFieldType(),
            new SlugFieldType(),
            new EntityReferenceFieldType(),
        ]);

        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);

        return [$compiler->compile('node', 'article'), $instances, $storages];
    }

    public function testContextAwareWidgetResolutionAcrossMappingAndCoercionWithLegacyFallback(): void
    {
        $mediaPickerWidget = new class implements ContextAwareFieldFormWidgetInterface {
            /** @var array<string, FieldWidgetContext> */
            public array $capturedContexts = [];

            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                $this->capturedContexts[$context->fieldName] = $context;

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
                if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                    return FieldCoercionResult::empty();
                }

                if (!is_string($rawValue) || !str_starts_with(strtolower(trim($rawValue)), 'med_')) {
                    return FieldCoercionResult::errors([
                        new ValidationError($path, 'Media reference must start with "med_".', 'pattern'),
                    ]);
                }

                return FieldCoercionResult::value(strtolower(trim($rawValue)));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? trim($value) : '';
            }
        };

        $legacyRefWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'entity_reference';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'search';
            }

            public function template(): string
            {
                return '@legacy/widgets/entity_ref.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if ($rawValue === null || (is_string($rawValue) && trim($rawValue) === '')) {
                    return FieldCoercionResult::empty();
                }

                return FieldCoercionResult::value('legacy:' . trim(is_string($rawValue) ? $rawValue : ''));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? $value : '';
            }
        };

        // 1. Without a legacy entity_reference widget, non-media entity_reference falls back to built-in handling
        $mediaOnlyMapper = new SchemaFormMapper([$mediaPickerWidget]);

        $storages = [
            new FieldStorageDefinition(
                entityType: 'content',
                name: 'hero_image',
                type: 'entity_reference',
                cardinality: 1,
                settings: ['target_entity_type' => 'media', 'target_bundles' => ['image']],
            ),
            new FieldStorageDefinition(
                entityType: 'content',
                name: 'gallery',
                type: 'entity_reference',
                cardinality: 4,
                settings: ['target_entity_type' => 'media', 'target_bundles' => ['image', 'document']],
            ),
            new FieldStorageDefinition(
                entityType: 'content',
                name: 'category',
                type: 'entity_reference',
                cardinality: 1,
                settings: ['target_entity_type' => 'taxonomy', 'target_bundles' => ['category']],
            ),
            new FieldStorageDefinition(
                entityType: 'content',
                name: 'status_code',
                type: 'string',
                cardinality: 1,
                settings: ['enum' => ['open', 'closed'], 'pattern' => '^[a-z]+$'],
            ),
        ];
        $instances = [
            new FieldInstanceDefinition('content', 'article', 'hero_image', 'Hero Image', required: true),
            new FieldInstanceDefinition('content', 'article', 'gallery', 'Gallery', required: false),
            new FieldInstanceDefinition('content', 'article', 'category', 'Category', required: false),
            new FieldInstanceDefinition('content', 'article', 'status_code', 'Status Code', required: true),
        ];
        $schema = [
            'type' => 'object',
            'required' => ['hero_image', 'status_code'],
            'properties' => [
                'hero_image' => [
                    'type' => 'string',
                    'x-target-entity-type' => 'media',
                    'x-target-bundles' => ['image'],
                ],
                'gallery' => [
                    'type' => 'array',
                    'maxItems' => 4,
                    'items' => [
                        'type' => 'string',
                        'x-target-entity-type' => 'media',
                        'x-target-bundles' => ['image', 'document'],
                    ],
                ],
                'category' => [
                    'type' => 'string',
                    'x-target-entity-type' => 'taxonomy',
                    'x-target-bundles' => ['category'],
                ],
                'status_code' => [
                    'type' => 'string',
                    'enum' => ['open', 'closed'],
                    'pattern' => '^[a-z]+$',
                ],
            ],
        ];

        $descriptors = $mediaOnlyMapper->mapFields($schema, $instances, $storages);

        self::assertCount(4, $descriptors);
        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('text', $byName['hero_image']->inputType);
        self::assertSame('@media/widgets/media_picker.html.twig', $byName['hero_image']->widgetTemplate);
        self::assertSame('media', $byName['hero_image']->targetEntityType);
        self::assertSame(['image'], $byName['hero_image']->targetBundles);

        self::assertSame('@media/widgets/media_picker.html.twig', $byName['gallery']->widgetTemplate);
        self::assertTrue($byName['gallery']->multiple);
        self::assertSame(4, $byName['gallery']->cardinality);

        self::assertNull($byName['category']->widgetTemplate);
        self::assertSame('taxonomy', $byName['category']->targetEntityType);
        self::assertSame(['category'], $byName['category']->targetBundles);

        // Verify FieldWidgetContext received full metadata during mapFields()
        $capturedContexts = $mediaPickerWidget->capturedContexts;
        self::assertArrayHasKey('hero_image', $capturedContexts);
        self::assertSame('hero_image', $capturedContexts['hero_image']->fieldName);
        self::assertSame('entity_reference', $capturedContexts['hero_image']->fieldType);
        self::assertFalse($capturedContexts['hero_image']->multiple);
        self::assertSame(1, $capturedContexts['hero_image']->cardinality);
        self::assertSame('string', $capturedContexts['hero_image']->schemaType);
        self::assertSame('media', $capturedContexts['hero_image']->targetEntityType);
        self::assertSame(['image'], $capturedContexts['hero_image']->targetBundles);
        self::assertTrue($capturedContexts['hero_image']->required);

        self::assertArrayHasKey('gallery', $capturedContexts);
        self::assertTrue($capturedContexts['gallery']->multiple);
        self::assertSame(4, $capturedContexts['gallery']->cardinality);
        self::assertSame(['image', 'document'], $capturedContexts['gallery']->targetBundles);
        self::assertFalse($capturedContexts['gallery']->required);

        self::assertArrayHasKey('status_code', $capturedContexts);
        self::assertSame(['open', 'closed'], $capturedContexts['status_code']->enumOptions);
        self::assertSame('^[a-z]+$', $capturedContexts['status_code']->pattern);
        self::assertTrue($capturedContexts['status_code']->required);

        // 2. Coercion uses the exact same context-matched widget for media (single & multi) and built-in for taxonomy
        $coerced = $mediaOnlyMapper->coerceSubmission($descriptors, [
            'hero_image' => ' MED_HERO_1 ',
            'gallery' => [' MED_1 ', '', 'MED_2'],
            'category' => 'ent_tax_1',
            'status_code' => 'open',
        ]);
        self::assertSame([
            'category' => 'ent_tax_1',
            'gallery' => ['med_1', 'med_2'],
            'hero_image' => 'med_hero_1',
            'status_code' => 'open',
        ], $coerced);

        // Full update coercion also uses the context-aware widget and rejects invalid media IDs
        try {
            $mediaOnlyMapper->coerceFullUpdateSubmission($descriptors, [
                'hero_image' => 'ent_not_media',
                'gallery' => ['med_1', 'bad_item'],
                'category' => 'ent_tax_2',
                'status_code' => 'open',
            ]);
            self::fail('Expected ValidationException from context-aware media widget coercion.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertSame(['Media reference must start with "med_".'], $errorsByPath['/hero_image']);
            self::assertSame(['Media reference must start with "med_".'], $errorsByPath['/gallery/1']);
            self::assertArrayNotHasKey('/category', $errorsByPath);
        }

        // 3. Schema-only mapping (without FieldStorageDefinition / FieldInstanceDefinition) still resolves context-aware widget
        $schemaOnlyDescriptors = $mediaOnlyMapper->mapFields($schema);
        $schemaOnlyByName = [];
        foreach ($schemaOnlyDescriptors as $descriptor) {
            $schemaOnlyByName[$descriptor->name] = $descriptor;
        }
        self::assertSame('@media/widgets/media_picker.html.twig', $schemaOnlyByName['hero_image']->widgetTemplate);
        self::assertSame('@media/widgets/media_picker.html.twig', $schemaOnlyByName['gallery']->widgetTemplate);
        self::assertNull($schemaOnlyByName['category']->widgetTemplate);

        // 4. Coexistence with legacy type-only entity_reference widget registered first:
        //    context-aware widget wins for media, legacy widget handles non-media entity_reference
        $combinedMapper = new SchemaFormMapper([$legacyRefWidget, $mediaPickerWidget]);
        $combinedDescriptors = $combinedMapper->mapFields($schema, $instances, $storages);
        $combinedByName = [];
        foreach ($combinedDescriptors as $descriptor) {
            $combinedByName[$descriptor->name] = $descriptor;
        }

        self::assertSame('text', $combinedByName['hero_image']->inputType);
        self::assertSame('@media/widgets/media_picker.html.twig', $combinedByName['hero_image']->widgetTemplate);
        self::assertSame('search', $combinedByName['category']->inputType);
        self::assertSame('@legacy/widgets/entity_ref.html.twig', $combinedByName['category']->widgetTemplate);

        $combinedCoerced = $combinedMapper->coerceSubmission($combinedDescriptors, [
            'hero_image' => ' MED_99 ',
            'category' => ' ent_cat_42 ',
            'status_code' => 'open',
        ]);
        self::assertSame([
            'category' => 'legacy:ent_cat_42',
            'hero_image' => 'med_99',
            'status_code' => 'open',
        ], $combinedCoerced);
    }

    public function testMapsUrlEmailAndColorWithMetadataAndSchemaOnlyInference(): void
    {
        $registry = new ConfigEntitySchemaRegistry(
            new ConfigManager(
                new InMemoryConfigStorage(),
                new InMemorySnapshotStore(),
                new JsonSchemaValidator(),
            ),
        );
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Brand Profile'));
        $registry->saveBundle(new BundleDefinition('content', 'brand', 'Brand'));

        $storages = [
            new FieldStorageDefinition('content', 'website', 'url', 1, ['minLength' => 10, 'maxLength' => 200]),
            new FieldStorageDefinition('content', 'contact_email', 'email', 1, ['maxLength' => 120]),
            new FieldStorageDefinition('content', 'brand_color', 'color', 1),
            new FieldStorageDefinition('content', 'accent_color', 'color', 1),
            new FieldStorageDefinition('content', 'social_links', 'url', -1),
            new FieldStorageDefinition('content', 'team_emails', 'email', 5),
            new FieldStorageDefinition('content', 'palette', 'color', -1),
        ];

        $instances = [
            new FieldInstanceDefinition('content', 'brand', 'website', 'Website', required: true),
            new FieldInstanceDefinition('content', 'brand', 'contact_email', 'Contact Email', required: true, constraints: ['minLength' => 5]),
            new FieldInstanceDefinition('content', 'brand', 'brand_color', 'Brand Color', required: true, defaultValue: '#2563eb'),
            new FieldInstanceDefinition('content', 'brand', 'accent_color', 'Accent Color', required: false),
            new FieldInstanceDefinition('content', 'brand', 'social_links', 'Social Links', required: false),
            new FieldInstanceDefinition('content', 'brand', 'team_emails', 'Team Emails', required: false),
            new FieldInstanceDefinition('content', 'brand', 'palette', 'Palette', required: false),
        ];

        foreach ($storages as $storage) {
            $registry->saveFieldStorage($storage);
        }
        foreach ($instances as $instance) {
            $registry->saveFieldInstance($instance);
        }

        $compiler = new BundleSchemaCompiler($registry, FieldTypeRegistry::withBuiltInTypes());
        $schema = $compiler->compile('content', 'brand');

        $mapper = new SchemaFormMapper();
        $withMetadata = $mapper->mapFields($schema, $instances, $storages);
        $fromSchemaOnly = $mapper->mapFields($schema);

        foreach ([$withMetadata, $fromSchemaOnly] as $descriptors) {
            self::assertCount(7, $descriptors);

            $byName = [];
            foreach ($descriptors as $descriptor) {
                $byName[$descriptor->name] = $descriptor;
            }

            self::assertSame('url', $byName['website']->fieldType);
            self::assertSame('url', $byName['website']->inputType);
            self::assertTrue($byName['website']->required);
            self::assertFalse($byName['website']->multiple);
            self::assertSame(10, $byName['website']->minLength);
            self::assertSame(200, $byName['website']->maxLength);

            self::assertSame('email', $byName['contact_email']->fieldType);
            self::assertSame('email', $byName['contact_email']->inputType);
            self::assertTrue($byName['contact_email']->required);
            self::assertSame(5, $byName['contact_email']->minLength);
            self::assertSame(120, $byName['contact_email']->maxLength);

            self::assertSame('color', $byName['brand_color']->fieldType);
            self::assertSame('color', $byName['brand_color']->inputType);
            self::assertTrue($byName['brand_color']->required);
            self::assertSame(ColorFieldType::JSON_SCHEMA_PATTERN, $byName['brand_color']->pattern);
            self::assertSame('#2563eb', $byName['brand_color']->defaultValue);

            self::assertSame('color', $byName['accent_color']->fieldType);
            self::assertSame('color', $byName['accent_color']->inputType);
            self::assertFalse($byName['accent_color']->required);
            self::assertNull($byName['accent_color']->defaultValue);

            self::assertSame('url', $byName['social_links']->fieldType);
            self::assertSame('url', $byName['social_links']->inputType);
            self::assertTrue($byName['social_links']->multiple);
            self::assertSame(FieldStorageDefinition::UNLIMITED_CARDINALITY, $byName['social_links']->cardinality);

            self::assertSame('email', $byName['team_emails']->fieldType);
            self::assertSame('email', $byName['team_emails']->inputType);
            self::assertTrue($byName['team_emails']->multiple);
            self::assertSame(5, $byName['team_emails']->cardinality);

            self::assertSame('color', $byName['palette']->fieldType);
            self::assertSame('color', $byName['palette']->inputType);
            self::assertTrue($byName['palette']->multiple);
            self::assertSame(FieldStorageDefinition::UNLIMITED_CARDINALITY, $byName['palette']->cardinality);
            self::assertSame(ColorFieldType::JSON_SCHEMA_PATTERN, $byName['palette']->pattern);
        }

        // Verify minLength/maxLength fallback resolution from instance constraints and storage settings
        $fallbackDescriptors = $mapper->mapFields(
            bundleSchema: [
                'type' => 'object',
                'properties' => [
                    'from_instance' => ['type' => 'string', 'format' => 'uri'],
                    'from_storage' => ['type' => 'string', 'format' => 'email'],
                    'invalid_negative' => ['type' => 'string', 'format' => 'uri', 'minLength' => -5],
                ],
            ],
            instances: [
                new FieldInstanceDefinition('content', 'brand', 'from_instance', 'From Instance', constraints: ['minLength' => 0, 'maxLength' => 64]),
                new FieldInstanceDefinition('content', 'brand', 'from_storage', 'From Storage'),
                new FieldInstanceDefinition('content', 'brand', 'invalid_negative', 'Invalid Negative'),
            ],
            storages: [
                new FieldStorageDefinition('content', 'from_instance', 'url', 1),
                new FieldStorageDefinition('content', 'from_storage', 'email', 1, ['minLength' => 3, 'maxLength' => 80]),
                new FieldStorageDefinition('content', 'invalid_negative', 'url', 1),
            ],
        );
        self::assertSame(0, $fallbackDescriptors[0]->minLength);
        self::assertSame(64, $fallbackDescriptors[0]->maxLength);
        self::assertSame(3, $fallbackDescriptors[1]->minLength);
        self::assertSame(80, $fallbackDescriptors[1]->maxLength);
        self::assertNull($fallbackDescriptors[2]->minLength);
    }

    public function testCoercesUrlEmailAndColorRequiredOptionalMultiValueAndClearingWithoutDefaultingToBlack(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('website', 'Website', 'url', 'url', required: true),
            new FormFieldDescriptor('secondary_url', 'Secondary URL', 'url', 'url', required: false),
            new FormFieldDescriptor('contact_email', 'Contact Email', 'email', 'email', required: true),
            new FormFieldDescriptor('support_email', 'Support Email', 'email', 'email', required: false),
            new FormFieldDescriptor('brand_color', 'Brand Color', 'color', 'color', required: true),
            new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false),
            new FormFieldDescriptor('social_links', 'Social Links', 'url', 'url', required: false, multiple: true, cardinality: -1),
            new FormFieldDescriptor('team_emails', 'Team Emails', 'email', 'email', required: false, multiple: true, cardinality: -1),
            new FormFieldDescriptor('palette', 'Palette', 'color', 'color', required: false, multiple: true, cardinality: -1),
        ];

        // 1. Create submission: trims url/email, normalizes color to lowercase, ignores browser-default #000000 when optional color disabled
        $created = $mapper->coerceSubmission($descriptors, [
            'website' => '  https://example.com/docs  ',
            'secondary_url' => '   ',
            'contact_email' => '  editor@example.com  ',
            'support_email' => '',
            'brand_color' => ' #FF00AA ',
            'accent_color' => ['enabled' => '0', 'value' => '#000000'],
            'social_links' => ['https://a.example', '  ', 'https://b.example'],
            'team_emails' => "alice@example.com\r\n\nbob@example.com\n",
            'palette' => ['#AABBCC', '', '  ', '#001122'],
        ]);

        self::assertSame([
            'website' => 'https://example.com/docs',
            'contact_email' => 'editor@example.com',
            'brand_color' => '#ff00aa',
            'social_links' => ['https://a.example', 'https://b.example'],
            'team_emails' => ['alice@example.com', 'bob@example.com'],
            'palette' => ['#aabbcc', '#001122'],
        ], $created);
        self::assertArrayNotHasKey('accent_color', $created);

        // 2. Full update submission clears optional fields to null (including disabled color with #000000)
        $clearedUpdate = $mapper->coerceFullUpdateSubmission($descriptors, [
            'website' => 'https://example.com',
            'secondary_url' => '',
            'contact_email' => 'editor@example.com',
            'support_email' => '   ',
            'brand_color' => '#000000',
            'accent_color' => ['enabled' => '0', 'value' => '#000000'],
            'social_links' => ['', '  '],
            'team_emails' => [],
            'palette' => ['', '   '],
        ]);

        self::assertSame([
            'website' => 'https://example.com',
            'secondary_url' => null,
            'contact_email' => 'editor@example.com',
            'support_email' => null,
            'brand_color' => '#000000',
            'accent_color' => null,
            'social_links' => null,
            'team_emails' => null,
            'palette' => null,
        ], $clearedUpdate);

        // 3. Optional color enabled variants (including explicit pure black #000000) vs disabled variants
        $colorOnly = [new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false)];

        foreach ([true, 1, '1', 'true', 'TRUE', 'on', 'yes'] as $truthy) {
            self::assertSame(
                ['accent_color' => '#000000'],
                $mapper->coerceSubmission($colorOnly, ['accent_color' => ['enabled' => $truthy, 'value' => '#000000']]),
            );
        }

        foreach ([false, 0, null, '', '0', 'false', 'FALSE', 'off', 'no'] as $falsy) {
            self::assertSame(
                ['accent_color' => null],
                $mapper->coerceSubmission($colorOnly, ['accent_color' => ['enabled' => $falsy, 'value' => '#000000']], includeNullForEmptyOptional: true),
            );
        }

        // Unchecked checkbox without hidden input (missing 'enabled' key) and enabled with empty value both clear cleanly
        self::assertSame(
            ['accent_color' => null],
            $mapper->coerceSubmission($colorOnly, ['accent_color' => ['value' => '#000000']], includeNullForEmptyOptional: true),
        );
        self::assertSame(
            ['accent_color' => null],
            $mapper->coerceSubmission($colorOnly, ['accent_color' => ['enabled' => '1', 'value' => '   ']], includeNullForEmptyOptional: true),
        );
        self::assertSame(
            ['accent_color' => null],
            $mapper->coerceSubmission($colorOnly, ['accent_color' => null], includeNullForEmptyOptional: true),
        );
        self::assertSame(
            ['accent_color' => null],
            $mapper->coerceSubmission($colorOnly, [], includeNullForEmptyOptional: true),
        );
        self::assertSame(
            ['accent_color' => '#12ab34'],
            $mapper->coerceSubmission($colorOnly, ['accent_color' => ' #12AB34 ']),
        );

        // 4. Required fields cleared on full update submission trigger required errors (including disabled color payload)
        $requiredOnly = [
            new FormFieldDescriptor('website', 'Website', 'url', 'url', required: true),
            new FormFieldDescriptor('contact_email', 'Contact Email', 'email', 'email', required: true),
            new FormFieldDescriptor('brand_color', 'Brand Color', 'color', 'color', required: true),
            new FormFieldDescriptor('missing_color', 'Missing Color', 'color', 'color', required: true),
        ];

        try {
            $mapper->coerceFullUpdateSubmission($requiredOnly, [
                'website' => '   ',
                'contact_email' => '',
                'brand_color' => ['enabled' => '0', 'value' => '#000000'],
            ]);
            self::fail('Expected ValidationException for cleared required url/email/color fields.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertArrayHasKey('/website', $errorsByPath);
            self::assertArrayHasKey('/contact_email', $errorsByPath);
            self::assertArrayHasKey('/brand_color', $errorsByPath);
            self::assertArrayHasKey('/missing_color', $errorsByPath);
        }
    }

    public function testRejectsInvalidUrlEmailAndColorSubmissionsWithStructuredValidationErrors(): void
    {
        $mapper = new SchemaFormMapper();

        // Invalid URLs
        $urlDesc = [new FormFieldDescriptor('website', 'Website', 'url', 'url')];
        $invalidUrls = [
            'not-a-url',
            '/relative/path',
            'https://exa mple.com',
            'javascript:alert(1)',
            'JAVASCRIPT:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)',
            'file:///etc/passwd',
            "https://example.com\n",
            12345,
        ];

        foreach ($invalidUrls as $badUrl) {
            try {
                $mapper->coerceSubmission($urlDesc, ['website' => $badUrl]);
                self::fail(sprintf('Expected ValidationException for invalid URL: %s', var_export($badUrl, true)));
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                self::assertCount(1, $errors);
                self::assertSame('/website', $errors[0]->path);
                self::assertSame(is_string($badUrl) ? 'format' : 'type', $errors[0]->keyword);
            }
        }

        // Invalid Emails
        $emailDesc = [new FormFieldDescriptor('contact_email', 'Contact Email', 'email', 'email')];
        $invalidEmails = [
            'not-an-email',
            'missing-domain@',
            '@missing-user.com',
            "user@example.com\nBcc: evil@example.com",
            "user@example.com\r",
            12345,
        ];

        foreach ($invalidEmails as $badEmail) {
            try {
                $mapper->coerceSubmission($emailDesc, ['contact_email' => $badEmail]);
                self::fail(sprintf('Expected ValidationException for invalid email: %s', var_export($badEmail, true)));
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                self::assertCount(1, $errors);
                self::assertSame('/contact_email', $errors[0]->path);
                self::assertSame(is_string($badEmail) ? 'format' : 'type', $errors[0]->keyword);
            }
        }

        // Invalid Colors (single-value direct, composite, and non-string)
        $colorDesc = [new FormFieldDescriptor('brand_color', 'Brand Color', 'color', 'color')];
        $invalidColors = [
            ['#fff', 'pattern'],
            ['aabbcc', 'pattern'],
            ['#gggggg', 'pattern'],
            ['#1234567', 'pattern'],
            ["#112233\n", 'pattern'],
            ['red', 'pattern'],
            [12345, 'type'],
            [['enabled' => '1', 'value' => 'not-a-hex'], 'pattern'],
            [['enabled' => '1', 'value' => 999], 'type'],
            [['enabled' => 'maybe', 'value' => '#112233'], 'type'],
            [['unrelated' => 'value'], 'type'],
        ];

        foreach ($invalidColors as [$badColor, $expectedKeyword]) {
            try {
                $mapper->coerceSubmission($colorDesc, ['brand_color' => $badColor]);
                self::fail(sprintf('Expected ValidationException for invalid color: %s', var_export($badColor, true)));
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                self::assertCount(1, $errors);
                self::assertSame('/brand_color', $errors[0]->path);
                self::assertSame($expectedKeyword, $errors[0]->keyword);
            }
        }

        // Multi-value invalid items report indexed JSON Pointer paths
        $multiDescriptors = [
            new FormFieldDescriptor('links', 'Links', 'url', 'url', multiple: true, cardinality: -1),
            new FormFieldDescriptor('emails', 'Emails', 'email', 'email', multiple: true, cardinality: -1),
            new FormFieldDescriptor('palette', 'Palette', 'color', 'color', multiple: true, cardinality: -1),
        ];

        try {
            $mapper->coerceSubmission($multiDescriptors, [
                'links' => ['https://good.example', 'javascript:alert(1)'],
                'emails' => ['ok@example.com', 'broken-email'],
                'palette' => ['#112233', '#xyz'],
            ]);
            self::fail('Expected ValidationException for invalid multi-value url/email/color items.');
        } catch (ValidationException $exception) {
            $errorsByPath = $exception->validationResult()->errorsByPath();
            self::assertArrayHasKey('/links/1', $errorsByPath);
            self::assertArrayHasKey('/emails/1', $errorsByPath);
            self::assertArrayHasKey('/palette/1', $errorsByPath);
        }
    }

    public function testCustomFieldWidgetsOverrideBuiltInUrlEmailAndColorMappingAndCoercion(): void
    {
        $urlWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'url';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@custom/widgets/url.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if (!is_string($rawValue) || trim($rawValue) === '') {
                    return FieldCoercionResult::empty();
                }

                $trimmed = trim($rawValue);

                return FieldCoercionResult::value(str_starts_with($trimmed, 'https://') ? $trimmed : 'https://' . $trimmed);
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? $value : '';
            }
        };

        $emailWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'email';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@custom/widgets/email.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if (!is_string($rawValue) || trim($rawValue) === '') {
                    return FieldCoercionResult::empty();
                }

                return FieldCoercionResult::value(strtolower(trim($rawValue)));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? $value : '';
            }
        };

        $colorWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'color';
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@custom/widgets/color_swatch.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if (!is_string($rawValue) || trim($rawValue) === '') {
                    return FieldCoercionResult::empty();
                }

                return FieldCoercionResult::value('custom:' . strtolower(trim($rawValue)));
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_string($value) ? $value : '';
            }
        };

        $mapper = new SchemaFormMapper([$urlWidget, $emailWidget, $colorWidget]);
        $storages = [
            new FieldStorageDefinition('content', 'website', 'url', 1),
            new FieldStorageDefinition('content', 'contact', 'email', 1),
            new FieldStorageDefinition('content', 'accent', 'color', 1),
        ];
        $instances = [
            new FieldInstanceDefinition('content', 'brand', 'website', 'Website'),
            new FieldInstanceDefinition('content', 'brand', 'contact', 'Contact'),
            new FieldInstanceDefinition('content', 'brand', 'accent', 'Accent'),
        ];
        $schema = [
            'type' => 'object',
            'properties' => [
                'website' => ['type' => 'string', 'format' => 'uri'],
                'contact' => ['type' => 'string', 'format' => 'email'],
                'accent' => ['type' => 'string', 'pattern' => ColorFieldType::JSON_SCHEMA_PATTERN],
            ],
        ];

        $descriptors = $mapper->mapFields($schema, $instances, $storages);

        self::assertSame(['accent', 'contact', 'website'], array_map(static fn(FormFieldDescriptor $d): string => $d->name, $descriptors));
        self::assertSame('text', $descriptors[0]->inputType);
        self::assertSame('@custom/widgets/color_swatch.html.twig', $descriptors[0]->widgetTemplate);
        self::assertSame('text', $descriptors[1]->inputType);
        self::assertSame('@custom/widgets/email.html.twig', $descriptors[1]->widgetTemplate);
        self::assertSame('text', $descriptors[2]->inputType);
        self::assertSame('@custom/widgets/url.html.twig', $descriptors[2]->widgetTemplate);

        $coerced = $mapper->coerceSubmission($descriptors, [
            'website' => 'example.com',
            'contact' => 'ADMIN@EXAMPLE.COM',
            'accent' => '#ABCDEF',
        ]);

        self::assertSame([
            'accent' => 'custom:#abcdef',
            'contact' => 'admin@example.com',
            'website' => 'https://example.com',
        ], $coerced);
    }

    public function testTiedWeightZeroOrdersLabelTemplateFieldsFirstInTemplateOrder(): void
    {
        $mapper = new SchemaFormMapper();

        // Composite label template with non-editorial fields + duplicate placeholder
        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'x-phrame-label-template' => '{last_name}, {first_name} ({last_name})',
            'properties' => [
                'zeta' => ['type' => 'string', 'maxLength' => 100],
                'body' => ['type' => 'string'],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'first_name' => ['type' => 'string', 'maxLength' => 100],
                'author' => ['type' => 'string', 'maxLength' => 100],
                'last_name' => ['type' => 'string', 'maxLength' => 100],
                'title' => ['type' => 'string', 'maxLength' => 255],
            ],
        ]);

        self::assertSame(
            ['last_name', 'first_name', 'title', 'slug', 'body', 'author', 'zeta'],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $descriptors),
        );

        // Template referencing editorial fields in custom order preserves template precedence over canonical list
        $customEditorialOrder = $mapper->mapFields([
            'type' => 'object',
            'x-phrame-label-template' => '{body} — {title}',
            'properties' => [
                'title' => ['type' => 'string', 'maxLength' => 255],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'body' => ['type' => 'string'],
                'alpha' => ['type' => 'string', 'maxLength' => 100],
            ],
        ]);

        self::assertSame(
            ['body', 'title', 'slug', 'alpha'],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $customEditorialOrder),
        );

        // Non-string x-phrame-label-template is safely ignored and falls back to editorial priority
        $nonStringTemplate = $mapper->mapFields([
            'type' => 'object',
            'x-phrame-label-template' => ['invalid'],
            'properties' => [
                'body' => ['type' => 'string'],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'title' => ['type' => 'string', 'maxLength' => 255],
            ],
        ]);

        self::assertSame(
            ['title', 'slug', 'body'],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $nonStringTemplate),
        );
    }

    public function testTiedWeightZeroUsesCanonicalEditorialLeadOrderBeforeAlphabeticalFallback(): void
    {
        $mapper = new SchemaFormMapper();

        // All canonical editorial fields + non-editorial fields at weight 0 in scrambled order
        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'zeta' => ['type' => 'string', 'maxLength' => 100],
                'content' => ['type' => 'string'],
                'author' => ['type' => 'string', 'maxLength' => 100],
                'body' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'excerpt' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'label' => ['type' => 'string', 'maxLength' => 255],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'alpha' => ['type' => 'string', 'maxLength' => 100],
            ],
        ]);

        self::assertSame(
            [
                'title',
                'name',
                'label',
                'slug',
                'summary',
                'excerpt',
                'description',
                'body',
                'content',
                'alpha',
                'author',
                'zeta',
            ],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $descriptors),
        );

        // Typical Article bundle with weight=0 puts title -> slug -> summary -> body -> remaining alphabetically
        $articleDescriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'body' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'author' => ['type' => 'string', 'maxLength' => 100],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'summary' => ['type' => 'string'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'category' => ['type' => 'string', 'maxLength' => 100],
            ],
        ]);

        self::assertSame(
            ['title', 'slug', 'summary', 'body', 'author', 'category', 'tags'],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $articleDescriptors),
        );
    }

    public function testExplicitNonZeroWeightsAlwaysOverrideEditorialTieBreakers(): void
    {
        $mapper = new SchemaFormMapper();

        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'x-phrame-label-template' => '{title}',
            'properties' => [
                'title' => ['type' => 'string', 'maxLength' => 255, 'x-phrame-weight' => 10],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN, 'x-phrame-weight' => 0],
                'summary' => ['type' => 'string', 'x-phrame-weight' => 0],
                'body' => ['type' => 'string', 'x-phrame-weight' => -5],
                'zeta' => ['type' => 'string', 'maxLength' => 100, 'x-phrame-weight' => -10],
                'alpha' => ['type' => 'string', 'maxLength' => 100, 'x-phrame-weight' => 0],
                'name' => ['type' => 'string', 'maxLength' => 255, 'x-phrame-weight' => 10],
            ],
        ]);

        // Negative weights first (-10, -5), then weight 0 (editorial: slug -> summary -> alpha),
        // then positive weight 10 (tied weight 10 broken by template/editorial: title -> name).
        self::assertSame(
            ['zeta', 'body', 'slug', 'summary', 'alpha', 'title', 'name'],
            array_map(static fn(FormFieldDescriptor $d): string => $d->name, $descriptors),
        );
        self::assertSame(
            [-10, -5, 0, 0, 0, 10, 10],
            array_map(static fn(FormFieldDescriptor $d): int => $d->weight, $descriptors),
        );
    }

    public function testNormalizesCrlfAndCarriageReturnLineEndingsToLfAcrossStringCoercions(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('body', 'Body', 'text', 'textarea'),
            new FormFieldDescriptor('summary', 'Summary', 'string', 'text'),
            new FormFieldDescriptor('spaced', 'Spaced', 'text', 'textarea'),
            new FormFieldDescriptor('lf_only', 'LF Only', 'text', 'textarea'),
            new FormFieldDescriptor('custom_note', 'Custom Note', 'custom_markdown', 'textarea', schemaType: 'string'),
            new FormFieldDescriptor('sections', 'Sections', 'text', 'textarea', multiple: true, cardinality: -1),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('ref_value', 'Reference', 'entity_reference', 'text'),
        ];

        $submitted = [
            'body' => "# Heading\r\n\r\nLine 1\r\nLine 2\r\n",
            'summary' => "Alpha\rBeta\rGamma",
            'spaced' => "  One\r\nTwo\rThree\nFour\r\r\nFive  ",
            'lf_only' => "Already\nLF\nOnly",
            'custom_note' => "Custom\r\nFallback\rLine",
            'sections' => ["Part 1\r\nDetail", "Part 2\rDetail"],
            'slug' => "\r\n  my-article-slug  \r\n",
            'ref_value' => "  line_one\r\nline_two\rline_three  ",
        ];

        $expected = [
            'body' => "# Heading\n\nLine 1\nLine 2\n",
            'summary' => "Alpha\nBeta\nGamma",
            'spaced' => "  One\nTwo\nThree\nFour\n\nFive  ",
            'lf_only' => "Already\nLF\nOnly",
            'custom_note' => "Custom\nFallback\nLine",
            'sections' => ["Part 1\nDetail", "Part 2\nDetail"],
            'slug' => 'my-article-slug',
            'ref_value' => "line_one\nline_two\nline_three",
        ];

        self::assertSame($expected, $mapper->coerceSubmission($descriptors, $submitted));
        self::assertSame($expected, $mapper->coerceFullUpdateSubmission($descriptors, $submitted));
    }
}
