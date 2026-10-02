<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use Yespo\Cdp\Model\Contact\BulkSyncService;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class SyncCustomersCommand
 * @package Yespo\Cdp\Console\Command
 */
class SyncCustomersCommand extends Command
{
    private const OPTION_BATCH_SIZE = 'batch-size';
    private const COMMAND_NAME      = 'yespo:sync:customers';

    /**
     * SyncCustomersCommand constructor.
     * @param BulkSyncService $bulkSyncService
     */
    public function __construct(
        private readonly BulkSyncService $bulkSyncService
    ) {
        parent::__construct();
    }

    /**
     * @return void
     */
    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Bulk-sync the existing customer base to Yespo CDP')
            ->addOption(
                self::OPTION_BATCH_SIZE,
                null,
                InputOption::VALUE_OPTIONAL,
                'Customers per Yespo API request (default: admin-configured batch size)'
            );
        parent::configure();
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws LocalizedException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $batchSizeOption = $input->getOption(self::OPTION_BATCH_SIZE);
        $batchSize       = $batchSizeOption !== null && (int) $batchSizeOption > 0 ? (int) $batchSizeOption : null;

        $result = $this->bulkSyncService->run($batchSize);

        switch ($result['status']) {
            case 'not-connected':
                $output->writeln('<error>Connect the integration first.</error>');
                return Cli::RETURN_FAILURE;
            case 'empty':
                $output->writeln('<info>No customers to sync.</info>');
                return Cli::RETURN_SUCCESS;
            case 'failed':
                $message = $result['error'] !== null ? $result['error']->getMessage() : 'The contact sync could not be started.';
                $output->writeln('<error>' . $message . '</error>');
                return Cli::RETURN_FAILURE;
            default:
                $output->writeln(sprintf(
                    '<info>Sync started (session %s, %d customers). Check the Contact Sync stats table in admin for progress.</info>',
                    (string) $result['sessionId'],
                    $result['total']
                ));
                return Cli::RETURN_SUCCESS;
        }
    }
}
