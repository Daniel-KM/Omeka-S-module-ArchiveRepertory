<?php declare(strict_types=1);

namespace ArchiveRepertory\Job;

use Common\Stdlib\PsrMessage;
use Omeka\Job\AbstractJob;

class MoveItemFiles extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $logger = $services->get('Omeka\Logger');
        $itemId = (int) $this->getArg('item_id');

        $count = $services->get('ModuleManager')->getModule('ArchiveRepertory')
            ->moveItemFilesInJob($itemId);
        if ($count === null) {
            $logger->err(new PsrMessage(
                'The files of item #{item_id} are moved by another process: save it later to move its files.', // @translate
                ['item_id' => $itemId]
            ));
            return;
        }

        $logger->notice(new PsrMessage(
            'The files of {count} media of item #{item_id} were moved.', // @translate
            ['count' => $count, 'item_id' => $itemId]
        ));
    }
}
