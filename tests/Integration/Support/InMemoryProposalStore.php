<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration\Support;

final class InMemoryProposalStore
{
    /**
     * @param array<string, array<string, mixed>> $proposals
     */
    public function __construct(
        public array $proposals = [],
    ) {}
}
