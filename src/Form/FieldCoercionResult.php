<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Core\Schema\ValidationError;

final readonly class FieldCoercionResult
{
    /**
     * @param list<ValidationError> $errors
     */
    private function __construct(
        public mixed $value,
        public bool $hasValue,
        public array $errors,
    ) {}

    public static function value(mixed $value): self
    {
        return new self(value: $value, hasValue: true, errors: []);
    }

    public static function empty(): self
    {
        return new self(value: null, hasValue: false, errors: []);
    }

    /**
     * @param list<ValidationError> $errors
     *
     * @throws AdminException
     */
    public static function errors(array $errors): self
    {
        if ($errors === []) {
            throw new AdminException('FieldCoercionResult::errors() must contain at least one ValidationError.');
        }

        return new self(value: null, hasValue: false, errors: $errors);
    }

    public function isEmpty(): bool
    {
        return !$this->hasValue && $this->errors === [];
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
