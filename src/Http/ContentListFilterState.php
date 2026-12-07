<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Entity\Workflow\WorkflowState;

/**
 * Immutable resolved filter state for the admin content list view.
 */
final readonly class ContentListFilterState
{
    /**
     * @param list<array{
     *     name: string,
     *     label: string,
     *     kind: 'enum'|'entity_reference'|'boolean',
     *     mode: 'select'|'datalist'|'text',
     *     value: string,
     *     options: list<array{value: string, label: string}>,
     *     help_text: ?string,
     * }> $fieldFilters
     * @param array<string, string> $activeQueryFilters
     * @param array<string, mixed> $entityListFilters
     */
    public function __construct(
        public ?string $searchFieldName,
        public ?string $searchFieldLabel,
        public string $searchQuery,
        public array $fieldFilters,
        public array $activeQueryFilters,
        public array $entityListFilters,
    ) {}

    public function hasFilterControls(): bool
    {
        return $this->searchFieldName !== null || $this->fieldFilters !== [];
    }

    public function hasActiveFilters(?WorkflowState $stateFilter): bool
    {
        return $stateFilter !== null
            || $this->searchQuery !== ''
            || $this->activeQueryFilters !== [];
    }

    /**
     * Builds a content list URL preserving active keyword, field filters, state, sort, limit, and optional offset/extra params.
     *
     * @param array<string, string|int> $extraParams
     */
    public function buildListUrl(
        string $basePath,
        ?string $state,
        int $limit,
        ?int $offset = null,
        array $extraParams = [],
        ?string $sort = null,
        ?string $dir = null,
    ): string {
        /** @var array<string, mixed> $params */
        $params = [];

        if ($state !== null && $state !== '') {
            $params['state'] = $state;
        }

        if ($this->searchQuery !== '') {
            $params['q'] = $this->searchQuery;
        }

        if ($this->activeQueryFilters !== []) {
            $params['filter'] = $this->activeQueryFilters;
        }

        if ($sort !== null && $sort !== '' && $dir !== null && $dir !== '') {
            if (!($sort === 'updated' && $dir === 'desc')) {
                $params['sort'] = $sort;
                $params['dir'] = $dir;
            }
        }

        $params['limit'] = $limit;

        if ($offset !== null) {
            $params['offset'] = $offset;
        }

        foreach ($extraParams as $key => $value) {
            $params[$key] = $value;
        }

        return $basePath . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
