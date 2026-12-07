<?php declare(strict_types=1);

namespace Nadybot\Modules\BANK_MODULE;

use function Amp\async;
use function Amp\Future\await;
use Amp\File\FilesystemException;
use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	DB,
	Exceptions\UserException,
	Filesystem,
	ModuleInstance,
	ParamClass\PCharacter,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Modules\RAFFLE_MODULE\RaffleItem;

/**
 * @author Tyrence (RK2)
 * @author Marebone (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'bank',
		accessLevel: AccessLevel::Guild,
		description: 'Browse and search the bank characters',
	),
	NCA\DefineCommand(
		command: 'bank update',
		accessLevel: AccessLevel::Admin,
		description: 'Reloads the bank database from the AO Items Assistant file',
		alias: 'updatebank'
	),
]
class BankController extends ModuleInstance {
	/**
	 * Location/URL of the AO Items Assistant CSV dump file
	 *
	 * @var list<string>
	 */
	#[NCA\Setting\ArrayOfText]
	public array $bankFileLocation = ['./data/bank.csv'];

	/** Number of items shown in search results */
	#[NCA\Setting\Number(options: [20, 50, 100])]
	public int $maxBankItems = 50;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	/** List the bank characters in the database: */
	#[NCA\HandlesCommand('bank')]
	public function bankBrowseCommand(CmdContext $context, #[Str('browse')] string $action): void {
		$characters = $this->db->table(Bank::getTable())
			->orderBy('player')
			->select('player')->distinct()
			->pluckStrings('player');
		if ($characters->isEmpty()) {
			$context->reply(B::text('No bank characters found.'));
			return;
		}
		$links = $characters->map(static fn (string $character): InlineContent => B::cmd("bank browse {$character}", $character));
		$context->reply(
			B::window('Bank Characters')
				->add(B::section('Available characters', B::p(B::join($links->toList(), B::br()))))
				->asDocument()
		);
	}

	/** List the containers of a given bank character: */
	#[NCA\HandlesCommand('bank')]
	public function bankBrowsePlayerCommand(
		CmdContext $context,
		#[Str('browse')] string $action,
		PCharacter $char
	): void {
		$name = $char();

		$data = $this->db->table(Bank::getTable())
			->where('player', $name)
			->orderBy('container')
			->asObj(Bank::class)
			->groupByString('container');
		if ($data->count() === 0) {
			$context->reply(B::formatError('Could not find bank character <kbd>{name}</kbd>.', name: $name));
			return;
		}
		$lines = [];
		foreach ($data as $container => $items) {
			$firstItem = $items->firstOrFail();
			$lines []= B::text(
				B::cmd("bank browse {$name} {$firstItem->container_id}", $container),
				' (',
				B::count($items->count(), 'item'),
				')',
			);
		}
		$context->reply(
			B::window("Containers for {$name}")
				->add(B::section("Containers on {$name}", B::p(B::join($lines, B::br()))))
				->asDocument()
		);
	}

	/** See the contents of a container on a bank character */
	#[NCA\HandlesCommand('bank')]
	public function bankBrowseContainerCommand(
		CmdContext $context,
		#[Str('browse')] string $action,
		PCharacter $char,
		int $containerId
	): void {
		$name = $char();
		$limit = $this->maxBankItems;

		$data = $this->db->table(Bank::getTable())
			->where('player', $name)
			->where('container_id', $containerId)
			->orderBy('name')
			->orderBy('ql')
			->limit($limit)
			->asObj(Bank::class);

		if ($data->count() === 0) {
			$context->reply(B::formatError(
				'Could not find container with id <kbd>{id}</kbd> on bank character <kbd>{name}</kbd>.',
				id: $containerId,
				name: $name,
			));
			return;
		}
		$lines = [];
		foreach ($data as $row) {
			$lines []= B::text(self::itemDisplay($row), ' [', $this->askLink($row), ']');
		}
		$context->reply(
			B::window("Contents of {$data[0]->container}")
				->add(B::section('Items in ' . ($data[0]->container ?? 'Bag'), B::p(B::join($lines, B::br()))))
				->asDocument()
		);
	}

	/** Search for an item on all bank characters */
	#[NCA\HandlesCommand('bank')]
	#[NCA\Help\Example('bank search operative')]
	#[NCA\Help\Example('bank search 225 sharpshooter')]
	#[NCA\Help\Example('bank search 10-200 symbiant')]
	public function bankSearchCommand(
		CmdContext $context,
		#[Str('search')] string $action,
		#[Regexp("\d+(?:(?:\s*-\s*|\s+)\d+)?", '&lt;ql range&gt;')] ?string $ql,
		string $search
	): void {
		$search = htmlspecialchars_decode($search);
		$words = explode(' ', $search);
		$limit = $this->maxBankItems;
		$query = $this->db->table(Bank::getTable())
			->orderBy('name')
			->orderBy('ql')
			->limit($limit);
		if (isset($ql)) {
			$parts = Safe::pregSplit("/(\s*-\s*|\s+)/", $ql);
			$low = $parts[0];
			$high = $parts[1] ?? null;
			if (isset($high)) {
				$query->where('ql', '>=', min((int)$low, (int)$high));
				$query->where('ql', '<=', max((int)$low, (int)$high));
			} else {
				$query->where('ql', (int)$low);
			}
		}
		$this->db->addWhereFromParams($query, $words, 'name');

		$foundItems = $query->asObj(Bank::class);

		if ($foundItems->count() === 0) {
			$context->reply(B::formatError('Could not find any search results for <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$lines = [];
		foreach ($foundItems as $item) {
			$lines []= B::text(
				self::itemDisplay($item),
				' in ',
				B::strong("{$item->player} > {$item->container}"),
				' [',
				$this->askLink($item),
				']',
			);
		}
		$context->reply(
			B::window("Bank Search Results for {$search}")
				->add(B::p(B::join($lines, B::br())))
				->asDocument()
		);
	}

	/** Reload the bank database from the file specified with the <cmd label="bank_file_location">settings change bank_file_location</cmd> setting */
	#[NCA\HandlesCommand('bank update')]
	public function bankUpdateCommand(CmdContext $context, #[Str('update')] string $action): void {
		$procs = [];
		foreach ($this->bankFileLocation as $location) {
			$procs []= async($this->loadLocation(...), $location);
		}

		$bodies = await($procs);

		/** @var list<string> */
		$lines = array_merge(
			...array_map(
				/** @return list<string> */
				static fn (string $body): array => Safe::pregSplit("/(?:\r\n|\r|\n)/", $body),
				$bodies
			)
		);
		$this->bankUpdate($lines);
		$context->reply(B::formatSuccess('The bank database has been updated.'));
	}

	/**
	 * Load the content of the bank dump from $location and return it
	 *
	 * @param string $location A file path or URL to load
	 *
	 * @return string The complete file content
	 *
	 * @throws UserException On error
	 */
	private function loadLocation(string $location): string {
		if (Safe::pregMatches('|^https?://|', $location)) {
			$client = $this->builder->build();

			$response = $client->request(new Request($location));
			if ($response->getStatus() !== 200) {
				throw new UserException(B::format(
					'Received code <strong>{code}</strong> when trying to download the bank CSV file <strong>{location}</strong>.',
					code: $response->getStatus(),
					location: $location,
				));
			}
			return $response->getBody()->buffer();
		}
		try {
			if (!$this->fs->exists($location)) {
				throw new UserException("The file {$location} does not exist.");
			}
			return $this->fs->read($location);
		} catch (FilesystemException $e) {
			$msg = "Could not open file '{$location}': " . $e->getMessage();
			throw new UserException($msg, 0, $e);
		}
	}

	/** The item of a bank row, with its QL where the name alone is ambiguous */
	private static function itemDisplay(Bank $row): InlineContent {
		return RaffleItem::displayFromIds($row->getLowID(), $row->getHighID(), $row->getQL(), $row->getName());
	}

	/** The link to wish the item of a bank row from its bank character */
	private function askLink(Bank $row): InlineContent {
		return B::cmd(
			B::text('wish from ', $row->player, ' ', self::itemDisplay($row), ' from ', $row->container),
			'ask',
		);
	}

	/** @param iterable<array-key,string> $lines */
	private function bankUpdate(iterable $lines): void {
		// remove the header line
		$lines = (new Collection($lines))->slice(1);

		$this->db->awaitBeginTransaction();
		$this->db->table(Bank::getTable())->truncate();

		foreach ($lines as $line) {
			// this is the order of columns in the CSV file (AOIA v1.1.3.0):
			// Item Name,QL,Character,Backpack,Location,LowID,HighID,ContainerID,Link
			[$name, $ql, $player, $container, $location, $lowId, $highId, $containerId] = str_getcsv(
				string: $line,
				separator: ',',
				enclosure: '"',
				escape: '\\'
			);
			if ($location !== 'Bank' && $location !== 'Inventory') {
				continue;
			}
			if ($container === '') {
				$container = $location;
			}

			$this->db->insert(new Bank(
				name: $name,
				lowid: (int)$lowId,
				highid: (int)$highId,
				ql: (int)$ql,
				player: $player,
				container: $container,
				container_id: (int)$containerId,
				location: $location,
			));
		}
		$this->db->commit();
	}
}
