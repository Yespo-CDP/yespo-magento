<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Console\Command;

use Magento\Framework\Exception\NoSuchEntityException;
use Yespo\Cdp\Model\Order\OrderBulkSyncService;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command that sends orders to Yespo.
 */
class SyncOrdersCommand extends Command
{
    private const OPTION_BATCH_SIZE = 'batch-size';
    private const OPTION_FROM_DATE  = 'from-date';
    private const COMMAND_NAME      = 'yespo:sync:orders';

    /**
     * @param OrderBulkSyncService $orderBulkSyncService
     */
    public function __construct(
        private readonly OrderBulkSyncService $orderBulkSyncService
    ) {
        parent::__construct();
    }

    /**
     * @return void
     */
    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Bulk-sync the existing order history to Yespo CDP')
            ->addOption(
                self::OPTION_BATCH_SIZE,
                null,
                InputOption::VALUE_OPTIONAL,
                'Orders per Yespo API request (default: admin-configured batch size)'
            )
            ->addOption(
                self::OPTION_FROM_DATE,
                null,
                InputOption::VALUE_OPTIONAL,
                'Only sync orders created on/after this date (Y-m-d, UTC). Default: full order history.'
            );
        parent::configure();
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws NoSuchEntityException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $batchSizeOption = $input->getOption(self::OPTION_BATCH_SIZE);
        $batchSize       = $batchSizeOption !== null && (int) $batchSizeOption > 0 ? (int) $batchSizeOption : null;
        $fromDateOption  = $input->getOption(self::OPTION_FROM_DATE);
        $fromDate        = is_string($fromDateOption) && $fromDateOption !== '' ? $fromDateOption : null;
        if ($fromDate !== null && !$this->isValidDate($fromDate)) {
            $output->writeln('<error>--from-date must be a date in Y-m-d format.</error>');
            return Cli::RETURN_FAILURE;
        }

        $result = $this->orderBulkSyncService->run($batchSize, $fromDate);

        switch ($result['status']) {
            case 'not-connected':
                $output->writeln('<error>Connect the integration first.</error>');
                return Cli::RETURN_FAILURE;
            case 'import-running':
                $output->writeln(
                    '<error>Data sync import is running in admin. Wait until it finishes, then run the command again.</error>'
                );
                return Cli::RETURN_FAILURE;
            case 'paused':
                $output->writeln('<error>Data transfer is paused. See the Yespo CDP settings page.</error>');
                return Cli::RETURN_FAILURE;
            case 'sync-disabled':
                $output->writeln('<error>Enable Data sync in the Yespo CDP settings first.</error>');
                return Cli::RETURN_FAILURE;
            case 'empty':
                $output->writeln('<info>No orders to sync.</info>');
                return Cli::RETURN_SUCCESS;
            case 'unmapped':
                $output->writeln('<info>No orders with a mapped status to sync.</info>');
                return Cli::RETURN_SUCCESS;
            case 'failed':
                $message = $result['error'] !== null ? $result['error']->getMessage() : 'The order sync could not be started.';
                $output->writeln('<error>' . $message . '</error>');
                return Cli::RETURN_FAILURE;
            default:
                return $this->reportStarted($output, $result);
        }
    }

    /**
     * @param OutputInterface $output
     * @param array<string, mixed> $result
     * @return int
     */
    private function reportStarted(OutputInterface $output, array $result): int
    {
        $output->writeln(sprintf(
            '<info>Sent %d orders to Yespo.</info>',
            $result['total']
        ));
        $errorMessage = $result['error'] !== null ? $result['error']->getMessage() : '';
        if (($result['stoppedAtPage'] ?? null) !== null) {
            $output->writeln(sprintf(
                '<error>Stopped at page %d, the remaining orders were not sent: %s</error>',
                $result['stoppedAtPage'],
                $errorMessage
            ));
            return Cli::RETURN_FAILURE;
        }
        if (($result['rejected'] ?? 0) > 0) {
            $output->writeln(sprintf(
                '<comment>Yespo rejected %d order(s): %s</comment>',
                $result['rejected'],
                $errorMessage
            ));
        }
        return Cli::RETURN_SUCCESS;
    }

    /**
     * @param string $value
     * @return bool
     */
    private function isValidDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
