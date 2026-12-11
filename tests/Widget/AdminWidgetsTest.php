<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Widget;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Widget\AdminJsonFieldWidget;
use PhrameCms\Admin\Widget\AdminMarkdownFieldWidget;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FieldWidgetResolver;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;

final class AdminWidgetsTest extends TestCase
{
    public function testAdminMarkdownFieldWidgetMatchesOnlyAdminScopedMarkdownTextFields(): void
    {
        $widget = new AdminMarkdownFieldWidget();

        self::assertFalse($widget->supports('text'));
        self::assertSame('textarea', $widget->inputType());
        self::assertNull($widget->template());
        self::assertSame(AdminMarkdownFieldWidget::ITEM_TEMPLATE, $widget->itemTemplate());

        $adminMarkdown = new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: FormModule::ADMIN_SCOPE,
        );
        self::assertTrue($widget->supportsContext($adminMarkdown));

        // Must NOT match site scope, null scope, plain text, or non-text field types
        self::assertFalse($widget->supportsContext(new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: FormModule::SITE_SCOPE,
        )));
        self::assertFalse($widget->supportsContext(new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: null,
        )));
        self::assertFalse($widget->supportsContext(new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'plain_text',
            scope: FormModule::ADMIN_SCOPE,
        )));
        self::assertFalse($widget->supportsContext(new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: null,
            scope: FormModule::ADMIN_SCOPE,
        )));
        self::assertFalse($widget->supportsContext(new FieldWidgetContext(
            fieldName: 'title',
            fieldType: 'string',
            textFormat: 'markdown',
            scope: FormModule::ADMIN_SCOPE,
        )));

        $descriptor = new FormFieldDescriptor('body', 'Body', 'text', 'textarea', textFormat: 'markdown');
        $coercion = $widget->coerce('# Hello', $descriptor, '/fields/body');
        self::assertTrue($coercion->isDelegated());
        self::assertNull($widget->formatForForm('# Hello', $descriptor));
    }

    public function testAdminJsonFieldWidgetMatchesStrictlyAdminScopedJsonFieldTypeAndNeverShadowsCustomObjectWidgets(): void
    {
        $jsonWidget = new AdminJsonFieldWidget();

        self::assertFalse($jsonWidget->supports('json'));
        self::assertSame('json', $jsonWidget->inputType());
        self::assertNull($jsonWidget->template());
        self::assertSame(AdminJsonFieldWidget::ITEM_TEMPLATE, $jsonWidget->itemTemplate());

        $adminJson = new FieldWidgetContext(
            fieldName: 'metadata',
            fieldType: 'json',
            schemaType: 'object',
            scope: FormModule::ADMIN_SCOPE,
        );
        self::assertTrue($jsonWidget->supportsContext($adminJson));

        // Must NOT match site scope, null scope, or non-json field types with object/array schemaType
        self::assertFalse($jsonWidget->supportsContext(new FieldWidgetContext(
            fieldName: 'metadata',
            fieldType: 'json',
            schemaType: 'object',
            scope: FormModule::SITE_SCOPE,
        )));
        self::assertFalse($jsonWidget->supportsContext(new FieldWidgetContext(
            fieldName: 'metadata',
            fieldType: 'json',
            schemaType: 'object',
            scope: null,
        )));
        self::assertFalse($jsonWidget->supportsContext(new FieldWidgetContext(
            fieldName: 'price',
            fieldType: 'money',
            schemaType: 'object',
            scope: FormModule::ADMIN_SCOPE,
        )));
        self::assertFalse($jsonWidget->supportsContext(new FieldWidgetContext(
            fieldName: 'coords',
            fieldType: 'geopoint',
            schemaType: 'array',
            scope: FormModule::ADMIN_SCOPE,
        )));

        // Custom type-only object widget (e.g. money) is NEVER shadowed by AdminJsonFieldWidget
        $moneyWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'money';
            }

            public function inputType(
                ?FieldStorageDefinition $storage = null,
                ?FieldInstanceDefinition $instance = null,
            ): string {
                return 'text';
            }

            public function template(): string
            {
                return '@money/widgets/money.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
            {
                return null;
            }
        };

        $moneyContext = new FieldWidgetContext(
            fieldName: 'price',
            fieldType: 'money',
            schemaType: 'object',
            scope: FormModule::ADMIN_SCOPE,
        );
        self::assertSame($moneyWidget, FieldWidgetResolver::resolve([$jsonWidget, $moneyWidget], $moneyContext));

        // Higher-priority context-aware JSON widget overrides AdminJsonFieldWidget
        $customJsonWidget = new class implements ContextAwareFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return $context->scope === FormModule::ADMIN_SCOPE && $context->fieldType === 'json';
            }

            public function inputType(
                ?FieldStorageDefinition $storage = null,
                ?FieldInstanceDefinition $instance = null,
            ): string {
                return 'json';
            }

            public function template(): string
            {
                return '@acme/json.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
            {
                return null;
            }
        };

        self::assertSame($customJsonWidget, FieldWidgetResolver::resolve([$customJsonWidget, $jsonWidget], $adminJson));

        $descriptor = new FormFieldDescriptor('metadata', 'Metadata', 'json', 'json');
        $coercion = $jsonWidget->coerce('{"a":1}', $descriptor, '/fields/metadata');
        self::assertTrue($coercion->isDelegated());
        self::assertNull($jsonWidget->formatForForm(['a' => 1], $descriptor));
    }
}
