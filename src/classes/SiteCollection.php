<?php

namespace Programster\CertbotWrapper;

use Programster\Collections\AbstractReadonlyCollection;

/**
 * @extends AbstractReadonlyCollection<Site>
 */
final readonly class SiteCollection extends AbstractReadonlyCollection
{
    public function __construct(Site ...$sites)
    {
        parent::__construct(...$sites);
    }
}
