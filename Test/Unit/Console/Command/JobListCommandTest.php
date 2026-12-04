<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Console\Command;

use Magebit\Mcp\Api\Data\JobInterface;
use Magebit\Mcp\Console\Command\JobListCommand;
use Magebit\Mcp\Model\Job\JobRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class JobListCommandTest extends TestCase
{
    public function testListsJobsWithTheirStateAndProgress(): void
    {
        $job = $this->createMock(JobInterface::class);
        $job->method('getJobId')->willReturn('11111111-2222-3333-4444-555555555555');
        $job->method('getToolName')->willReturn('system.config.set');
        $job->method('getAdminUserId')->willReturn(7);
        $job->method('getState')->willReturn(JobInterface::STATE_RUNNING);
        $job->method('getNextIndex')->willReturn(12);
        $job->method('getTotal')->willReturn(40);
        $job->method('getCreatedAt')->willReturn('2026-12-01 10:00:00');
        $repo = $this->createMock(JobRepository::class);
        $repo->expects(self::once())->method('listRecent')->with('running', 7, 20)->willReturn([$job]);

        $tester = new CommandTester(new JobListCommand($repo));
        $tester->execute(['--state' => 'running', '--admin-user-id' => '7', '--limit' => '20']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('11111111-2222-3333-4444-555555555555', $display);
        self::assertStringContainsString('system_config_set', $display);
        self::assertStringContainsString('12/40', $display);
    }

    public function testAnUnknownStateIsRefused(): void
    {
        $repo = $this->createMock(JobRepository::class);
        $repo->expects(self::never())->method('listRecent');

        $tester = new CommandTester(new JobListCommand($repo));
        $tester->execute(['--state' => 'bogus']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }
}
