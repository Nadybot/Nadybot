<?php declare(strict_types=1);

namespace Nadybot\Modules\MASSMSG_MODULE;

use AO\Markup\{
	Build as B,
	Content,
	Document,
	InlineContent,
};
use AO\Package;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	BuddylistManager,
	CmdContext,
	Config\BotConfig,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\BAN\BanController,
	Modules\PREFERENCES\Preferences,
	MyOrg,
	Nadybot,
	Registry,
	Routing\Source,
	SettingHandlers\ColorSettingHandler,
	Types\AccessLevel,
};
use Safe\DateTimeImmutable;

/**
 * This class contains all functions necessary for mass messaging
 */
#[
	NCA\Instance,
	NCA\Preference(name: MassMsgController::PREF_MSGS, perCharacter: true),
	NCA\Preference(name: MassMsgController::PREF_INVITES, perCharacter: true),
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'massmsg',
		accessLevel: AccessLevel::Mod,
		description: 'Send messages to all bot members online',
		alias: 'massmessage'
	),
	NCA\DefineCommand(
		command: 'massmsgs',
		accessLevel: AccessLevel::Member,
		description: 'Control if you want to receive mass messages',
	),
	NCA\DefineCommand(
		command: 'massinvites',
		accessLevel: AccessLevel::Member,
		description: 'Control if you want to receive mass invites',
	),
	NCA\DefineCommand(
		command: 'massinv',
		accessLevel: AccessLevel::Mod,
		description: 'Send invites with a message to all bot members online',
		alias: 'massinvite'
	),

	NCA\EmitsMessages('system', 'mass-message'),
	NCA\EmitsMessages('system', 'mass-invite'),
]
class MassMsgController extends ModuleInstance {
	/** @var string */
	public const string BLOCKED = 'blocked';

	/** @var string */
	public const string IN_CHAT = 'in chat';

	/** @var string */
	public const string IN_ORG  = 'in org';

	/** @var string */
	public const string SENT    = 'sent';

	/** @var string */
	public const string PREF_MSGS = 'massmsgs';

	/** @var string */
	public const string PREF_INVITES = 'massinvites';

	/** Color for mass messages/invites */
	#[NCA\Setting\Color]
	public string $massmsgColor = '#FF9999';

	/** Cool-down between sending 2 mass-messages/-invites */
	#[NCA\Setting\Time(options: ['1s', '30s', '1m', '5m', '15m'])]
	public int $massmsgCooldown = 1;

	/** date and time when the last mass message was sent */
	public ?DateTimeImmutable $lastMessage;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private Preferences $preferences;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Setup]
	public function setup(): void {
		$massInviteReceiver = new MassMsgReceiver();
		Registry::injectDependencies($massInviteReceiver);
		$this->messageHub->registerMessageReceiver($massInviteReceiver);

		$massInviteReceiver = new MassInviteReceiver();
		Registry::injectDependencies($massInviteReceiver);
		$this->messageHub->registerMessageReceiver($massInviteReceiver);
	}

	/** The hex colour of the `massmsgColor` setting (`<font color='#FFFFFF'>`, or `#FFFFFF`) */
	public function massMessageColor(): string {
		return ColorSettingHandler::hexOf($this->massmsgColor) ?? '#999999';
	}

	/**
	 * The link to change your mass-message preferences, which is added
	 * to every mass message and -invite
	 */
	public function getMassMsgOptInOutLink(): InlineContent {
		$window = B::window('Change your mass message preferences')->add(
			B::section('Not interested?')->add(
				B::p('Change your preferences:'),
				B::p(
					B::join([
						$this->prefRowLinks('massmsgs', 'Mass messages'),
						$this->prefRowLinks('massinvites', 'Mass invites'),
					], B::br()),
				),
			),
		);
		return $window->link('[Preferences]');
	}

	public function massMsgRateLimitCheck(): ?InlineContent {
		$cooldown = $this->massmsgCooldown;
		if (isset($this->lastMessage)) {
			$notAllowedBefore = $this->lastMessage->getTimestamp() + $cooldown;
			$delay = $notAllowedBefore - time();
			if ($delay > 0) {
				return B::formatError(
					'You have to wait {delay} before sending another mass-message or -invite.',
					delay: B::duration($delay),
				);
			}
		}
		$this->lastMessage = new DateTimeImmutable();
		return null;
	}

	/**
	 * Send a mass message to every member of this bot,
	 * except for those who are already in the private channel
	 */
	#[NCA\HandlesCommand('massmsg')]
	#[NCA\Help\Group('massmessaging')]
	public function massMsgCommand(CmdContext $context, InlineContent $message): void {
		if (($cooldownMsg = $this->massMsgRateLimitCheck()) !== null) {
			$context->reply($cooldownMsg);
			return;
		}
		$announce = $this->buildAnnouncement('Message', $context->char->name, $message);
		$massMessage = B::append($announce, ' :: ', $this->getMassMsgOptInOutLink());
		$rMessage = $this->markup->routableMessage($announce);
		$rMessage->prependPath(new Source(
			Source::SYSTEM,
			'mass-message',
			'Mass Message'
		));
		$this->messageHub->handle($rMessage);

		/** @var array<string,string> */
		$result = $this->massCallback([
			self::PREF_MSGS => function (string $name) use ($massMessage): void {
				$this->chatBot->sendMassTell($massMessage, $name);
			},
		]);
		$context->reply($this->getMassResultPopup($result));
	}

	/**
	 * Send a mass message to every member of this bot,
	 * except for those who are already in the private channel
	 * and also invite them to the bot's private channel
	 */
	#[NCA\HandlesCommand('massinv')]
	#[NCA\Help\Group('massmessaging')]
	public function massInvCommand(CmdContext $context, InlineContent $message): void {
		if (($cooldownMsg = $this->massMsgRateLimitCheck()) !== null) {
			$context->reply($cooldownMsg);
			return;
		}
		$announce = $this->buildAnnouncement('Invite', $context->char->name, $message);
		$massMessage = B::append($announce, ' :: ', $this->getMassMsgOptInOutLink());
		$rMessage = $this->markup->routableMessage($announce);
		$rMessage->prependPath(new Source(
			Source::SYSTEM,
			'mass-invite',
			'Mass Invite'
		));
		$this->messageHub->handle($rMessage);

		/** @var array<string,string> */
		$result = $this->massCallback([
			self::PREF_MSGS => function (string $name) use ($massMessage): void {
				$this->chatBot->sendMassTell($massMessage, $name);
			},
			self::PREF_INVITES => function (string $name): void {
				if (null === ($uid = $this->chatBot->getUid($name))) {
					return;
				}
				$this->chatBot->sendPackage(
					package: new Package\Out\PrivateChannelInvite(charId: $uid)
				);
			},
		]);
		$msg = $this->getMassResultPopup($result);
		$context->reply($msg);
	}

	/**
	 * Run a callback for all users that are members, online but not in
	 * our private channel.
	 *
	 * @param array<string,callable> $callback
	 *
	 * @phpstan-param array<string,callable(string):void> $callback
	 *
	 * @return array<string,string> array(name => status)
	 */
	public function massCallback(array $callback): array {
		$online = $this->buddylistManager->getOnline();
		$result = [];
		foreach ($online as $name) {
			$uid = $this->chatBot->getUid($name);
			if (!isset($uid) || $this->banController->isOnBanlist($uid)) {
				continue;
			}
			if ($name === $this->config->main->character
				|| !$this->accessManager->checkAccess($name, AccessLevel::Member)) {
				continue;
			}
			if ($this->chatBot->inChatlist($name)) {
				$result[$name] = static::IN_CHAT;
				continue;
			}
			if ($this->myOrg->isMember($name)) {
				$result[$name] = static::IN_ORG;
				continue;
			}
			foreach ($callback as $pref => $closure) {
				if ($this->preferences->get($name, $pref) === 'no') {
					$result[$name] = static::BLOCKED;
					continue;
				}
				$closure($name);
				$result[$name] ??= static::SENT;
			}
		}
		return $result;
	}

	/** Show your mass-message and mass-invite preferences */
	#[NCA\HandlesCommand('massmsgs')]
	#[NCA\HandlesCommand('massinvites')]
	#[NCA\Help\Group('massmessaging')]
	public function massMessagesOverviewCommand(CmdContext $context): void {
		$this->showMassPreferences($context);
	}

	/** Enable or disable receiving of mass-messages */
	#[NCA\HandlesCommand('massmsgs')]
	#[NCA\Help\Group('massmessaging')]
	public function massMessagesOnCommand(CmdContext $context, bool $status): void {
		$value = $status ? 'yes' : 'no';
		$this->preferences->save($context->char->name, static::PREF_MSGS, $value);
		$context->reply(B::formatSuccess(
			'You will {state} mass messages from this bot.',
			state: $status ? B::on('again receive') : B::off('no longer receive'),
		));
	}

	/** Enable or disable receiving of mass-invites */
	#[NCA\HandlesCommand('massinvites')]
	#[NCA\Help\Group('massmessaging')]
	public function massInvitesOnCommand(CmdContext $context, bool $status): void {
		$value = $status ? 'yes' : 'no';
		$this->preferences->save($context->char->name, static::PREF_INVITES, $value);
		$context->reply(B::formatSuccess(
			'You will {state} mass invites from this bot.',
			state: $status ? B::on('again receive') : B::off('no longer receive'),
		));
	}

	#[
		NCA\NewsTile(
			name: 'massmsg-settings',
			description: "Shows your current settings for mass messages and -invites\n".
				'as well with links to change these',
			example: '<section title="Mass messages">'.
				"[<on>On</on>] [<u>Off</u>] Receive Mass messages\n".
				'[<u>On</u>] [<off>Off</off>] Receive Mass invites'.
				'</section>'
		)
	]
	public function massMsgNewsTile(string $sender): Content {
		$msgs = $this->preferences->get($sender, static::PREF_MSGS);
		$invs = $this->preferences->get($sender, static::PREF_INVITES);
		return B::section(
			'Mass messages',
			B::p(
				B::join([
					$this->prefRow('massmsgs', $msgs, 'Receive Mass messages'),
					$this->prefRow('massinvites', $invs, 'Receive Mass invites'),
				], B::br()),
			),
		);
	}

	/**
	 * Turn the result of a massCallback() into a nice popup
	 *
	 * @param array<string,string> $result
	 */
	protected function getMassResultPopup(array $result): Content {
		ksort($result);
		$statuses = [
			static::BLOCKED => B::red('blocked by preferences'),
			static::IN_CHAT => B::green('read in chat'),
			static::IN_ORG  => B::green('read in org'),
			static::SENT    => B::green('message sent'),
		];
		$numSent = 0;
		$numInChat = 0;
		$numInOrg = 0;
		$numBlocked = 0;
		$dl = B::dl();
		foreach ($result as $player => $action) {
			if ($action === static::BLOCKED) {
				$numBlocked++;
			} elseif ($action === static::IN_CHAT) {
				$numInChat++;
			} elseif ($action === static::IN_ORG) {
				$numInOrg++;
			} elseif ($action === static::SENT) {
				$numSent++;
			}
			$dl->addField($player, B::dd($statuses[$action] ?? null, emphasised: false));
		}
		$person = static function (int $num): string {
			return ($num === 1) ? 'person' : 'people';
		};
		$isAre = static function (int $num): string {
			return ($num === 1) ? 'is' : 'are';
		};
		$pieces = [
			'Your message was sent to ',
			B::strong($numSent),
			' ' . $person($numSent) . ' and read by ',
			B::strong($numInChat),
			' ' . $person($numInChat) . ' in the private channel',
		];
		if ($numInOrg > 0) {
			$pieces[] = ' and by ';
			$pieces[] = B::strong($numInOrg);
			$pieces[] = ' ' . $person($numInOrg) . ' in the org chat';
		}
		$pieces[] = '.';
		if ($numBlocked > 0) {
			$pieces[] = " {$numBlocked} " . $person($numBlocked) . ' ' . $isAre($numBlocked).
				' blocking mass messages';
		}
		$summary = B::document(B::success(...$pieces));
		if (count($result) === 0) {
			return $summary;
		}
		$window = B::window('Messaging details')->add(
			B::section('Result of your mass message')->add($dl),
		);
		return B::append($summary, ' :: ', $window->link());
	}

	/** Show a character their current mass message and -invite preferences */
	protected function showMassPreferences(CmdContext $context): void {
		$character = $context->char->name;
		$msgs = $this->preferences->get($character, static::PREF_MSGS);
		$invs = $this->preferences->get($character, static::PREF_INVITES);
		$window = B::window('Your current mass message preferences')->add(
			B::section('Current preferences')->add(
				B::p(
					B::join([
						$this->prefRow('massmsgs', $msgs, 'Mass messages'),
						$this->prefRow('massinvites', $invs, 'Mass invites'),
					], B::br()),
				),
			),
		);
		$context->reply($window->asDocument());
	}

	/** A bracketed [On] [Off] row of links for one preference */
	private function prefRowLinks(string $command, string $label): InlineContent {
		return B::text(
			'[',
			B::cmd("{$command} on", 'On'),
			'] [',
			B::cmd("{$command} off", 'Off'),
			']  ',
			$label,
		);
	}

	/**
	 * A bracketed [On] [Off] row for one preference, where the current state
	 * is shown as a coloured label instead of a link
	 */
	private function prefRow(string $command, ?string $status, string $label): InlineContent {
		$on = $status === 'no' ? B::cmd("{$command} on", 'On') : B::on('On');
		$off = $status === 'no' ? B::off('Off') : B::cmd("{$command} off", 'Off');
		return B::text('[', $on, '] [', $off, ']  ', $label);
	}

	/**
	 * The announcement of a mass message or -invite: the message in the mass message
	 * colour, with `{kind} from {name}: ` in front of its first line
	 */
	private function buildAnnouncement(string $kind, string $name, InlineContent $message): Document {
		return B::prepend(
			B::tint(B::document($message), $this->massMessageColor()),
			B::strong("{$kind} from ", $name),
			': ',
		);
	}
}
