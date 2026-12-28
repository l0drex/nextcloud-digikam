<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Command;

use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\PhotosBridge;
use OCA\FileMetadata\Service\Settings;
use OCA\FileMetadata\Service\SyncService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Sync extends Command {
	public function __construct(
		private Settings $settings,
		private SyncService $sync,
		private PhotosBridge $photos,
		private Favorites $favorites,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('filemetadata:sync')
			->setDescription('Read the metadata of new and changed files now instead of in the background')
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
			// The second pass is for files that the first one queued again
			foreach ([1, 2] as $_) {
				while (!$this->sync->processQueue(PHP_INT_MAX - time(), $userId, $progress)) {
					$output->writeln('Waiting for the background job, which is syncing right now');
					sleep(5);
				}
			}
			$output->writeln("$userId: $done files processed");
		}
		$this->photos->markOutdated();
		$this->photos->run();
		$this->favorites->markOutdated();
		$this->favorites->run();
		return $failed === 0 ? self::SUCCESS : self::FAILURE;
	}
}
