<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Admin\Form\FieldWidgetContext;
use PhrameCms\Admin\Form\FieldWidgetResolver;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final class FieldWidgetResolverTest extends TestCase
{
    public function testContextAwareWidgetTakesPrecedenceOverTypeOnlyFallbackRegardlessOfOrder(): void
    {
        $legacyRefWidget = self::createLegacyWidget('entity_reference', '@legacy/ref.html.twig');
        $mediaPickerWidget = self::createContextAwareWidget(
            supportsLegacy: false,
            matchesContext: static fn(FieldWidgetContext $ctx): bool => $ctx->fieldType === 'entity_reference' && $ctx->targetEntityType === 'media',
            template: '@media/widgets/media_picker.html.twig',
        );

        $mediaContext = new FieldWidgetContext(
            fieldName: 'hero_image',
            fieldType: 'entity_reference',
            targetEntityType: 'media',
            targetBundles: ['image'],
        );
        $taxonomyContext = new FieldWidgetContext(
            fieldName: 'category',
            fieldType: 'entity_reference',
            targetEntityType: 'taxonomy',
            targetBundles: ['category'],
        );

        // Even when legacy widget is registered BEFORE context-aware widget, context-aware wins on match
        self::assertSame(
            $mediaPickerWidget,
            FieldWidgetResolver::resolve([$legacyRefWidget, $mediaPickerWidget], $mediaContext),
        );

        // Non-matching context falls back cleanly to legacy type-only widget
        self::assertSame(
            $legacyRefWidget,
            FieldWidgetResolver::resolve([$legacyRefWidget, $mediaPickerWidget], $taxonomyContext),
        );
    }

    public function testContextAwareWidgetDoesNotFallBackToSupportsWhenContextDoesNotMatch(): void
    {
        // Even if a ContextAwareFieldFormWidgetInterface mistakenly returns true from supports(),
        // supportsContext() is authoritative and MUST NOT hijack unrelated fields.
        $strictContextWidget = self::createContextAwareWidget(
            supportsLegacy: true,
            matchesContext: static fn(FieldWidgetContext $ctx): bool => $ctx->fieldType === 'entity_reference' && $ctx->targetEntityType === 'media',
            template: '@media/widgets/media_picker.html.twig',
        );

        $taxonomyContext = new FieldWidgetContext(
            fieldName: 'category',
            fieldType: 'entity_reference',
            targetEntityType: 'taxonomy',
        );

        self::assertNull(FieldWidgetResolver::resolve([$strictContextWidget], $taxonomyContext));
    }

    public function testPreservesPriorityOrderWithinContextAwareAndLegacyTiers(): void
    {
        $highContextWidget = self::createContextAwareWidget(
            supportsLegacy: false,
            matchesContext: static fn(FieldWidgetContext $ctx): bool => $ctx->fieldType === 'entity_reference' && $ctx->targetEntityType === 'media',
            template: '@custom/high_media.html.twig',
        );
        $lowContextWidget = self::createContextAwareWidget(
            supportsLegacy: false,
            matchesContext: static fn(FieldWidgetContext $ctx): bool => $ctx->fieldType === 'entity_reference' && $ctx->targetEntityType === 'media',
            template: '@media/low_media.html.twig',
        );
        $highLegacyWidget = self::createLegacyWidget('entity_reference', '@custom/high_ref.html.twig');
        $lowLegacyWidget = self::createLegacyWidget('entity_reference', '@legacy/low_ref.html.twig');

        $widgets = [$highLegacyWidget, $lowLegacyWidget, $highContextWidget, $lowContextWidget];

        $mediaContext = new FieldWidgetContext('hero', 'entity_reference', targetEntityType: 'media');
        $taxonomyContext = new FieldWidgetContext('category', 'entity_reference', targetEntityType: 'taxonomy');
        $stringContext = new FieldWidgetContext('title', 'string');

        self::assertSame($highContextWidget, FieldWidgetResolver::resolve($widgets, $mediaContext));
        self::assertSame($highLegacyWidget, FieldWidgetResolver::resolve($widgets, $taxonomyContext));
        self::assertNull(FieldWidgetResolver::resolve($widgets, $stringContext));
    }

    private static function createLegacyWidget(string $fieldType, ?string $template): FieldFormWidgetInterface
    {
        return new class ($fieldType, $template) implements FieldFormWidgetInterface {
            public function __construct(
                private readonly string $fieldType,
                private readonly ?string $template,
            ) {}

            public function supports(string $fieldType): bool
            {
                return $fieldType === $this->fieldType;
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): ?string
            {
                return $this->template;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return '';
            }
        };
    }

    /**
     * @param callable(FieldWidgetContext): bool $matchesContext
     */
    private static function createContextAwareWidget(
        bool $supportsLegacy,
        callable $matchesContext,
        ?string $template,
    ): ContextAwareFieldFormWidgetInterface {
        return new class ($supportsLegacy, $matchesContext, $template) implements ContextAwareFieldFormWidgetInterface {
            /**
             * @param callable(FieldWidgetContext): bool $matchesContext
             */
            public function __construct(
                private readonly bool $supportsLegacy,
                private readonly mixed $matchesContext,
                private readonly ?string $template,
            ) {}

            public function supports(string $fieldType): bool
            {
                return $this->supportsLegacy;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return ($this->matchesContext)($context);
            }

            public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string
            {
                return 'text';
            }

            public function template(): ?string
            {
                return $this->template;
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::empty();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return '';
            }
        };
    }
}
