<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\EntityReferenceOptions;

final class EntityReferenceOptionsTest extends TestCase
{
    public function testNamedConstructorsExposeModeOptionsAndHelpText(): void
    {
        $select = EntityReferenceOptions::select(
            options: [['value' => 'ent_1', 'label' => 'Alpha (ent_1)']],
            helpText: 'Select one.',
        );
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $select->mode);
        self::assertSame([['value' => 'ent_1', 'label' => 'Alpha (ent_1)']], $select->options);
        self::assertSame('Select one.', $select->helpText);

        $datalist = EntityReferenceOptions::datalist(
            options: [['value' => 'ent_2', 'label' => 'Beta (ent_2)']],
            helpText: 'Showing first 1 of 200.',
        );
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $datalist->mode);
        self::assertSame([['value' => 'ent_2', 'label' => 'Beta (ent_2)']], $datalist->options);
        self::assertSame('Showing first 1 of 200.', $datalist->helpText);

        $text = EntityReferenceOptions::text('Manual entry.');
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $text->mode);
        self::assertSame([], $text->options);
        self::assertSame('Manual entry.', $text->helpText);
    }

    public function testRejectsInvalidRenderMode(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Invalid entity reference render mode "autocomplete"');

        /** @phpstan-ignore argument.type */
        new EntityReferenceOptions('autocomplete');
    }
}
