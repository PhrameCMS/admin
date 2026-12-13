<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Support;

use InvalidArgumentException;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * In-memory PSR-3 channel factory capturing all emitted log records for assertions.
 */
final class RecordingLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    /**
     * @var list<array{
     *     channel: string,
     *     level: string,
     *     message: string,
     *     context: array<mixed>,
     * }>
     */
    public array $records = [];

    /** @var array<string, LoggerInterface> */
    private array $channels = [];

    public function channel(string $channel): LoggerInterface
    {
        if (preg_match(self::CHANNEL_NAME_PATTERN, $channel) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid channel name "%s".', $channel));
        }

        if (!isset($this->channels[$channel])) {
            $factory = $this;
            $this->channels[$channel] = new class ($factory, $channel) extends AbstractLogger {
                public function __construct(
                    private readonly RecordingLoggerChannelFactory $factory,
                    private readonly string $channel,
                ) {}

                /**
                 * @param array<mixed> $context
                 */
                public function log($level, string|Stringable $message, array $context = []): void
                {
                    $this->factory->record(
                        $this->channel,
                        is_scalar($level) || $level instanceof Stringable ? (string) $level : 'unknown',
                        (string) $message,
                        $context,
                    );
                }
            };
        }

        return $this->channels[$channel];
    }

    /**
     * @param array<mixed> $context
     */
    public function record(string $channel, string $level, string $message, array $context): void
    {
        $this->records[] = [
            'channel' => $channel,
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<array{
     *     channel: string,
     *     level: string,
     *     message: string,
     *     context: array<mixed>,
     * }>
     */
    public function recordsForChannel(string $channel): array
    {
        return array_values(array_filter(
            $this->records,
            static fn(array $record): bool => $record['channel'] === $channel,
        ));
    }

    public function clear(): void
    {
        $this->records = [];
    }
}
