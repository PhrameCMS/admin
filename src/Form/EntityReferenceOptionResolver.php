<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;

/**
 * Resolves bounded target entity options for entity_reference form fields strictly via OperationBus,
 * falling back cleanly to manual text input when RBAC denies target bundle reads or to text+datalist
 * suggestions when the target population exceeds the inline dropdown cap.
 */
final readonly class EntityReferenceOptionResolver
{
    public const int DEFAULT_MAX_INLINE_OPTIONS = 100;
    public const int MAX_ALLOWED_INLINE_OPTIONS = 500;

    /**
     * @throws AdminException
     */
    public function __construct(
        private OperationBus $operationBus,
        private int $maxInlineOptions = self::DEFAULT_MAX_INLINE_OPTIONS,
    ) {
        if ($maxInlineOptions < 1 || $maxInlineOptions > self::MAX_ALLOWED_INLINE_OPTIONS) {
            throw new AdminException(sprintf(
                'Entity reference maxInlineOptions must be between 1 and %d, got %d.',
                self::MAX_ALLOWED_INLINE_OPTIONS,
                $maxInlineOptions,
            ));
        }
    }

    /**
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, EntityReferenceOptions>
     */
    public function resolveForDescriptors(array $descriptors, ExecutionContext $context): array
    {
        $resolved = [];
        /** @var array<string, EntityReferenceOptions> $cache */
        $cache = [];

        foreach ($descriptors as $descriptor) {
            if ($descriptor->fieldType !== 'entity_reference') {
                continue;
            }

            if ($descriptor->targetEntityType === null) {
                $resolved[$descriptor->name] = EntityReferenceOptions::text();
                continue;
            }

            $cacheKey = self::cacheKey($descriptor->targetEntityType, $descriptor->targetBundles);
            if (!array_key_exists($cacheKey, $cache)) {
                $cache[$cacheKey] = $this->resolveTarget(
                    targetEntityType: $descriptor->targetEntityType,
                    targetBundles: $descriptor->targetBundles,
                    context: $context,
                );
            }

            $resolved[$descriptor->name] = $cache[$cacheKey];
        }

        return $resolved;
    }

    /**
     * @param list<string> $targetBundles
     */
    private function resolveTarget(
        string $targetEntityType,
        array $targetBundles,
        ExecutionContext $context,
    ): EntityReferenceOptions {
        $bundles = $targetBundles;

        if ($bundles === []) {
            $discovered = $this->discoverBundlesForEntityType($targetEntityType, $context);
            if ($discovered instanceof EntityReferenceOptions) {
                return $discovered;
            }

            $bundles = $discovered;
        }

        if ($bundles === []) {
            return EntityReferenceOptions::text(self::targetHelpText($targetEntityType, $targetBundles));
        }

        /** @var array<string, string> $optionsById */
        $optionsById = [];
        $totalCount = 0;
        $exceedsCap = false;
        $truncated = false;
        $remaining = $this->maxInlineOptions;

        foreach ($bundles as $targetBundle) {
            if ($exceedsCap && $remaining <= 0) {
                $truncated = true;
                break;
            }

            $limit = $remaining > 0 ? $remaining : 1;

            try {
                $result = $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.list',
                    input: [
                        'entity_type' => $targetEntityType,
                        'bundle' => $targetBundle,
                        'sort' => [
                            ['field' => 'updated_at', 'direction' => 'desc'],
                        ],
                        'limit' => $limit,
                        'offset' => 0,
                    ],
                    context: $context,
                ));
            } catch (AuthorizationException) {
                return EntityReferenceOptions::text(self::rbacHelpText($targetEntityType, $targetBundles));
            } catch (EntityNotFoundException|ValidationException|EntityException) {
                return EntityReferenceOptions::text(self::targetHelpText($targetEntityType, $targetBundles));
            }

            $bundleTotal = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
            $rawItems = is_array($result->data['items'] ?? null) ? $result->data['items'] : [];

            $totalCount += $bundleTotal;
            if ($totalCount > $this->maxInlineOptions) {
                $exceedsCap = true;
            }

            if ($remaining <= 0) {
                continue;
            }

            foreach ($rawItems as $rawItem) {
                if (!is_array($rawItem)) {
                    continue;
                }

                $id = is_string($rawItem['id'] ?? null) ? trim($rawItem['id']) : '';
                if ($id === '' || isset($optionsById[$id])) {
                    continue;
                }

                $fields = is_array($rawItem['fields'] ?? null) ? $rawItem['fields'] : [];
                $optionsById[$id] = self::resolveDisplayLabel($rawItem, $fields, $id);

                $remaining--;
                if ($remaining <= 0) {
                    break;
                }
            }
        }

        /** @var array<string, int> $labelCounts */
        $labelCounts = [];
        foreach ($optionsById as $displayLabel) {
            $normalizedLabel = mb_strtolower(trim($displayLabel), 'UTF-8');
            $labelCounts[$normalizedLabel] = ($labelCounts[$normalizedLabel] ?? 0) + 1;
        }

        $options = [];
        foreach ($optionsById as $id => $displayLabel) {
            $normalizedLabel = mb_strtolower(trim($displayLabel), 'UTF-8');
            $label = ($displayLabel !== $id && ($labelCounts[$normalizedLabel] ?? 0) > 1)
                ? sprintf('%s (%s)', $displayLabel, $id)
                : $displayLabel;

            $options[] = [
                'value' => $id,
                'label' => $label,
            ];
        }

        usort(
            $options,
            static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']) ?: strcmp($a['value'], $b['value']),
        );

        if ($exceedsCap) {
            return EntityReferenceOptions::datalist(
                options: $options,
                helpText: sprintf(
                    'Showing %d of %d%s %s targets. Enter an entity ID directly or select a suggestion.',
                    count($options),
                    $totalCount,
                    $truncated ? '+' : '',
                    self::formatTargetSummary($targetEntityType, $targetBundles),
                ),
            );
        }

        return EntityReferenceOptions::select(options: $options);
    }

    /**
     * @return list<string>|EntityReferenceOptions
     */
    private function discoverBundlesForEntityType(
        string $targetEntityType,
        ExecutionContext $context,
    ): array|EntityReferenceOptions {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [
                    'entity_type' => $targetEntityType,
                ],
                context: $context,
            ));
        } catch (AuthorizationException) {
            return EntityReferenceOptions::text(self::rbacHelpText($targetEntityType, []));
        } catch (EntityNotFoundException|ValidationException|EntityException) {
            return EntityReferenceOptions::text(self::targetHelpText($targetEntityType, []));
        }

        $schemas = $result->data['schemas'] ?? null;
        $entityTypeSchemas = is_array($schemas) && is_array($schemas[$targetEntityType] ?? null)
            ? $schemas[$targetEntityType]
            : [];

        $bundles = [];
        foreach (array_keys($entityTypeSchemas) as $bundleId) {
            if (is_string($bundleId) && $bundleId !== '') {
                $bundles[] = $bundleId;
            }
        }

        sort($bundles);

        return $bundles;
    }

    /**
     * @param array<array-key, mixed> $rawEntity
     * @param array<array-key, mixed> $fields
     */
    private static function resolveDisplayLabel(array $rawEntity, array $fields, string $fallback): string
    {
        $displayLabel = $rawEntity['displayLabel'] ?? null;
        if (is_string($displayLabel) && trim($displayLabel) !== '') {
            return $displayLabel;
        }

        foreach (['title', 'name', 'label', 'slug'] as $candidate) {
            $value = $fields[$candidate] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return $fallback;
    }

    /**
     * @param list<string> $targetBundles
     */
    private static function cacheKey(string $targetEntityType, array $targetBundles): string
    {
        $sorted = $targetBundles;
        sort($sorted);

        return $targetEntityType . "\0" . implode("\0", $sorted);
    }

    /**
     * @param list<string> $targetBundles
     */
    private static function formatTargetSummary(string $targetEntityType, array $targetBundles): string
    {
        if ($targetBundles === []) {
            return $targetEntityType;
        }

        return sprintf('%s (%s)', $targetEntityType, implode(', ', $targetBundles));
    }

    /**
     * @param list<string> $targetBundles
     */
    private static function rbacHelpText(string $targetEntityType, array $targetBundles): string
    {
        return sprintf(
            'Enter target %s entity ID manually (read permission required for dropdown options).',
            self::formatTargetSummary($targetEntityType, $targetBundles),
        );
    }

    /**
     * @param list<string> $targetBundles
     */
    private static function targetHelpText(string $targetEntityType, array $targetBundles): string
    {
        return sprintf(
            'Target: %s.',
            self::formatTargetSummary($targetEntityType, $targetBundles),
        );
    }
}
