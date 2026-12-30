<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use function Safe\array_flip;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\{PopupBuilder, TextBuilder};
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandAlias,
	DB,
	Exceptions\SQLException,
	Markup,
	ModuleInstance,
	ParamClass\PItem,
	ParamClass\PUuid,
	Safe,
	Types\AccessLevel,
	Util,
};
use Nadybot\Core\CommandText;
use Nadybot\Core\ParamClass\PCommandLine;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Roll'),
	NCA\DefineCommand(
		command: 'random',
		accessLevel: AccessLevel::Guest,
		description: 'Randomize a list of names/items',
	),
	NCA\DefineCommand(
		command: 'roll',
		accessLevel: AccessLevel::Guest,
		description: 'Roll a random number',
	),
	NCA\DefineCommand(
		command: 'verify',
		accessLevel: AccessLevel::All,
		description: 'Verifies a roll',
	),
]
class RandomController extends ModuleInstance {
	/** How much time is required between rolls from the same person */
	#[NCA\Setting\Time(options: ['10s', '30s', '60s', '90s'])]
	public int $timeBetweenRolls = 30;
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'roll heads tails', 'flip');
	}

	public function canRoll(string $sender, int $timeBetweenRolls): bool {
		return $this->db->table(Roll::getTable())
			->where('name', $sender)
			->where('time', '>=', time() - $timeBetweenRolls)
			->exists() === false;
	}

	/** Randomly order a list of elements, separated by comma or space */
	#[NCA\HandlesCommand('random')]
	#[NCA\Help\Example('random one two three')]
	#[NCA\Help\Example('random one,two,three')]
	#[NCA\Help\Example('random one, two, three')]
	public function randomCommand(CmdContext $context, string $elements): void {
		$items = Safe::pregSplit("/(,\s+|\s+|,)/", trim($elements));

		/** @var list<string> */
		$list = [];
		while (count($items)) {
			// Pick a random item from $items and remove it
			/** @var string $elem */
			$elem = array_splice($items, array_rand($items, 1), 1)[0];
			$list []= $elem;
		}
		$msg = B::format(
			'Randomized order: {order}',
			order: B::join(
				$this->highlighted($list, 'highlight'),
				separator: ' -> ',
			),
		);
		$context->reply(B::document($msg, ' ', $this->getAnnounceLink($msg)));
	}

	/** Roll a number between &lt;num1&gt; and &lt;num2&gt; or just 1 and &lt;num1&gt; */
	#[NCA\HandlesCommand('roll')]
	#[NCA\Help\Example('roll 100')]
	#[NCA\Help\Example('roll 20 30')]
	public function rollNumericCommand(CmdContext $context, int $num1, ?int $num2): void {
		if (isset($num2)) {
			$min = $num1;
			$max = $num2;
		} else {
			$min = 1;
			$max = $num1;
		}

		if ($min >= $max) {
			$msg = B::error('The first number cannot be higher than or equal to the second number.');
			$context->reply($msg);
			return;
		}
		$timeBetweenRolls = $this->timeBetweenRolls;
		if (!$this->canRoll($context->char->name, $timeBetweenRolls)) {
			$msg = B::formatError('You can only roll once every {seconds} seconds.', seconds: $timeBetweenRolls);
			$context->reply($msg);
			return;
		}
		$options = [];
		for ($i = $min; $i <= $max; $i++) {
			$options []= (string)$i;
		}
		$roll = $this->roll($context->char->name, $options);
		assert(isset($roll->result));
		$msg = B::format(
			'The roll is <strong>{result}</strong> between {min} and {max}. '.
			'To verify do /tell <myname/> verify {id}',
			result: $roll->result,
			min: $min,
			max: $max,
			id: $roll->id,
		);
		$context->reply(B::document($msg, ' ', $this->getAnnounceLink($msg)));
	}

	/** Roll multiple random values from a list */
	#[NCA\HandlesCommand('roll')]
	#[NCA\Help\Example('roll 2x Andy Tim Agnes Burkhard Zara Sam')]
	public function rollMultipleNamesCommand(
		CmdContext $context,
		#[NCA\Parameter\Regexp("(?:\d+)[x*]", example: '<param>amount</param>x')] string $amount,
		PCommandLine $listOfNames
	): void {
		$amount = (int)$amount;
		$timeBetweenRolls = $this->timeBetweenRolls;
		if (!$this->canRoll($context->char->name, $timeBetweenRolls)) {
			$msg = B::formatError('You can only roll once every {seconds} seconds.', seconds: $timeBetweenRolls);
			$context->reply($msg);
			return;
		}

		$options = [];
		$listOfNames = $listOfNames();
		$itemRegexp = PItem::getRegexp();
		$matches = Safe::pregMatchAll(chr(1) . $itemRegexp . chr(1), $listOfNames);
		if (count($matches) > 0) {
			$options = $matches[0];
			$listOfNames = Safe::pregReplace(chr(1) . $itemRegexp . chr(1), '', $listOfNames);
		}

		/** @var list<string> */
		$options = array_merge(
			$options,
			Safe::pregSplit("/(,\s+|\s+|,)/", $listOfNames)
		);
		if ($amount > count($options)) {
			$msg = B::error('Cannot pick more items than are on the list.');
			$context->reply($msg);
			return;
		}
		$options = array_map(CommandText::toPlain(...), $options);
		$roll = $this->roll($context->char->name, $options, $amount);
		assert(isset($roll->result));
		$winners = $this->joinOptions(explode('|', $roll->result), 'highlight');
		if ($amount === 1) {
			/** @var list<string|\Stringable|InlineContent> */
			$msg = [
				'The winner is ',
				$winners,
				' out of the possible options ',
				$this->joinOptions($options, 'highlight'),
				'. To verify do /tell ',
				B::myname(),
				' verify ',
				$roll->id,
			];
		} else {
			/** @var list<string|\Stringable|InlineContent> */
			$msg = [
				'The winners are ',
				$winners,
				' out of the possible options ',
				$this->joinOptions($options, 'highlight'),
				'. To verify do /tell ',
				B::myname(),
				' verify ',
				$roll->id,
			];
		}
		$announceMsg = B::text(...$msg);
		$msg []= ' ';
		$msg []= $this->getAnnounceLink($announceMsg);
		$context->reply(B::document(...$msg));
	}

	/** Roll a random value from a list of names */
	#[NCA\HandlesCommand('roll')]
	public function rollNamesCommand(CmdContext $context, PCommandLine $listOfNames): void {
		$timeBetweenRolls = $this->timeBetweenRolls;
		if (!$this->canRoll($context->char->name, $timeBetweenRolls)) {
			$msg = B::formatError('You can only roll once every {seconds} seconds.', seconds: $timeBetweenRolls);
			$context->reply($msg);
			return;
		}
		$itemRegexp = PItem::getRegexp();
		$options = [];
		$listOfNames = $listOfNames();
		$matches = Safe::pregMatchAll(chr(1) . $itemRegexp . chr(1), $listOfNames);
		if (count($matches) > 0) {
			$options = $matches[0];
			$listOfNames = Safe::pregReplace(chr(1) . $itemRegexp . chr(1), '', $listOfNames);
		}

		/** @var list<string> */
		$options = array_merge(
			$options,
			Safe::pregSplit("/(,\s+|\s+|,)/", $listOfNames)
		);
		$options = array_map(CommandText::toPlain(...), $options);
		$roll = $this->roll($context->char->name, $options);
		assert(isset($roll->result));

		/** @var list<string|\Stringable|InlineContent> */
		$msg = [
			'The roll is ',
			B::strong($roll->result),
			' out of the possible options ',
			$this->joinOptions($options, 'highlight'),
			'. To verify do /tell ',
			B::myname(),
			' verify ',
			$roll->id,
		];
		$announceMsg = B::text(...$msg);
		$msg []= ' ';
		$msg []= $this->getAnnounceLink($announceMsg);
		$context->reply(B::document(...$msg));
	}

	/** Verify a roll */
	#[NCA\HandlesCommand('verify')]
	public function verifyCommand(CmdContext $context, PUuid $rollId): void {
		$rollId = $rollId();
		$roll = $this->db->table(Roll::getTable())
			->where('id', $rollId)
			->firstObj(Roll::class);
		if ($roll === null) {
			$context->reply(B::format(
				'Roll number {id} does not exist.',
				id: $rollId,
			));
			return;
		}

		/** @var list<string|\Stringable|InlineContent> */
		$msg = [$this->renderRollVerify($roll)];
		$lines = $this->db->table(Roll::getTable())
			->where('id', '<', $rollId)
			->orderByDesc('id')
			->limit(3)
			->asObj(Roll::class)
			->map(function (Roll $roll): Content {
				return $this->renderRollVerify($roll);
			});
		if ($lines->isNotEmpty()) {
			$prevWindow = B::window('Results of previous rolls')
				->add(...$lines->toList());
			$msg []= ' [';
			$msg []= $prevWindow->link('previous rolls');
			$msg []= ']';
		}

		$context->reply(B::document(...$msg));
	}

	/**
	 * Roll and record the result
	 *
	 * @param string       $sender  Name of the person rolling
	 * @param list<string> $options The options to roll between
	 *
	 * @return Roll The roll result
	 *
	 * @throws SQLException on SQL errors
	 */
	public function roll(string $sender, array $options, int $amount=1): Roll {
		$revOptions = array_flip($options);
		if (!count($revOptions)) {
			throw new InvalidArgumentException('$options to roll() must not be empty');
		}
		mt_srand();
		assert($amount > 0);
		$result = (array)array_rand($revOptions, $amount);
		$result = implode('|', $result);
		$this->db->insert($roll = new Roll(
			name : $sender,
			options : implode('|', $options),
			result : $result,
		));
		return $roll;
	}

	/**
	 * Join options in the style "A, B and C", optionally highlighted
	 *
	 * @param list<string> $options The options to join
	 * @param null|string  $color   If set, wrap the values in that color
	 */
	protected function joinOptions(array $options, ?string $color=null): TextBuilder {
		return B::join($this->highlighted($options, $color), separator: ', ', last: ' and ');
	}

	/**
	 * Wrap the options in the given color, or pass them through
	 *
	 * @param list<string> $options
	 *
	 * @return list<string|InlineContent>
	 */
	private function highlighted(array $options, ?string $color): array {
		$styled = [];
		foreach ($options as $option) {
			if ($color === null) {
				$styled []= $option;
			} elseif ($color === 'highlight') {
				$styled []= B::strong($option);
			} else {
				$styled []= B::style($color, $option);
			}
		}
		return $styled;
	}

	/** Render the verification text for a roll */
	private function renderRollVerify(Roll $roll): TextBuilder {
		$options = isset($roll->options) ? explode('|', $roll->options) : ['<none>'];
		$result = isset($roll->result) ? explode('|', $roll->result) : ['<none>'];
		$time = 'an unknown time';
		if (isset($roll->time)) {
			$time = Util::unixtimeToReadable(time() - $roll->time);
		}
		return B::text(
			$this->joinOptions($result, 'highlight'),
			' rolled by ',
			B::strong($roll->name),
			' ',
			$time,
			" ago.\n",
			'Possible options were: ',
			$this->joinOptions($options, 'highlight'),
			'.',
		);
	}

	/**
	 * Get the "[announce]" popup piece, containing commands to relay the message
	 *
	 * The message is embedded as its AOML rendering, as AOML is what the game
	 * client understands in chat commands.
	 *
	 * @param string|Content $msg The message to relay
	 */
	private function getAnnounceLink(string|Content $msg): PopupBuilder {
		$aoml = $this->markup->aoml($msg)[0];
		return B::window('Announce result')
			->add(B::text(
				B::client("/t {$aoml}", 'Send to team chat'),
				"\n",
				B::client("/g raid {$aoml}", 'Send to raid chat'),
			))
			->link('announce');
	}
}
