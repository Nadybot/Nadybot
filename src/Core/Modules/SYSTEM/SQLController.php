<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use function Safe\json_encode;
use AO\Markup\{Build as B, Document};
use Illuminate\Database\Capsule\Manager as Capsule;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Exceptions\SQLException,
	ModuleInstance,
	Types\AccessLevel,
};
use ReflectionClass;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'querysql',
		accessLevel: AccessLevel::Superadmin,
		description: 'Run an SQL query and see the results'
	),
	NCA\DefineCommand(
		command: 'executesql',
		accessLevel: AccessLevel::Superadmin,
		description: 'Execute an SQL statement'
	)
]
class SQLController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/** Execute a non-select SQL command */
	#[NCA\HandlesCommand('executesql')]
	#[NCA\Help\Group('sql')]
	public function executesqlCommand(CmdContext $context, string $sql): void {
		$sql = htmlspecialchars_decode($sql);
		// I don't want to expose the API in any other way, so yeah...
		$refDB = new ReflectionClass($this->db);
		$refCap = $refDB->getProperty('capsule');

		/** @var Capsule */
		$capsule = $refCap->getValue($this->db);

		try {
			$success = $capsule->getConnection()->unprepared($sql);
			$msg = B::success(B::format($success ? 'Query run successfully.' : 'Query run successfully, but no rows affected.'));
		} catch (SQLException $e) {
			$msg = $this->renderError($e);
		}
		$context->reply($msg);
	}

	/** Execute a select SQL query */
	#[NCA\HandlesCommand('querysql')]
	#[NCA\Help\Group('sql')]
	public function querysqlCommand(CmdContext $context, string $sql): void {
		// I don't want to expose the API in any other way, so yeah...
		$refDB = new ReflectionClass($this->db);
		$refCap = $refDB->getProperty('capsule');

		/** @var Capsule */
		$capsule = $refCap->getValue($this->db);
		$sql = htmlspecialchars_decode($sql);

		try {
			$data = $capsule->getConnection()->select($sql);
			$count = count($data);

			if ($count === 0) {
				$context->reply(B::format("Results ({$count})"));
				return;
			}
			$window = B::window("Results ({$count})");
			foreach ($data as $i => $row) {
				$fields = B::dl();
				foreach ((array)$row as $key => $value) {
					$fields->addField((string)$key, json_encode($value, \JSON_UNESCAPED_SLASHES));
				}
				if ($i > 0) {
					$window->add(B::pagebreak());
				}
				$window->add(B::section('Entry')->add($fields));
			}
			$msg = $window->asDocument();
		} catch (SQLException $e) {
			$msg = $this->renderError($e);
		}
		$context->reply($msg);
	}

	/** The error of a failed query, in a popup */
	private function renderError(SQLException $e): Document {
		return B::window('SQL Error')->add(B::pre($e->getMessage()))->asDocument();
	}
}
