<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Console\Command;

use Magebit\Mcp\Api\Data\JobInterface;
use Magebit\Mcp\Model\Job\JobCanceller;
use Magebit\Mcp\Model\Job\JobRepository;
use Magento\Framework\Exception\NoSuchEntityException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento magebit:mcp:job:cancel <job-id>... | --all-open` — cancels background jobs of any admin without an
 * MCP client: a queued job at once, a running one after its current item.
 */
class JobCancelCommand extends Command
{
    private const ARG_JOB_ID = 'job-id';
    private const OPT_ALL_OPEN = 'all-open';

    /**
     * @param JobRepository $jobRepository
     * @param JobCanceller $jobCanceller
     */
    public function __construct(
        private readonly JobRepository $jobRepository,
        private readonly JobCanceller $jobCanceller
    ) {
        parent::__construct();
    }

    /**
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('magebit:mcp:job:cancel')
            ->setDescription('Cancel MCP background jobs: queued ones at once, running ones after the current item.')
            ->addArgument(self::ARG_JOB_ID, InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Job id(s).')
            ->addOption(self::OPT_ALL_OPEN, null, InputOption::VALUE_NONE, 'Cancel every queued and running job.');
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jobs = [];
        $failed = false;
        $allOpen = $input->getOption(self::OPT_ALL_OPEN) === true;
        $ids = $input->getArgument(self::ARG_JOB_ID);
        $ids = is_array($ids) ? array_filter($ids, 'is_string') : [];
        if ($allOpen && $ids !== []) {
            $output->writeln('<error>Pass either job id(s) or --all-open, not both.</error>');
            return Command::FAILURE;
        }
        if ($allOpen) {
            $jobs = $this->jobRepository->listOpen();
        } else {
            if ($ids === []) {
                $output->writeln('<error>Name at least one job id, or pass --all-open.</error>');
                return Command::FAILURE;
            }
            foreach ($ids as $id) {
                try {
                    $jobs[] = $this->jobRepository->getByJobId($id);
                } catch (NoSuchEntityException) {
                    $output->writeln(sprintf('<error>%s: not found</error>', $id));
                    $failed = true;
                }
            }
        }

        // --all-open reads the jobs in pages as it goes, so they are counted here.
        $processed = 0;
        foreach ($jobs as $job) {
            $outcome = $this->jobCanceller->cancelJob($job);
            $output->writeln(sprintf('%s: %s', $job->getJobId(), $this->describe($job, $outcome)));
            $processed++;
        }
        $output->writeln(sprintf('%d job(s) processed.', $processed));
        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param JobInterface $job
     * @param string $outcome
     * @return string
     */
    private function describe(JobInterface $job, string $outcome): string
    {
        return match ($outcome) {
            JobCanceller::OUTCOME_CANCELLED => 'cancelled',
            JobCanceller::OUTCOME_CANCEL_REQUESTED => 'will stop after the current item',
            default => 'already finished (' . $job->getState() . ')',
        };
    }
}
