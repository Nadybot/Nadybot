<?php declare(strict_types=1);

namespace Nadybot\Modules\WORLDBOSS_MODULE;

use function Amp\delay;
use function Safe\json_encode;
use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{
	Build as B,
	Content,
	InlineContent,
};
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	EventManager,
	Events\ConnectEvent,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Exceptions\UserException,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	MyOrg,
	Nadybot,
	ParamClass\PDuration,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\Faction,
	Types\MessageEmitter,
	Util,
};
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\TIMERS_MODULE\{
	Alert,
	Timer,
	TimerController,
};
use Nadybot\Modules\WEBSERVER_MODULE\StatsController;
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Safe\DateTimeImmutable;
use Safe\Exceptions\JsonException;
use Throwable;
use ValueError;

/**
 * @author Equi
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'gaubuff',
		accessLevel: AccessLevel::Guest,
		description: 'Show timer for gauntlet buff',
	),
	NCA\DefineCommand(
		command: 'gaubuff set/update',
		accessLevel: AccessLevel::Member,
		description: 'Set/update timer for gauntlet buff',
	),
]
class GauntletBuffController extends ModuleInstance implements MessageEmitter {
	public const string SIDE_NONE = 'none';

	/** @var string */
	public const string GAUNTLET_API = 'https://timers.aobots.org/api/v1.1/gaubuffs';

	/** Times to display gaubuff timer alerts */
	#[NCA\Setting\Text(
		options: ['30m 10m'],
		help: 'gau_times.aoxml',
	)]
	public string $gaubuffTimes = '30m 10m';

	/** Show gaubuff timer on logon */
	#[NCA\Setting\Boolean]
	public bool $gaubuffLogon = true;

	/** Gauntlet buff side if none specified for gaubuff */
	#[NCA\Setting\Options(options: ['none', 'clan', 'omni'])]
	public string $gaubuffDefaultSide = 'none';

	/** Message to send when the Gauntlet buff is expiring soon */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-side} Gauntlet buff runs out in {c-duration}.',
		],
		help: 'gauntlet_expiry_warning.aoxml',
		exampleValues: [
			'side' => 'Clan',
			'c-side' => '<clan>Clan</clan>',
			'duration' => '15 minutes',
			'c-duration' => '<strong>15 minutes</strong>',
		],
	)]
	public string $gauntletExpiryWarning = '{c-side} Gauntlet buff runs out in {c-duration}.';

	/** Message to send when the Gauntlet buff has expired */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-side} Gauntlet buff <strong>expired</strong>.',
		],
		help: 'gauntlet_expired_notification.aoxml',
		exampleValues: [
			'side' => 'Clan',
			'c-side' => '<clan>Clan</clan>',
		],
	)]
	public string $gauntletExpiredNotification = '{c-side} Gauntlet buff <strong>expired</strong>.';

	/** Message to send when the Gauntlet buff is set */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'Gauntletbuff timer for {c-side} has been set and expires at {c-expiry}.',
			'Gauntletbuff timer for {c-side} has been set and expires in {c-duration}.',
		],
		help: 'gauntlet_set_notification.aoxml',
		exampleValues: [
			'side' => 'Clan',
			'c-side' => '<clan>Clan</clan>',
			'expiry' => 'Mon, 15:00 UTC (01-Jan-2023)',
			'c-expiry' => '<strong>Mon, 15:00 UTC (01-Jan-2023)</strong>',
			'duration' => '30 minutes',
			'c-duration' => '<strong>30 minutes</strong>',
		],
	)]
	public string $gauntletSetNotification = 'Gauntletbuff timer for {c-side} has been set and expires at {c-expiry}.';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private TimerController $timerController;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private MyOrg $myOrg;

	private int $apiRetriesLeft = 3;

	public function getChannelName(): string {
		return Source::SYSTEM . '(gauntlet-buff)';
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->messageHub->registerMessageEmitter($this);
		$this->statsController->registerProvider(new GauntletBuffStats($this, Faction::Clan), 'states');
		$this->statsController->registerProvider(new GauntletBuffStats($this, Faction::Omni), 'states');
	}

	/** Get active Gauntlet buffs from API */
	#[NCA\HandlesEvent]
	public function loadGauntletBuffsFromAPIOnConnect(ConnectEvent $event): void {
		$this->loadGauntletBuffsFromAPI();
	}

	public function loadGauntletBuffsFromAPI(): void {
		$client = $this->builder->build();

		try {
			$response = $client->request(new Request(static::GAUNTLET_API));
			$code = $response->getStatus();
			if ($code >= 500 && $code < 600 && --$this->apiRetriesLeft) {
				$this->logger->warning('Gauntlett buff API sent a {code}, retrying in 5s', [
					'code' => $code,
				]);
				delay(5);
				$this->loadGauntletBuffsFromAPI();
				return;
			}
			if ($code !== 200) {
				$this->logger->error('Gauntlet buff API replied with error {code} ({reason})', [
					'code' => $code,
					'reason' => $response->getReason(),
					'headers' => $response->getHeaderPairs(),
				]);
				return;
			}

			$body = $response->getBody()->buffer();
		} catch (Throwable $error) {
			$this->logger->warning('Unknown error from Gauntlet buff API: {error}', [
				'error' => $error->getMessage(),
				'exception' => $error,
			]);
			return;
		}
		$this->handleGauntletBuffsFromApi($body);
	}

	#[NCA\SettingChangeHandler('gaubuff_times')]
	public function validateGaubuffTimes(string $setting, string $old, string $new): void {
		$lastTime = null;
		foreach (explode(' ', $new) as $utime) {
			$secs = Util::parseTime($utime);
			if ($secs === 0) {
				throw new UserException(B::format('<kbd>{times}</kbd> is not a list of budatimes.', times: $new));
			}
			if (isset($lastTime) && $secs >= $lastTime) {
				throw new UserException('You have to give notification times in descending order.');
			}
			$lastTime = $secs;
		}
	}

	public function setGaubuff(Faction $side, int $time, string $creator, int $createtime): void {
		$alerts = [];
		$alertTimes = [];
		$gaubuffTimes = $this->gaubuffTimes;
		foreach (explode(' ', $gaubuffTimes) as $utime) {
			$alertTimes [] = Util::parseTime($utime);
		}
		$alertTimes []= 0; // timer runs out
		$tokens = [
			'side' => $side->value,
			'c-side' => $side->styled(),
		];
		foreach ($alertTimes as $alertTime) {
			if (($time - $alertTime) > time()) {
				if ($alertTime === 0) {
					$alertMessage = $this->markup->renderTemplate($this->gauntletExpiredNotification, TemplateFormat::AoXml, $tokens);
				} else {
					$tokens['expiry'] = $this->tmTime($time);
					$tokens['duration'] = Util::unixtimeToReadable($alertTime);
					$tokens['c-expiry'] = B::strong($tokens['expiry']);
					$tokens['c-duration'] = B::strong($tokens['duration']);
					$alertMessage = $this->markup->renderTemplate($this->gauntletExpiryWarning, TemplateFormat::AoXml, $tokens);
				}
				$alerts []= new Alert(message: $this->markup->aoxml($alertMessage), time: $time - $alertTime);
			}
		}
		$data = [];
		$data['createtime'] = $createtime;
		$data['creator'] = $creator;
		$data['repeat'] = 0;

		$this->timerController->remove("Gaubuff_{$side->lower()}");
		$this->timerController->add(
			name: "Gaubuff_{$side->lower()}",
			owner: $this->config->main->character,
			mode: '',
			alerts: $alerts,
			callback: 'GauntletBuffController.gaubuffcallback',
			data: json_encode($data)
		);
	}

	public function gaubuffcallback(Timer $timer, Alert $alert): void {
		$rMsg = $this->markup->routableMessage($this->markup->parse($alert->message));
		$rMsg->appendPath(new Source(
			Source::SYSTEM,
			'gauntlet-buff'
		));
		$this->messageHub->handle($rMsg);
	}

	/** Sends gaubuff message on logon */
	#[NCA\HandlesEvent]
	public function gaubufflogonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->chatBot->isReady()
			|| !$this->myOrg->isMember($sender)
			|| !$this->gaubuffLogon
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$this->showGauntletBuff($sender);
	}

	/** Sends gaubuff message on join */
	#[NCA\HandlesEvent]
	public function privateChannelJoinEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		if ($this->gaubuffLogon) {
			$this->showGauntletBuff($sender);
		}
	}

	/** Show the current Gauntlet buff timer, optionally for a given faction only */
	#[NCA\HandlesCommand('gaubuff')]
	public function gaubuffCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('clan', 'omni')] ?string $buffSide
	): void {
		$sides = $this->getSidesToShowBuff($buffSide);
		$lines = [];
		foreach ($sides as $side) {
			$timer = $this->timerController->get("Gaubuff_{$side->lower()}");
			if ($timer !== null && isset($timer->endtime)) {
				$lines []= $this->gauntletBuffLine($side, $timer->endtime - time());
			}
		}
		if (!count($lines)) {
			if (count($sides) === 1) {
				$context->reply(B::formatError(
					'No {side} available.',
					side: $sides[0]->styled($sides[0]->value . ' Gauntlet buff'),
				));
			} else {
				$context->reply(B::formatError('No Gauntlet buff available for either side.'));
			}
			return;
		}
		$context->reply(B::document(...array_map(static fn (InlineContent $line) => B::p($line), $lines)));
	}

	/** Set the Gauntlet buff timer for your default faction or the given one */
	#[NCA\HandlesCommand('gaubuff set/update')]
	#[NCA\Help\Example('gaubuff 14h')]
	#[NCA\Help\Example('gaubuff clan 10h15m')]
	public function gaubuffSetCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('clan', 'omni')] ?string $faction,
		PDuration $duration
	): void {
		$defaultSide = $this->gaubuffDefaultSide;
		$faction ??= $defaultSide;
		if ($faction === static::SIDE_NONE) {
			$context->reply(B::formatError('You have to specify for which side the buff is: omni or clan'));
			return;
		}
		$faction = Faction::from(ucfirst($faction));
		$buffEnds = $duration->toSecs();
		if ($buffEnds < 1) {
			$context->reply(B::formatError(
				'{duration} is not a valid budatime string.',
				duration: B::kbd($duration()),
			));
			return;
		}
		$buffEnds += time();
		$this->setGaubuff($faction, $buffEnds, $context->char->name, time());
		$tokens = [
			'side' => $faction->value,
			'c-side' => $faction->styled(),
			'expiry' => $this->tmTime($buffEnds),
			'duration' => Util::unixtimeToReadable($buffEnds - time()),
		];
		$tokens['c-expiry'] = B::strong($tokens['expiry']);
		$tokens['c-duration'] = B::strong($tokens['duration']);
		$msg = $this->markup->renderTemplate($this->gauntletSetNotification, TemplateFormat::AoXml, $tokens);
		$context->reply($msg);
		$event = new SyncGaubuffEvent(
			expires: $buffEnds,
			faction: $faction,
			sender: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($event);
	}

	/** Sync external gauntlet buff events */
	#[NCA\HandlesEvent]
	public function syncExtGaubuff(SyncGaubuffEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->setGaubuff($event->faction, $event->expires, $event->sender, time());
		$rMsg = $this->markup->routableMessage(B::format(
			'Gauntletbuff timer for {side} has been set and expires at {expiry}.',
			side: $event->faction->styled(),
			expiry: B::strong($this->tmTime($event->expires)),
		));
		$rMsg->appendPath(new Source(
			Source::SYSTEM,
			'gauntlet-buff'
		));
		$this->messageHub->handle($rMsg);
	}

	#[
		NCA\NewsTile(
			name: 'gauntlet-buff',
			description: 'Show the remaining time of the currently popped Gauntlet buff(s) - if any',
			example: '<section title="Gauntlet buff">'.
				'<omni>Omni Gauntlet buff</omni> runs out in <strong>4 hrs 59 mins 31 secs</strong>.'.
				'</section>'
		)
	]
	public function gauntletBuffNewsTile(string $sender): ?Content {
		$buffLine = $this->getGauntletBuffLine();
		if (!isset($buffLine)) {
			return null;
		}
		return B::section('Gauntlet buff', B::p($buffLine));
	}

	public function getGauntletBuffLine(): ?InlineContent {
		$defaultSide = $this->gaubuffDefaultSide;
		$sides = $this->getSidesToShowBuff(($defaultSide === 'none') ? null : $defaultSide);
		$lines = [];
		foreach ($sides as $side) {
			$timer = $this->timerController->get("Gaubuff_{$side->lower()}");
			if ($timer !== null && isset($timer->endtime)) {
				$lines []= $this->gauntletBuffLine($side, $timer->endtime - time());
			}
		}
		if (!count($lines)) {
			return null;
		}
		return B::join($lines, B::br());
	}

	public function getIsActive(Faction $faction): bool {
		$timer = $this->timerController->get("Gaubuff_{$faction->lower()}");
		return $timer !== null && isset($timer->endtime);
	}

	/** The line telling that a Gauntlet buff runs out */
	private function gauntletBuffLine(Faction $side, int $secsLeft): InlineContent {
		return B::format(
			'{side} runs out in {duration}.',
			side: $side->styled($side->value . ' Gauntlet buff'),
			duration: B::duration($secsLeft),
		);
	}

	/** Check if the given Gauntlet buff is valid and set or update a timer for it */
	private function handleApiGauntletBuff(ApiGauntletBuff $buff): void {
		$this->logger->info('Received gauntlet information {gauntlet}', ['gauntlet' => $buff]);
		if ($buff->dimension !== $this->config->main->dimension) {
			return;
		}
		if ($buff->expires < time()) {
			$this->logger->warning('Received expired timer information for {faction} Gauntlet buff.', [
				'faction' => $buff->faction,
			]);
			return;
		}
		$timer = $this->timerController->get("Gaubuff_{$buff->faction->lower()}");
		if (isset($timer) && abs($buff->expires-($timer->endtime??0)) < 10) {
			$this->logger->info(
				'Already existing {faction} buff recent enough. Difference: {delta}s',
				[
					'faction' => $buff->faction,
					'delta' => abs($buff->expires-($timer->endtime??0)),
				]
			);
			return;
		}
		$this->logger->info('Updating {faction} buff from API', ['faction' => $buff->faction]);
		$this->setGaubuff(
			$buff->faction,
			$buff->expires,
			$this->config->main->character,
			time()
		);
	}

	private function showGauntletBuff(string $sender): void {
		$sides = $this->getSidesToShowBuff();
		$lines = [];
		foreach ($sides as $side) {
			$timer = $this->timerController->get("Gaubuff_{$side->lower()}");
			if ($timer === null || !isset($timer->endtime)) {
				continue;
			}
			$lines []= $this->gauntletBuffLine($side, $timer->endtime - time());
		}
		if (!count($lines)) {
			return;
		}
		$this->chatBot->sendMassTell(
			B::document(...array_map(static fn (InlineContent $line) => B::p($line), $lines)),
			$sender
		);
	}

	/**
	 * Get a list of array for which to show the gauntlet buff(s)
	 *
	 * @return list<Faction>
	 */
	private function getSidesToShowBuff(?string $side=null): array {
		$defaultSide = $this->gaubuffDefaultSide;
		$side ??= $defaultSide;
		if ($side === static::SIDE_NONE) {
			return [Faction::Clan, Faction::Omni];
		}
		return [Faction::fromName($side)];
	}

	/** Parse the Gauntlet buff timer API result and handle each running buff */
	private function handleGauntletBuffsFromApi(string $body): void {
		if (!strlen($body)) {
			$this->logger->error('Gauntlet buff API sent an empty reply');
			return;
		}

		/** @var list<ApiGauntletBuff> */
		$buffs = [];
		try {
			$data = Safe::jsonDecode(
				$body,
				Type\dict(Type\arrayKey(), Type\dict(Type\string(), Type\mixed()))
			);
			$buffs = Hydrator::hydrateObjects(ApiGauntletBuff::class, $data)->toArray();
		} catch (JsonException | UnableToHydrateObject | Type\Exception\AssertException $e) {
			$this->logger->error('Gauntlet buff API sent invalid json.', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (ValueError) {
			$this->logger->error('Gauntlet buff API sent invalid data.');
		}
		foreach ($buffs as $buff) {
			$this->handleApiGauntletBuff($buff);
		}
	}

	private function tmTime(int $time): string {
		return (new DateTimeImmutable())
			->setTimestamp($time)
			->format('D, H:i T (d-M-Y)');
	}
}
