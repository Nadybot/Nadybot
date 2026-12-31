<?php declare(strict_types=1);

namespace Nadybot\Modules\WHOMPAH_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
	Types\Faction,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'whompah',
		accessLevel: AccessLevel::Guest,
		description: 'Shows the whompah route from one city to another',
		alias: ['whompahs', 'whompa', 'whompas'],
	)
]
class WhompahController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/whompah_cities.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/whompah_cities_rel.csv');
	}

	/** Shows a list of whompah cities */
	#[NCA\HandlesCommand('whompah')]
	public function whompahListCommand(CmdContext $context): void {
		$data = $this->db->table(WhompahCity::getTable())
			->orderBy('city_name')
			->asObj(WhompahCity::class);

		$list = B::ul();
		foreach ($data as $row) {
			$list->addItem($row->city_name, ' (', B::cmd("whompah {$row->short_name}", $row->short_name), ')');
		}
		$context->reply(
			B::window('Whompah Cities')
				->add(
					B::section('All known cities with Whom-Pahs', $list),
					B::footer('Written By Tyrence (RK2)', B::br(), 'Database from a Bebot module written by POD13'),
				)
				->asDocument()
		);
	}

	/** Searches a whompah-route from one location to another */
	#[NCA\HandlesCommand('whompah')]
	public function whompahTravelCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $start,
		#[NCA\Parameter\WordStr] string $end
	): void {
		$startCity = $this->findCity($start);
		$endCity   = $this->findCity($end);

		if ($startCity === null) {
			$context->reply(B::formatError('Could not find city <kbd>{city}</kbd>.', city: $start));
			return;
		}
		if ($endCity === null) {
			$context->reply(B::formatError('Could not find city <kbd>{city}</kbd>.', city: $end));
			return;
		}

		$whompahs = $this->buildWhompahNetwork();

		$whompah = new WhompahPath(current: $endCity, visited: true);
		$obj = $this->findWhompahPath([$whompah], $whompahs, $startCity->id);

		if ($obj === null) {
			$context->reply(B::error('There was an error while trying to find the whompah path.'));
			return;
		}
		$cities = [];
		while ($obj !== null) {
			$cities []= $obj->current;
			$obj = $obj->previous;
		}
		$context->reply(B::p(B::join(array_map(self::cityName(...), $cities), ' -> ')));
	}

	/** Show all whompah-connections of a city */
	#[NCA\HandlesCommand('whompah')]
	public function whompahDestinationsCommand(CmdContext $context, string $cityName): void {
		$city = $this->findCity($cityName);

		if ($city === null) {
			$context->reply(B::formatError('Could not find city <kbd>{city}</kbd>.', city: $cityName));
			return;
		}

		$cities = $this->db->table(WhompahCityRel::getTable(), 'w1')
			->join(WhompahCity::getTable(as: 'w2'), 'w1.city2_id', 'w2.id')
			->where('w1.city1_id', $city->id)
			->orderBy('w2.city_name')
			->select('w2.*')
			->asObjArr(WhompahCity::class);

		$list = B::ul();
		foreach ($cities as $destination) {
			$list->addItem(self::cityName($destination), " ({$destination->short_name})");
		}
		$context->reply(B::document(
			B::format(
				'From <strong>{city}</strong> ({short}) you can get to',
				city: $city->city_name,
				short: $city->short_name,
			),
			$list,
		));
	}

	/**
	 * @param list<WhompahPath>      $queue
	 * @param array<int,WhompahPath> $whompahs
	 */
	public function findWhompahPath(array $queue, array $whompahs, int $endCity): ?WhompahPath {
		$currentWhompah = array_shift($queue);

		if ($currentWhompah === null) {
			return null;
		}

		if ($currentWhompah->current->id === $endCity) {
			return $currentWhompah;
		}

		foreach ($whompahs[$currentWhompah->current->id]->connections as $city2Id) {
			if ($whompahs[$city2Id]->visited !== true) {
				$whompahs[$city2Id]->visited = true;
				$nextWhompah = clone $whompahs[$city2Id];
				$nextWhompah->previous = $currentWhompah;
				$queue []= $nextWhompah;
			}
		}

		return $this->findWhompahPath($queue, $whompahs, $endCity);
	}

	public function findCity(string $search): ?WhompahCity {
		$q1 = $this->db->table(WhompahCity::getTable())->whereIlike('city_name', $search)
			->orWhereIlike('short_name', $search);
		$q2 = $this->db->table(WhompahCity::getTable())->whereIlike('city_name', "%{$search}%")
			->orWhereIlike('short_name', "%{$search}%");
		return $q1->firstObj(WhompahCity::class)
			?? $q2->firstObj(WhompahCity::class);
	}

	/** @return array<int,WhompahPath> */
	public function buildWhompahNetwork(): array {
		$cities = $this->db->table(WhompahCity::getTable())
			->asObj(WhompahCity::class)
			->keyByInt('id')
			->toArray();

		/** @var array<int,WhompahPath> */
		$network = [];
		foreach ($cities as $id => $city) {
			$network[$id] = new WhompahPath(current: $city);
		}

		$this->db->table(WhompahCityRel::getTable())->orderBy('city1_id')
			->asObj(WhompahCityRel::class)
			->each(static function (WhompahCityRel $city) use ($network): void {
				$network[$city->city1_id]->connections []= $city->city2_id;
			});

		return $network;
	}

	/** The name of a city in the colour of its faction, neutral ones in green */
	public static function cityName(WhompahCity $city): InlineContent {
		if ($city->faction === Faction::Neutral) {
			return B::green($city->city_name);
		}
		return $city->faction->styled($city->city_name);
	}
}
