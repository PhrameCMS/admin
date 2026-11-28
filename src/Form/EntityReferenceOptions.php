<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use PhrameCms\Admin\Exception\AdminException;

final readonly class EntityReferenceOptions
{
    public const string MODE_SELECT = 'select';
    public const string MODE_DATALIST = 'datalist';
    public const string MODE_TEXT = 'text';

    /** @var list<string> */
    public const array MODES = [
        self::MODE_SELECT,
        self::MODE_DATALIST,
        self::MODE_TEXT,
    ];

    /**
     * @param 'select'|'datalist'|'text' $mode
     * @param list<array{value: string, label: string}> $options
     *
     * @throws AdminException
     */
    public function __construct(
        public string $mode,
        public array $options = [],
        public ?string $helpText = null,
    ) {
        if (!in_array($mode, self::MODES, true)) {
            throw new AdminException(sprintf(
                'Invalid entity reference render mode "%s". Allowed modes: %s.',
                $mode,
                implode(', ', self::MODES),
            ));
        }
    }

    /**
     * @param list<array{value: string, label: string}> $options
     */
    public static function select(array $options, ?string $helpText = null): self
    {
        return new self(
            mode: self::MODE_SELECT,
            options: $options,
            helpText: $helpText,
        );
    }

    /**
     * @param list<array{value: string, label: string}> $options
     */
    public static function datalist(array $options, ?string $helpText = null): self
    {
        return new self(
            mode: self::MODE_DATALIST,
            options: $options,
            helpText: $helpText,
        );
    }

    public static function text(?string $helpText = null): self
    {
        return new self(
            mode: self::MODE_TEXT,
            options: [],
            helpText: $helpText,
        );
    }
}
