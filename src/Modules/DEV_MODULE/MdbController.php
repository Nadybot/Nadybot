<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Build as B;
use AO\MMDB\AsyncMMDBClient;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Tyrence
 * Read values from the MDB file
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'mdb',
		accessLevel: AccessLevel::Guest,
		description: 'Search for values in the MDB file',
	)
]
class MdbController extends ModuleInstance {
	/** Get a list of categories from the MDB */
	#[NCA\HandlesCommand('mdb')]
	public function mdbCommand(CmdContext $context): void {
		$client = AsyncMMDBClient::createDefault();
		$categories = $client->getCategories();
		if (!isset($categories)) {
			$context->reply(B::formatError('Cannot find any categories.'));
			return;
		}

		$list = B::ul();
		foreach ($categories as $category) {
			$list->add(B::li(B::cmd("mdb {$category->id}", $category->id)));
		}
		$context->reply(B::window('MDB Categories')->add($list)->asDocument());
	}

	/** Get a list of instances for an MDB category */
	#[NCA\HandlesCommand('mdb')]
	public function mdbCategoryCommand(CmdContext $context, int $categoryId): void {
		$client = AsyncMMDBClient::createDefault();
		$instances = $client->findAllInstancesInCategory($categoryId);
		if (!isset($instances)) {
			$context->reply(B::formatError('Cannot find category <kbd>{id}</kbd>.', id: $categoryId));
			return;
		}

		$list = B::ul();
		foreach ($instances as $instance) {
			$list->add(B::li(B::cmd("mdb {$categoryId} {$instance->id}", $instance->id)));
		}
		$context->reply(B::window("MDB Instances for Category {$categoryId}")->add($list)->asDocument());
	}

	/** See an MDB by category and instance */
	#[NCA\HandlesCommand('mdb')]
	public function mdbInstanceCommand(CmdContext $context, int $categoryId, int $instanceId): void {
		$client = AsyncMMDBClient::createDefault();
		$messageString = $client->getMessageString($categoryId, $instanceId) ?? '- not found -';
		$context->reply(B::text("[{$categoryId} : {$instanceId}] {$messageString}"));
	}
}
