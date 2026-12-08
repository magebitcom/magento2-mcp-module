<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Console\Command;

use Magebit\Mcp\Api\Data\JobInterface;
use Magebit\Mcp\Console\Command\JobCancelCommand;
use Magebit\Mcp\Model\Job\JobCanceller;
use Magebit\Mcp\Model\Job\JobRepository;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class JobCancelCommandTest extends TestCase
{
    public function testCancelsTheNamedJobs(): void
    {
        $queued = $this->job('q1', JobInterface::STATE_QUEUED);
        $running = $this->job('r1', JobInterface::STATE_RUNNING);
        $repo = $this->createMock(JobRepository::class);
        $repo->method('getByJobId')->willReturnMap([['q1', $queued], ['r1', $running]]);
        $canceller = $this->createMock(JobCanceller::class);
        $canceller->method('cancelJob')->willReturnMap([
            [$queued, JobCanceller::OUTCOME_CANCELLED],
            [$running, JobCanceller::OUTCOME_CANCEL_REQUESTED],
        ]);

        $tester = new CommandTester(new JobCancelCommand($repo, $canceller));
        $tester->execute(['job-id' => ['q1', 'r1']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('q1: cancelled', $tester->getDisplay());
        self::assertStringContainsString('r1: will stop after the current item', $tester->getDisplay());
    }

    public function testAllOpenCancelsEveryQueuedAndRunningJob(): void
    {
        $jobs = [$this->job('q1', JobInterface::STATE_QUEUED), $this->job('r1', JobInterface::STATE_RUNNING)];
        $repo = $this->createMock(JobRepository::class);
        $repo->expects(self::once())->method('listOpen')->willReturnCallback(
            static function () use ($jobs): \Generator {
                yield from $jobs;
            }
        );
        $canceller = $this->createMock(JobCanceller::class);
        $canceller->expects(self::exactly(2))->method('cancelJob')->willReturn(JobCanceller::OUTCOME_CANCELLED);

        $tester = new CommandTester(new JobCancelCommand($repo, $canceller));
        $tester->execute(['--all-open' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('2 job(s)', $tester->getDisplay());
    }

    public function testJobIdsTogetherWithAllOpenAreRefused(): void
    {
        $repo = $this->createMock(JobRepository::class);
        $repo->expects(self::never())->method('listOpen');
        $repo->expects(self::never())->method('getByJobId');
        $canceller = $this->createMock(JobCanceller::class);
        $canceller->expects(self::never())->method('cancelJob');

        $tester = new CommandTester(new JobCancelCommand($repo, $canceller));
        $tester->execute(['job-id' => ['q1'], '--all-open' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('not both', $tester->getDisplay());
    }

    public function testAnUnknownJobFails(): void
    {
        $repo = $this->createMock(JobRepository::class);
        $repo->method('getByJobId')->willThrowException(NoSuchEntityException::singleField('job_id', 'x'));
        $canceller = $this->createMock(JobCanceller::class);
        $canceller->expects(self::never())->method('cancelJob');

        $tester = new CommandTester(new JobCancelCommand($repo, $canceller));
        $tester->execute(['job-id' => ['x']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('x: not found', $tester->getDisplay());
    }

    public function testNothingNamedFails(): void
    {
        $tester = new CommandTester(new JobCancelCommand(
            $this->createMock(JobRepository::class),
            $this->createMock(JobCanceller::class)
        ));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * @param string $id
     * @param string $state
     * @return JobInterface
     */
    private function job(string $id, string $state): JobInterface
    {
        $job = $this->createMock(JobInterface::class);
        $job->method('getJobId')->willReturn($id);
        $job->method('getState')->willReturn($state);
        return $job;
    }
}
