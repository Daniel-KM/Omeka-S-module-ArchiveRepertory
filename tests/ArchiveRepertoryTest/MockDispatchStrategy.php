<?php declare(strict_types=1);

namespace ArchiveRepertoryTest;

use Omeka\Entity\Job;
use Omeka\Job\DispatchStrategy\StrategyInterface;

/**
 * Record the dispatched jobs without running them.
 */
class MockDispatchStrategy implements StrategyInterface
{
    /**
     * @var int[]
     */
    public static $jobIds = [];

    public function send(Job $job)
    {
        self::$jobIds[] = $job->getId();
    }
}
