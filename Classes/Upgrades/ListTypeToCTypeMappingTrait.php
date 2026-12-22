<?php

declare(strict_types=1);

namespace WACON\Secrets\Upgrades;

/**
 * Shared configuration of the upgrade wizards for TYPO3 v13 and v14
 */
trait ListTypeToCTypeMappingTrait
{
    protected function getListTypeToCTypeMapping(): array
    {
        return [
            'secrets_create' => 'secrets_create',
            'secrets_show' => 'secrets_show',
        ];
    }

    public function getTitle(): string
    {
        return 'Migrates Secrets plugins';
    }

    public function getDescription(): string
    {
        return 'Migrates secrets_create, secrets_show from list_type to CType.';
    }
}
