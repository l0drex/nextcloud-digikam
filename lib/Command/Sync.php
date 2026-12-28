<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Command;

use OCA\DigikamSync\Service\Settings;
use OCA\DigikamSync\Service\SyncService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Sync extends Command {
	public function __construct(
		private Settings $settings,
		private SyncService $sync,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('digikamsync:sync')
			->setDescription('Sync digiKam metadata now instead of in the background')
			->addArgument('user', InputArgument::OPTIONAL, 'Only sync the folder of this user');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$only = $input->getArgument('user');
		$users = $only === null ? $this->settings->users() : [(string)$only];
		$failed = 0;
		foreach ($users as $userId) {
			if ($this->sync->folder($userId) === null) {
				$output->writeln("<error>$userId: no folder chosen, or it is not available</error>");
				$failed++;
				continue;
			}
			$output->writeln($userId . ': ' . $this->sync->crawl($userId) . ' new or changed files');
			$done = 0;
			$progress = function (int $fileId, ?string $error) use ($output, &$done, &$failed): void {
				$done++;
				if ($error !== null) {
					$failed++;
					$output->writeln("<error>File $fileId: $error</error>");
				}
			};
			$this->sync->processQueue(PHP_INT_MAX - time(), $userId, $progress);
			// Files that the first pass queued again
			$this->sync->processQueue(PHP_INT_MAX - time(), $userId, $progress);
			$output->writeln("$userId: $done files processed");
		}
		return $failed === 0 ? self::SUCCESS : self::FAILURE;
	}
}
