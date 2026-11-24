<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\SchemaFormMapper;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\BooleanFieldType;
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
        self::assertSame('Summary Notes', $descriptors[0]->label);
        self::assertSame('text', $descriptors[0]->fieldType);
        self::assertSame('textarea', $descriptors[0]->inputType);

        self::assertSame('string', $descriptors[1]->fieldType);
        self::assertSame('text', $descriptors[1]->inputType);

        self::assertSame('text', $descriptors[2]->fieldType);
        self::assertSame('textarea', $descriptors[2]->inputType);

        self::assertSame('string', $descriptors[3]->fieldType);
        self::assertSame('text', $descriptors[3]->inputType);
        self::assertSame('^[A-Z]+$', $descriptors[3]->pattern);

        self::assertSame('json', $descriptors[4]->fieldType);
        self::assertSame('json', $descriptors[4]->inputType);
    }

    public function testMapFieldsPreservesInstanceOrderAndFallsBackToConstraintsAndStorageSettings(): void
    {
        $mapper = new SchemaFormMapper();

        $instances = [
            new FieldInstanceDefinition(
                entityType: 'node',
                bundle: 'article',
                fieldName: 'second_in_schema',
                label: 'First By Instance Order',
                description: 'Instance description',
                required: true,
                defaultValue: 'alpha',
                constraints: ['enum' => ['alpha', 'beta']],
            ),
            new FieldInstanceDefinition(
                entityType: 'node',
                bundle: 'article',
                fieldName: 'first_in_schema',
                label: '',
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
        self::assertSame('First By Instance Order', $descriptors[0]->label);
        self::assertSame('Instance description', $descriptors[0]->description);
        self::assertTrue($descriptors[0]->required);
        self::assertSame(['alpha', 'beta'], $descriptors[0]->enumOptions);
        self::assertSame('alpha', $descriptors[0]->defaultValue);

        self::assertSame('Schema Title', $descriptors[1]->label);
        self::assertSame(0, $descriptors[1]->min);
        self::assertSame(10, $descriptors[1]->max);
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
}
