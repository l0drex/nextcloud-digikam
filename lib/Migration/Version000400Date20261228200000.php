<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use Closure;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Photos are no longer written, so there are no changes waiting to be written */
class Version000400Date20261228200000 extends SimpleMigrationStep {
	public function __construct(
		private IUserConfig $config,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$obsolete = [
			'digikamsync_faces' => ['pending', 'new_name'],
			'digikamsync_labels' => ['new_rating', 'new_color', 'new_pick'],
		];
		foreach ($obsolete as $name => $columns) {
			$table = $schema->getTable($name);
			foreach ($columns as $column) {
				if ($table->hasColumn($column)) {
					$table->dropColumn($column);
				}
			}
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->config->deleteKey('digikamsync', 'write_back');
	}
}
