<?php declare(strict_types=1);

namespace Nadybot\Modules\FUN_MODULE;

use function Amp\delay;

use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	DB,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Markup\StoredText,
	ModuleInstance,
	MyOrg,
	Nadybot,
	ParamClass\PUuid,
	Types\AccessLevel,
};
use Nadybot\Core\Modules\{
	ALTS\AltNewMainEvent,
	ALTS\AltsController,
	PLAYER_LOOKUP\PlayerManager,
	PREFERENCES\Preferences,
};
use Psr\Log\LoggerInterface;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'greeting',
		description: 'Manage custom greeting messages',
		accessLevel: AccessLevel::Mod,
	),
	NCA\DefineCommand(
		command: 'greeting on/off',
		description: 'Enable/Disable greeting messages for oneself',
		accessLevel: AccessLevel::Member,
	),
]
class GreetController extends ModuleInstance {
	public const string PER_CHARACTER = 'per-character';
	public const string PER_MAIN = 'per-main';
	public const string PER_JOIN = 'per-join';

	public const string TELL = 'tell';
	public const string SOURCE_CHANNEL = 'source';

	public const string TYPE = 'greeting';
	public const string TYPE_CUSTOM = 'greeting-custom';
	public const string PREF = 'greeting';
	public const string PREF_ON = 'on';
	public const string PREF_OFF = 'off';

	/** How often to consider the greet probability when someone joins */
	#[NCA\Setting\Number(
		options: [
			'off' => 0,
			'every time' => 1,
			'every second time' => 2,
			'every fifth time' => 5,
			'every tenth time' => 10,
		]
	)]
	public int $greetFrequency = 1;

	/** Probability that someone gets greeted when the greet frequency matches */
	#[NCA\Setting\Number(
		options: [
			'off' => 0,
			'10%' => 10,
			'20%' => 20,
			'30%' => 30,
			'40%' => 40,
			'50%' => 50,
			'60%' => 60,
			'70%' => 70,
			'80%' => 80,
			'90%' => 90,
			'100%' => 100,
		]
	)]
	public int $greetPropability = 0;

	/** How to count the greet frequency */
	#[NCA\Setting\Options(
		options: [
			self::PER_CHARACTER,
			self::PER_MAIN,
			self::PER_JOIN,
		]
	)]
	public string $greetCountType = self::PER_CHARACTER;

	/** Where to greet */
	#[NCA\Setting\Options(
		options: [
			'via tell' => self::TELL,
			'org/private chat' => self::SOURCE_CHANNEL,
		]
	)]
	public string $greetLocation = self::SOURCE_CHANNEL;

	/** Which greetings to use */
	#[NCA\Setting\Options(
		options: [
			'default only' => self::TYPE,
			'custom only' => self::TYPE_CUSTOM,
			'default+custom' => self::TYPE . ',' . self::TYPE_CUSTOM,
		]
	)]
	public string $greetSource = self::TYPE . ',' . self::TYPE_CUSTOM;

	/** Delay in seconds between joining and receiving the greeting */
	#[NCA\Setting\Number]
	public int $greetDelay = 1;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private FunController $fun;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Preferences $prefs;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private MyOrg $myOrg;

	/** @var array<string,int> */
	private static array $greetCount = [];

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/greeting.csv');
	}

	/** Greet players joining the private channel */
	#[NCA\HandlesEvent]
	public function sendRandomJoinGreeting(JoinMyPrivEvent $event): void {
		if (!$this->needsGreeting($event->sender)) {
			return;
		}
		delay($this->greetDelay);

		$greeting = $this->getMatchingGreeting($event->sender);
		if (!isset($greeting)) {
			return;
		}
		$msg = $this->fun->renderPlaceholders($greeting, $event->sender);
		if ($this->greetLocation === self::SOURCE_CHANNEL) {
			$this->chatBot->sendPrivate($msg);
		} elseif ($this->greetLocation === self::TELL) {
			$this->chatBot->sendTell($msg, $event->sender);
		}
	}

	/** Greet org members logging on */
	#[NCA\HandlesEvent]
	public function sendRandomLogonGreeting(LogonEvent $event): void {
		$sender = $event->sender;
		if (!$this->myOrg->isMember($sender)
			|| !$this->chatBot->isReady()
			|| $event->wasOnline !== false) {
			return;
		}
		if (!$this->needsGreeting($sender)) {
			return;
		}
		delay($this->greetDelay);
		$greeting = $this->getMatchingGreeting($sender);
		if (!isset($greeting)) {
			return;
		}
		$msg = $this->fun->renderPlaceholders($greeting, $sender);
		if ($this->greetLocation === self::SOURCE_CHANNEL) {
			$this->chatBot->sendGuild($msg);
		} elseif ($this->greetLocation === self::TELL) {
			$this->chatBot->sendTell($msg, $sender);
		}
	}

	#[NCA\HandlesCommand('greeting')]
	/** List all custom-greetings */
	public function listGreetings(CmdContext $context): void {
		$greetings = $this->db->table(Fun::getTable())
			->where('type', self::TYPE_CUSTOM)
			->asObj(Fun::class)
			->map(function (Fun $entry) use ($context): InlineContent {
				$remLink = B::cmd(
					$context->getCommand() . ' rem ' . (string)$entry->id,
					'remove'
				);
				return B::text('[', $remLink, '] ', $this->fun->inlineFunContent($entry->content));
			});
		if ($greetings->isEmpty()) {
			$context->reply(B::formatError(
				'No custom greeting defined. Use {syntax} to add one.',
				syntax: B::strong(B::symbol(), $context->getCommand() . ' add <greeting>'),
			));
			return;
		}
		$list = B::ul();
		foreach ($greetings as $greeting) {
			$list->addItem($greeting);
		}
		$window = B::window('Defined custom greetings');
		$window->add(B::section('Greetings', $list));
		$context->reply($window->asDocument());
	}

	/**
	 * Add a new custom greeting. Use *name* as a placeholder for the person who joined.
	 *
	 * If the first word is a pair in the form key=value, then the greeting will only
	 * be used if they match. Possible keys are: name, main, prof, gender, breed, faction
	 */
	#[NCA\HandlesCommand('greeting')]
	#[NCA\Help\Example(command: 'greeting add Welcome to the party, *name*!')]
	#[NCA\Help\Example(command: "greeting add prof=doc What's up, doc?")]
	#[NCA\Help\Example(command: 'greeting add main=Nady You again, *name*?')]
	public function addGreeting(
		CmdContext $context,
		#[Str('add')] string $action,
		InlineContent $greeting,
	): void {
		$fun = new Fun(
			type: self::TYPE_CUSTOM,
			content: StoredText::fromContent($greeting),
		);
		$this->db->insert($fun);
		$context->reply(B::formatSuccess(
			'New greeting added as <strong>{id}</strong>.',
			id: (string)$fun->id,
		));
	}

	#[NCA\HandlesCommand('greeting')]
	/** Remove a custom greeting */
	public function delGreeting(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PUuid $id,
	): void {
		$id = $id();
		$deleted = $this->db->table(Fun::getTable())
			->where('type', self::TYPE_CUSTOM)
			->where('id', $id)
			->delete();
		if (!$deleted) {
			$context->reply(B::formatError(
				"The greeting <strong>{id}</strong> doesn't exist.",
				id: $id,
			));
			return;
		}
		$context->reply(B::formatSuccess(
			'Greeting <strong>{id}</strong> deleted successfully.',
			id: $id,
		));
	}

	#[NCA\HandlesCommand('greeting on/off')]
	/** Enable greeting messages for you and your alts */
	public function enableGreetings(
		CmdContext $context,
		#[Str('on')] string $action,
	): void {
		$main = $this->altsController->getMainOf($context->char->name);
		$this->prefs->save($main, self::PREF, self::PREF_ON);
		$context->reply(B::formatSuccess(
			'Receiving greetings is now {state}.',
			state: B::on('enabled'),
		));
	}

	#[NCA\HandlesCommand('greeting on/off')]
	/** Disable greeting messages for you and your alts */
	public function disableGreetings(
		CmdContext $context,
		#[Str('off')] string $action,
	): void {
		$main = $this->altsController->getMainOf($context->char->name);
		$this->prefs->save($main, self::PREF, self::PREF_OFF);
		$context->reply(B::formatSuccess(
			'Receiving greetings is now {state}.',
			state: B::off('disabled'),
		));
	}

	/** Move greeting preferences to new main */
	#[NCA\HandlesEvent]
	public function moveGreetingPrefs(AltNewMainEvent $event): void {
		$oldSetting = $this->prefs->get($event->alt, self::PREF);
		if ($oldSetting === null) {
			return;
		}
		$this->prefs->save($event->main, self::PREF, $oldSetting);
		$this->prefs->delete($event->alt, self::PREF);
		$this->logger->notice('Moved greeting settings ({old}) from {from} to {to}.', [
			'old' => $oldSetting,
			'from' => $event->alt,
			'to' => $event->main,
		]);
	}

	/**
	 * Check if the given greeting-check applies to the player
	 *
	 * @param string $field  The field to check (main, name, prof)
	 * @param string $value  The value to check against
	 * @param string $target The name of the character to check against
	 */
	protected function matchesGreetingCheck(string $field, string $value, string $target): bool {
		switch ($field) {
			case 'main':
				return $this->altsController->getMainOf($target) === Utils::normalizeCharacter($value);
			case 'name':
			case 'char':
			case 'charname':
			case 'character':
				return $target === Utils::normalizeCharacter($value);
		}

		$player = $this->playerManager->byName($target);
		if (!isset($player)) {
			return false;
		}
		return match ($field) {
			'prof','profession' => $player->profession?->is($value) ?? false,
			'faction','side' => strtolower($player->faction->value) === strtolower($value),
			'gender','sex' => strtolower($player->gender) === strtolower($value),
			'race','breed' => strtolower($player->breed) === strtolower($value),
			default => true,
		};
	}

	/**
	 * Check if a given greeting applies to a given target
	 *
	 * @param string $target   The name of the person being greeted
	 * @param Fun    $greeting The Fun object with the greeting
	 *
	 * @return ?string Either the greeting, or null if it doesn't apply
	 */
	private function greetingFits(string $target, Fun $greeting): ?string {
		[$condition, $text] = FunController::splitCondition($greeting->content);
		if (!isset($condition) || $condition[1] !== '=') {
			return $greeting->content;
		}
		return $this->matchesGreetingCheck($condition[0], $condition[2], $target) ? $text : null;
	}

	/**
	 * Get a matching greeting for a given target
	 *
	 * @param string $target The name of the person being greeted
	 *
	 * @return ?string A matching greeting, or null;
	 */
	private function getMatchingGreeting(string $target): ?string {
		$data = $this->db->table(Fun::getTable())
			->whereIn('type', explode(',', $this->greetSource))
			->asObjArr(Fun::class);
		while (count($data) > 0) {
			/** @psalm-suppress ArgumentTypeCoercion */
			$key = array_rand($data, 1);

			$greeting = $this->greetingFits($target, $data[$key]);
			if (isset($greeting)) {
				return $greeting;
			}
			unset($data[$key]);
		}
		return null;
	}

	/** Determines if $character needs to be greeted */
	private function needsGreeting(string $character): bool {
		if ($this->greetFrequency === 0) {
			return false;
		}
		if ($this->greetPropability === 0) {
			return false;
		}
		$main = $this->altsController->getMainOf($character);
		if ($this->prefs->get($main, self::PREF) === self::PREF_OFF) {
			return false;
		}

		$key = $character;
		if ($this->greetCountType === self::PER_MAIN) {
			$key = $main;
		} else {
			$key = 'X';
		}
		if (!array_key_exists($key, self::$greetCount)) {
			self::$greetCount[$key] = 0;
		} else {
			self::$greetCount[$key]++;
		}

		if ((self::$greetCount[$key] % $this->greetFrequency) !== 0) {
			return false;
		}
		return random_int(1, 100) <= $this->greetPropability;
	}
}
