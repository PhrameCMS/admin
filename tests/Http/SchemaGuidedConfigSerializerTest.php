<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\SchemaGuidedConfigSerializer;

final class SchemaGuidedConfigSerializerTest extends TestCase
{
    public function testBuildsStorageSettingsForAllGuidedFieldTypes(): void
    {
        $serializer = new SchemaGuidedConfigSerializer();

        // text
        self::assertSame(
            ['format' => 'markdown'],
            $serializer->buildStorageSettings('text', ['guided_text_format' => 'markdown'], null),
        );
        self::assertSame(
            'Text format must be one of: plain, markdown, html.',
            $serializer->buildStorageSettings('text', ['guided_text_format' => 'rtf'], null),
        );

        // entity_reference with comma/newline bundles and deduplication
        self::assertSame(
            ['target_entity_type' => 'taxonomy', 'target_bundles' => ['category', 'tag']],
            $serializer->buildStorageSettings(
                'entity_reference',
                [
                    'guided_target_entity_type' => 'taxonomy',
                    'guided_target_bundles' => "category, tag\ncategory",
                ],
                null,
            ),
        );
        self::assertSame(
            ['target_bundles' => ['a', 'b']],
            $serializer->buildStorageSettings(
                'entity_reference',
                ['guided_target_bundles' => [' a ', '', 'b', 'a']],
                null,
            ),
        );

        // string with maxLength + enum merged over advanced JSON
        self::assertSame(
            ['pattern' => '^[a-z]+$', 'maxLength' => 80, 'enum' => ['alpha', 'beta']],
            $serializer->buildStorageSettings(
                'string',
                [
                    'guided_max_length' => '80',
                    'guided_allowed_values' => "alpha\n\nbeta\nalpha",
                ],
                ['pattern' => '^[a-z]+$'],
            ),
        );
        self::assertSame(
            'Max Length must be a non-negative integer.',
            $serializer->buildStorageSettings('string', ['guided_max_length' => '-5'], null),
        );

        // integer bounds
        self::assertSame(
            ['minimum' => -10, 'maximum' => 100],
            $serializer->buildStorageSettings('integer', ['guided_min' => '-10', 'guided_max' => '100'], null),
        );
        self::assertSame(
            'Minimum bound for an integer field must be a whole number.',
            $serializer->buildStorageSettings('integer', ['guided_min' => '1.5'], null),
        );
        self::assertSame(
            'Minimum bound cannot exceed Maximum bound.',
            $serializer->buildStorageSettings('integer', ['guided_min' => '20', 'guided_max' => '10'], null),
        );

        // float bounds
        self::assertSame(
            ['minimum' => 0.5, 'maximum' => 10],
            $serializer->buildStorageSettings('float', ['guided_min' => '0.5', 'guided_max' => '10'], null),
        );
        self::assertSame(
            'Maximum bound for a float field must be a valid number.',
            $serializer->buildStorageSettings('float', ['guided_max' => 'not-a-number'], null),
        );

        // empty returns null
        self::assertNull($serializer->buildStorageSettings('boolean', [], null));
    }

    public function testBuildsInstanceConstraintsAndOneStepConfigs(): void
    {
        $serializer = new SchemaGuidedConfigSerializer();

        self::assertSame(
            ['target_bundles' => ['article', 'page']],
            $serializer->buildInstanceConstraints(
                'entity_reference',
                ['guided_target_bundles' => 'article, page'],
                null,
            ),
        );
        self::assertSame(
            ['format' => 'plain'],
            $serializer->buildInstanceConstraints('text', ['guided_text_format' => 'plain'], null),
        );
        self::assertSame(
            'Text format must be one of: plain, markdown, html.',
            $serializer->buildInstanceConstraints('text', ['guided_text_format' => 'xml'], null),
        );
        self::assertSame(
            ['maxLength' => 140, 'enum' => ['low', 'high']],
            $serializer->buildInstanceConstraints(
                'string',
                ['guided_max_length' => '140', 'guided_allowed_values' => "low\nhigh"],
                null,
            ),
        );
        self::assertSame(
            ['minimum' => 1, 'maximum' => 5],
            $serializer->buildInstanceConstraints('integer', ['guided_min' => '1', 'guided_max' => '5'], null),
        );

        // 1-step config puts text format & entity_reference targets into storage settings, string/numeric into constraints
        $textOneStep = $serializer->buildOneStepConfig('text', ['guided_text_format' => 'markdown'], null, ['minLength' => 10]);
        self::assertSame(['settings' => ['format' => 'markdown'], 'constraints' => ['minLength' => 10]], $textOneStep);

        $refOneStep = $serializer->buildOneStepConfig(
            'entity_reference',
            ['guided_target_entity_type' => 'taxonomy', 'guided_target_bundles' => 'category'],
            null,
            null,
        );
        self::assertSame(
            ['settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['category']], 'constraints' => null],
            $refOneStep,
        );

        $stringOneStep = $serializer->buildOneStepConfig(
            'string',
            ['guided_max_length' => '64', 'guided_allowed_values' => "a\nb"],
            null,
            null,
        );
        self::assertSame(
            ['settings' => null, 'constraints' => ['maxLength' => 64, 'enum' => ['a', 'b']]],
            $stringOneStep,
        );

        $intOneStep = $serializer->buildOneStepConfig(
            'integer',
            ['guided_min' => '0', 'guided_max' => '10'],
            null,
            null,
        );
        self::assertSame(
            ['settings' => null, 'constraints' => ['minimum' => 0, 'maximum' => 10]],
            $intOneStep,
        );
    }

    public function testExtractsAndCollectsGuidedFormValues(): void
    {
        $serializer = new SchemaGuidedConfigSerializer();

        $extracted = $serializer->extractGuidedFormValues([
            'format' => 'markdown',
            'target_entity_type' => 'taxonomy',
            'target_bundles' => ['category', 'tag'],
            'maxLength' => 120,
            'enum' => ['draft', 'featured'],
            'minimum' => 1,
            'maximum' => 99.5,
        ]);

        self::assertSame([
            'guided_text_format' => 'markdown',
            'guided_target_entity_type' => 'taxonomy',
            'guided_target_bundles' => 'category, tag',
            'guided_max_length' => '120',
            'guided_allowed_values' => "draft\nfeatured",
            'guided_min' => '1',
            'guided_max' => '99.5',
        ], $extracted);

        $collected = $serializer->collectSubmittedGuidedValues([
            'guided_text_format' => ' plain ',
            'guided_target_entity_type' => ' content ',
            'guided_target_bundles' => ['article', 'page'],
            'guided_max_length' => '255',
            'guided_allowed_values' => " one \n two ",
            'guided_min' => '0',
            'guided_max' => '10',
        ]);

        self::assertSame('plain', $collected['guided_text_format']);
        self::assertSame('content', $collected['guided_target_entity_type']);
        self::assertSame('article, page', $collected['guided_target_bundles']);
        self::assertSame('255', $collected['guided_max_length']);
        self::assertSame("one \n two", $collected['guided_allowed_values']);
        self::assertSame('0', $collected['guided_min']);
        self::assertSame('10', $collected['guided_max']);
    }

    public function testStripsGuidedKeysWhilePreservingNonGuidedAdvancedJsonKeys(): void
    {
        $serializer = new SchemaGuidedConfigSerializer();

        self::assertSame(
            ['minLength' => 3, 'pattern' => '^[A-Z]+$'],
            $serializer->stripGuidedKeys('string', [
                'minLength' => 3,
                'maxLength' => 160,
                'enum' => ['A', 'B'],
                'pattern' => '^[A-Z]+$',
            ], isStorage: false),
        );
        self::assertSame(
            ['minLength' => 5],
            $serializer->stripGuidedKeys('text', ['format' => 'markdown', 'minLength' => 5], isStorage: true),
        );
        self::assertSame(
            ['custom' => true],
            $serializer->stripGuidedKeys('entity_reference', [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
                'custom' => true,
            ], isStorage: true),
        );
        self::assertSame(
            ['target_entity_type' => 'taxonomy'],
            $serializer->stripGuidedKeys('entity_reference', [
                'target_entity_type' => 'taxonomy',
                'target_bundles' => ['category'],
            ], isStorage: false),
        );
        self::assertSame(
            ['unique' => true],
            $serializer->stripGuidedKeys('integer', ['minimum' => 1, 'maximum' => 10, 'unique' => true], isStorage: false),
        );
        self::assertSame(
            ['unique' => false],
            $serializer->stripGuidedKeys('float', ['minimum' => 0.5, 'maximum' => 9.5, 'unique' => false], isStorage: false),
        );
    }
}
