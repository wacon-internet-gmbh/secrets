<?php

declare(strict_types=1);

namespace WACON\Secrets\Domain\Model;

/**
 * This file is part of the "Secrets" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * (c) 2024 Kerstin Schmitt <info@wacon.de>, WACON Internet GmbH
 */

/**
 * Secrets
 */
class Secrets extends \TYPO3\CMS\Extbase\DomainObject\AbstractEntity
{
    /**
     * Encrypted secret (plaintext only while the form data is being processed)
     */
    protected string $secret = '';

    /**
     * Expiry as unix timestamp (0 = no explicit expiry). Mapped to the "endtime" enable field,
     * so expired secrets are no longer found in the frontend.
     */
    protected int $endtime = 0;

    public function getEndtime(): int
    {
        return $this->endtime;
    }

    public function setEndtime(int $endtime): void
    {
        $this->endtime = $endtime;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function setSecret(string $secret): void
    {
        $this->secret = $secret;
    }
}
