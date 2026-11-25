<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration\Support;

use PhrameCms\Core\Exception\CoreException;

/**
 * Mirrors PhrameCms\Proposal\Exception\ProposalConflictException shape without requiring phramecms/proposal.
 */
final class TestProposalConflictException extends CoreException
{
    /**
     * @param array<array-key, mixed>|null $freshDiff
     */
    public function __construct(
        public readonly string $proposalId,
        public readonly ?string $expectedBeforeHash,
        public readonly ?string $actualBeforeHash,
        public readonly ?array $freshDiff = null,
    ) {
        parent::__construct(sprintf(
            'Proposal "%s" conflicts with current state (expected beforeHash "%s", actual "%s").',
            $proposalId,
            $expectedBeforeHash ?? 'null',
            $actualBeforeHash ?? 'null',
        ));
    }
}
