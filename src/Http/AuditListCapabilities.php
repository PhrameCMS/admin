<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

final readonly class AuditListCapabilities
{
    public function __construct(
        public bool $actorType = false,
        public bool $success = false,
        public bool $correlationId = false,
        public bool $excludeOperations = false,
        public bool $offset = false,
    ) {}
}
