<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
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
 * CLI command that sends customers to Yespo.
 */
class SyncCustomersCommand extends Command
{
    private const OPTION_BATCH_SIZE = 'batch-size';
    private const COMMAND_NAME      = 'yespo:sync:customers';

    /**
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
                $output->writeln('<info>No customers to sync.</info>');
                return Cli::RETURN_SUCCESS;
            case 'failed':
                $message = $result['error'] !== null ? $result['error']->getMessage() : 'The contact sync could not be started.';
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
            '<info>Sent %d customers to Yespo (last import session %s). Yespo processes them in the background.</info>',
            $result['total'],
            (string) $result['sessionId']
        ));
        $errorMessage = $result['error'] !== null ? $result['error']->getMessage() : '';
        if (($result['stoppedAtPage'] ?? null) !== null) {
            $output->writeln(sprintf(
                '<error>Stopped at page %d, the remaining customers were not sent: %s</error>',
                $result['stoppedAtPage'],
                $errorMessage
            ));
            return Cli::RETURN_FAILURE;
        }
        if (($result['rejected'] ?? 0) > 0) {
            $output->writeln(sprintf(
                '<comment>Yespo rejected %d customer(s) and did not import them: %s</comment>',
                $result['rejected'],
                $errorMessage
            ));
        }
        return Cli::RETURN_SUCCESS;
    }
}
