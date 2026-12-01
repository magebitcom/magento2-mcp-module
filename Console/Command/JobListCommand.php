<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Console\Command;

use Magebit\Mcp\Api\Data\JobInterface;
use Magebit\Mcp\Model\Job\JobRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento magebit:mcp:job:list` — background jobs of every admin, newest first, so an operator can see and stop
 * them without an MCP client (see `magebit:mcp:job:cancel`).
 */
class JobListCommand extends Command
{
    private const OPT_STATE = 'state';
    private const OPT_ADMIN = 'admin-user-id';
    private const OPT_LIMIT = 'limit';
    private const STATES = [
        JobInterface::STATE_QUEUED,
        JobInterface::STATE_RUNNING,
        JobInterface::STATE_COMPLETED,
        JobInterface::STATE_FAILED,
        JobInterface::STATE_CANCELLED,
    ];

    /**
     * @param JobRepository $jobRepository
     */
    public function __construct(
        private readonly JobRepository $jobRepository
    ) {
        parent::__construct();
    }

    /**
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('magebit:mcp:job:list')
            ->setDescription('List MCP background jobs of every admin user, newest first.')
            ->addOption(self::OPT_STATE, null, InputOption::VALUE_REQUIRED, implode('|', self::STATES))
            ->addOption(self::OPT_ADMIN, null, InputOption::VALUE_REQUIRED, 'Only jobs of this admin user id.')
            ->addOption(self::OPT_LIMIT, null, InputOption::VALUE_REQUIRED, 'Rows to show.', '50');
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $input->getOption(self::OPT_STATE);
        if ($state !== null && (!is_string($state) || !in_array($state, self::STATES, true))) {
            $output->writeln('<error>--state must be one of: ' . implode(', ', self::STATES) . '.</error>');
            return Command::FAILURE;
        }
        $admin = $input->getOption(self::OPT_ADMIN);
        if ($admin !== null && (!is_string($admin) || !ctype_digit($admin))) {
            $output->writeln('<error>--admin-user-id must be a positive integer.</error>');
            return Command::FAILURE;
        }
        $limit = $input->getOption(self::OPT_LIMIT);
        $limit = is_string($limit) && ctype_digit($limit) ? max(1, (int) $limit) : 50;

        $jobs = $this->jobRepository->listRecent($state, $admin === null ? null : (int) $admin, $limit);
        if ($jobs === []) {
            $output->writeln('No jobs.');
            return Command::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['Job id', 'Tool', 'Admin', 'State', 'Progress', 'Created (UTC)', 'Error']);
        foreach ($jobs as $job) {
            $error = (string) $job->getError();
            $table->addRow([
                $job->getJobId(),
                str_replace('.', '_', $job->getToolName()),
                (string) $job->getAdminUserId(),
                $job->getState() . ($job->isCancelRequested() ? ' (cancel requested)' : ''),
                $job->getNextIndex() . '/' . $job->getTotal(),
                (string) $job->getCreatedAt(),
                mb_strlen($error) > 80 ? mb_substr($error, 0, 79) . '…' : $error,
            ]);
        }
        $table->render();
        return Command::SUCCESS;
    }
}
