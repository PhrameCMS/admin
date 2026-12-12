<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\SchemaEditPrefillResolver;

final class SchemaEditPrefillResolverTest extends TestCase
{
    public function testBuildsDefaultFormValuesAndResolvesAllEditTargets(): void
    {
        $defaults = SchemaEditPrefillResolver::defaultFormValues();
        self::assertSame(['entity_type', 'bundle', 'field_storage', 'field_instance'], array_keys($defaults));
        self::assertTrue($defaults['entity_type']['revisionable']);
        self::assertFalse($defaults['entity_type']['translatable']);
        self::assertSame('draft', $defaults['bundle']['default_state']);
        self::assertSame('1', $defaults['field_storage']['cardinality']);
        self::assertTrue($defaults['field_instance']['api_visible']);

        $addFieldDefaults = SchemaEditPrefillResolver::defaultAddFieldValues();
        self::assertSame('create', $addFieldDefaults['mode']);
        self::assertSame('string', $addFieldDefaults['type']);
        self::assertTrue($addFieldDefaults['api_visible']);

        $model = [
            'entity_types' => [
                [
                    'id' => 'content',
                    'label' => 'Content',
                    'description' => 'Editorial items',
                    'revisionable' => true,
                    'translatable' => false,
                    'bundles' => [
                        [
                            'id' => 'article',
                            'label' => 'Article',
                            'description' => 'News articles',
                            'default_state' => 'in_review',
                            'label_template' => '{{title}}',
                            'fields' => [
                                [
                                    'name' => 'title',
                                    'label' => 'Headline',
                                    'description' => 'Main title',
                                    'type' => 'string',
                                    'weight' => 5,
                                    'required' => true,
                                    'cardinality' => 'Single (1)',
                                    'api_visible' => false,
                                    'default_value' => 'Untitled',
                                    'constraints' => ['maxLength' => 120, 'pattern' => '^[A-Z]'],
                                    'has_config_metadata' => true,
                                ],
                                [
                                    'name' => 'plain',
                                    'label' => 'Plain',
                                    'description' => '',
                                    'type' => 'string',
                                    'weight' => 10,
                                    'required' => false,
                                    'cardinality' => 'Single (1)',
                                    'api_visible' => true,
                                    'default_value' => null,
                                    'constraints' => [],
                                    'has_config_metadata' => true,
                                ],
                            ],
                            'reusable_storages' => [],
                            'schema_json' => '{}',
                        ],
                    ],
                ],
            ],
            'field_storages' => [
                [
                    'entity_type' => 'content',
                    'name' => 'title',
                    'type' => 'string',
                    'cardinality' => 1,
                    'cardinality_label' => 'Single (1)',
                    'settings' => ['maxLength' => 255, 'custom_flag' => true],
                ],
                [
                    'entity_type' => 'content',
                    'name' => 'plain',
                    'type' => 'string',
                    'cardinality' => -1,
                    'cardinality_label' => 'Unlimited (-1)',
                    'settings' => [],
                ],
            ],
            'bundle_names' => ['article'],
            'stats' => [
                'entity_type_count' => 1,
                'bundle_count' => 1,
                'field_storage_count' => 2,
                'field_instance_count' => 2,
            ],
        ];

        $resolver = new SchemaEditPrefillResolver();

        self::assertNull($resolver->resolve([], $model));
        self::assertNull($resolver->resolve(['edit_entity_type' => 'missing'], $model));
        self::assertNull($resolver->resolve(['edit_bundle' => 'malformed_no_dot'], $model));
        self::assertNull($resolver->resolve(['edit_bundle' => 'content.missing'], $model));
        self::assertNull($resolver->resolve(['edit_field_storage' => 'malformed_no_dot'], $model));
        self::assertNull($resolver->resolve(['edit_field_storage' => 'content.missing'], $model));
        self::assertNull($resolver->resolve(['edit_field_instance' => 'content.only_two'], $model));
        self::assertNull($resolver->resolve(['edit_field_instance' => 'content.article.missing'], $model));

        $etPrefill = $resolver->resolve(['edit_entity_type' => 'content'], $model);
        self::assertNotNull($etPrefill);
        self::assertSame('entity_type', $etPrefill['form_key']);
        self::assertSame('Content', $etPrefill['values']['label']);
        self::assertSame('Entity Type "Content" (content)', $etPrefill['meta']['label']);

        $bundlePrefill = $resolver->resolve(['edit_bundle' => 'content.article'], $model);
        self::assertNotNull($bundlePrefill);
        self::assertSame('bundle', $bundlePrefill['form_key']);
        self::assertSame('{{title}}', $bundlePrefill['values']['label_template']);
        self::assertSame('in_review', $bundlePrefill['values']['default_state']);
        self::assertSame('Bundle "Article" (content.article)', $bundlePrefill['meta']['label']);

        $storagePrefill = $resolver->resolve(['edit_field_storage' => 'content.title'], $model);
        self::assertNotNull($storagePrefill);
        self::assertSame('field_storage', $storagePrefill['form_key']);
        self::assertSame('1', $storagePrefill['values']['cardinality']);
        self::assertStringContainsString('"custom_flag": true', is_string($storagePrefill['values']['settings_json']) ? $storagePrefill['values']['settings_json'] : '');

        $emptyStoragePrefill = $resolver->resolve(['edit_field_storage' => 'content.plain'], $model);
        self::assertNotNull($emptyStoragePrefill);
        self::assertSame('', $emptyStoragePrefill['values']['settings_json']);
        self::assertSame('-1', $emptyStoragePrefill['values']['cardinality']);

        $instancePrefill = $resolver->resolve(['edit_field_instance' => 'content.article.title'], $model);
        self::assertNotNull($instancePrefill);
        self::assertSame('field_instance', $instancePrefill['form_key']);
        self::assertSame('5', $instancePrefill['values']['weight']);
        self::assertTrue($instancePrefill['values']['required']);
        self::assertFalse($instancePrefill['values']['api_visible']);
        self::assertStringContainsString('"pattern": "^[A-Z]"', is_string($instancePrefill['values']['constraints_json']) ? $instancePrefill['values']['constraints_json'] : '');

        $emptyInstancePrefill = $resolver->resolve(['edit_field_instance' => 'content.article.plain'], $model);
        self::assertNotNull($emptyInstancePrefill);
        self::assertSame('', $emptyInstancePrefill['values']['constraints_json']);
    }
}
