<?php

declare(strict_types=1);

namespace PhrameCms\Admin\View;

use PhrameCms\Form\FormModule;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;

/**
 * Registers Admin-scoped Twig presentation filters via {@see TemplateFilterProviderInterface}.
 *
 * Scoped exclusively to {@see FormModule::ADMIN_SCOPE} so Admin presentation filters
 * never leak into public site renderers.
 */
final readonly class AdminPresenterFilterProvider implements TemplateFilterProviderInterface
{
    /**
     * @return list<TemplateFilterDefinition>
     */
    public function filters(): array
    {
        $scopes = [FormModule::ADMIN_SCOPE];

        return [
            new TemplateFilterDefinition(
                name: 'admin_state',
                callable: static fn(mixed $value): string => is_string($value)
                    ? AdminPresenter::workflowStateLabel($value)
                    : '',
                isSafeHtml: false,
                scopes: $scopes,
            ),
            new TemplateFilterDefinition(
                name: 'admin_transition_verb',
                callable: static fn(mixed $value): string => is_string($value)
                    ? AdminPresenter::workflowTransitionVerb($value)
                    : '',
                isSafeHtml: false,
                scopes: $scopes,
            ),
            new TemplateFilterDefinition(
                name: 'admin_enum_label',
                callable: static fn(mixed $value): string => is_string($value)
                    ? AdminPresenter::humanizeEnumValue($value)
                    : '',
                isSafeHtml: false,
                scopes: $scopes,
            ),
            new TemplateFilterDefinition(
                name: 'admin_time_text',
                callable: static fn(mixed $value): string => AdminPresenter::formatTimestamp(
                    is_string($value) ? $value : null,
                ),
                isSafeHtml: false,
                scopes: $scopes,
            ),
            new TemplateFilterDefinition(
                name: 'admin_time',
                callable: static fn(mixed $value): string => AdminPresenter::formatTimestampHtml(
                    is_string($value) ? $value : null,
                ),
                isSafeHtml: true,
                scopes: $scopes,
            ),
        ];
    }
}
