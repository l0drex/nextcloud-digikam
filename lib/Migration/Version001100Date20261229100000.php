<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version001100Date20261229100000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('prophoto_contacts')) {
			return null;
		}

		// The contact of a person, chosen by each user. Without a contact (book_id 0), the
		// user removed the link. has_photo: the contact had a photo or got one, so leave it alone.
		$table = $schema->createTable('prophoto_contacts');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('contact_uid', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('has_photo', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'name'], 'pph_contacts_name');

		return $schema;
	}
}
