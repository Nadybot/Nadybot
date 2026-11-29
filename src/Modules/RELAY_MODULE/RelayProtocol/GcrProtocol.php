<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol;

use AO\Markup\{Content, Document};
use Closure;
use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	DBSchema\Player,
	Markup,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Registry,
	Routing\Character,
	Routing\Events\Online,
	Routing\RoutableEvent,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	SettingManager,
	Util,
};
use Nadybot\Core\Config\BotConfig;
use Nadybot\Modules\{
	ONLINE_MODULE\OnlineController,
	RELAY_MODULE\Relay,
	RELAY_MODULE\RelayMessage,
};
use Revolt\EventLoop;
use stdClass;

/**
 * This is the protocol that BeBot speaks natively.
 * It supports sharing online lists and basic colorization.
 * Nadybot only support colorization of messages from the
 * org and guest chat and not the BeBot native encryption.
 */
#[NCA\RelayProtocol(name: 'gcr')]
class GcrProtocol implements RelayProtocolInterface {
	protected static int $supportedFeatures = self::F_ONLINE_SYNC;

	protected Relay $relay;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private OnlineController $onlineController;

	#[NCA\Inject]
	private BotConfig $config;

	/**
	 * @param string $command    The command we send with each packet
	 * @param string $prefix     The prefix we send with each packet, e.g. "!" or ""
	 * @param bool   $syncOnline Sync the online list with the other bots of this relay
	 * @param bool   $spamOnline Send messages that people in your org go online or offline
	 */
	public function __construct(
		#[NCA\Param] protected string $command='gcr',
		#[NCA\Param] protected string $prefix='',
		#[NCA\Param(name: 'sync-online')] protected bool $syncOnline=true,
		#[NCA\Param(name: 'send-logon')] protected bool $spamOnline=false
	) {
	}

	public function send(RoutableEvent $event): array {
		if ($event->getEvent() === RoutableEvent::TYPE_MESSAGE) {
			return $this->renderMessage($event);
		}
		if ($event->getEvent() === RoutableEvent::TYPE_EVENT) {
			/** @var stdClass $llEvent */
			$llEvent = $event->getData();
			if (isset($llEvent->type) && ($llEvent->type === Online::TYPE)) {
				return $this->renderUserState($event);
			}
		}
		return [];
	}

	/** @return list<string> */
	public function renderMessage(RoutableEvent $event): array {
		$path = $event->getPath();
		$hops = [];
		$lastHop = null;
		foreach ($path as $hop) {
			$hopText = $hop->render($lastHop);
			if (isset($hopText)) {
				$hops []= "##relay_channel##[{$hopText}]##end##";
			}
		}
		$senderLink = '';
		$character = $event->getCharacter();
		if (isset($character) && Util::isValidSender($character->name)) {
			$senderLink = "##relay_name##{$character->name}:##end##";
		}
		$data = $event->getData();
		if ($data instanceof Content || $data instanceof Document) {
			$data = Registry::getInstance(Markup::class)->bbml($data)[0];
		}
		if (!is_string($data)) {
			return [];
		}
		$pages = (array)Blob::create($data)->render(formatMessage: true);
		return array_map(
			fn (string $page): string => $this->prefix.$this->command . ' '.
				implode(' ', $hops) . " {$senderLink} ". '##relay_message##'.
				$page . '##end##',
			$pages
		);
	}

	/** @return list<string> */
	public function renderUserState(RoutableEvent $event): array {
		$data = $event->getData();
		if (!isset($data) || !is_object($data)) {
			return [];
		}
		$character = null;
		if (property_exists($data, 'char')) {
			$character = $data->char;
		}

		/** @var ?Character $character */
		if (!isset($character) || !Util::isValidSender($character->name??-1)) {
			return [];
		}
		EventLoop::queue(function () use ($character, $event): void {
			$player = $this->playerManager->byName($character->name);
			if (!isset($player)) {
				return;
			}
			$send = [];
			if (($msg = $this->getBeBotLogonOffMsg($player, $event)) !== null) {
				$send []= $msg;
			}
			if (($msg = $this->getBeBotLogonOffStatus($player, $event)) !== null) {
				$send []= $msg;
			}
			if (count($send)) {
				$this->relay->receiveFromMember($this, $send);
			}
		});
		return [];
	}

	public function receive(RelayMessage $message): ?RoutableEvent {
		if (!count($message->packages)) {
			return null;
		}
		$data = array_shift($message->packages);
		$command = preg_quote($this->command, '/');
		if (!count($matches = Safe::pregMatch("/^.?{$command} (.+)/s", $data))) {
			if (count($matches = Safe::pregMatch("/^.?{$command}c (.+)/s", $data))) {
				return $this->handleOnlineCommands($message->sender, $matches[1]);
			}
			return null;
		}
		if (Safe::pregMatches('/##logon_log(on|off)_spam##/s', $data)) {
			return $this->handleLogonSpam($message->sender, $data);
		}
		$data = $matches[1];
		$r = new RoutableMessage(Blob::LITERAL . $data);
		while (count($matches = Safe::pregMatch("/^\s*\[##relay_channel##(.*?)##end##\]\s*/s", $data))) {
			if (Safe::pregMatches('/ Guest$/', $matches[1])) {
				$source = new Source(
					Source::ORG,
					substr($matches[1], 0, -6)
				);
				$r->appendPath($source);
				if (isset($message->sender)) {
					$source = new Source(
						Source::PRIV,
						$message->sender,
						'Guest'
					);
					$r->appendPath($source);
				}
			} else {
				$source = new Source(
					count($r->path) ? Source::PRIV : Source::ORG,
					$matches[1]
				);
				$r->appendPath($source);
			}
			$data = Safe::pregReplace("/^\s*\[##relay_channel##(.*?)##end##\]\s*/s", '', $data);
		}
		while (count($matches = Safe::pregMatch("/^\s*##relay_channel##\[(.*?)\]##end##\s*/s", $data))) {
			if (Safe::pregMatches('/ Guest$/', $matches[1])) {
				$source = new Source(
					Source::ORG,
					substr($matches[1], 0, -6)
				);
				$r->appendPath($source);
				if (isset($message->sender)) {
					$source = new Source(
						Source::PRIV,
						$message->sender,
						'Guest'
					);
					$r->appendPath($source);
				}
			} else {
				$source = new Source(
					count($r->path) ? Source::PRIV : Source::ORG,
					$matches[1]
				);
				$r->appendPath($source);
			}
			$data = Safe::pregReplace("/^\s*##relay_channel##\[(.*?)\]##end##\s*/s", '', $data);
		}
		if (count($matches = Safe::pregMatch("/\s*##relay_name##([a-zA-Z0-9_-]+)(.*?)##end##\s*/s", $data))) {
			$r->setCharacter(new Character($matches[1]));
			$data = Safe::pregReplace("/\s*##relay_name##([a-zA-Z0-9_-]+)(.*?)##end##\s*/", '', $data);
		}
		if (count($matches = Safe::pregMatch("/\s*##relay_message##(.*)##end##$/s", $data))) {
			$r->setData(Blob::LITERAL . $this->replaceBeBotColors($matches[1]));
		}
		return $r;
	}

	public function handleLogonSpam(?string $sender, string $text): ?RoutableEvent {
		if (!count($matches = Safe::pregMatch('/##logon_log(off|on)_spam##(.+)##end##$/s', $text))) {
			return null;
		}
		$online = new Online(
			online: $matches[1] === 'on',
			message: Blob::LITERAL . $this->replaceBeBotColors($matches[2]),
			renderPath: false,
		);
		$r = new RoutableEvent(
			type: RoutableEvent::TYPE_EVENT,
			path: [],
			data: $online
		);
		return $r;
	}

	public function handleOnlineCommands(?string $sender, string $text): ?RoutableEvent {
		if (!isset($sender) || !$this->syncOnline) {
			return null;
		}
		if (count($matches = Safe::pregMatch("/^buddy (?<status>\d) (?<char>.+?) (?<where>[^ ]+)( \d+)?$/", $text))) {
			$callback = ($matches['status'] === '1')
				? Closure::fromCallable([$this->relay, 'setOnline'])
				: Closure::fromCallable([$this->relay, 'setOffline']);
			EventLoop::queue(function () use ($matches, $callback, $sender): void {
				$player = $this->playerManager->byName($sender);
				if (!isset($player)) {
					return;
				}
				$channel = (isset($player->guild) && strlen($player->guild))
						? ($matches['where'] === 'pg'
							? "{$player->guild} Guest"
							: "{$player->guild}")
						: "{$player->name}";
				$callback($player->name, $channel, $matches['char']);
			});
		} elseif (count($matches = Safe::pregMatch('/^online (.+)$/', $text))) {
			EventLoop::queue(function () use ($matches, $sender): void {
				$player = $this->playerManager->byName($sender);
				if (!isset($player)) {
					return;
				}
				$chars = explode(';', $matches[1]);
				foreach ($chars as $char) {
					[$name, $where, $rank] = [...explode(',', $char), null, null];

					/** @psalm-suppress DocblockTypeContradiction */
					if (!isset($name)) {
						continue;
					}
					$this->relay->setOnline(
						$player->name,
						(!isset($player->guild) || !strlen($player->guild))
							? ($where === 'pg'
								? "{$player->guild} Guest"
								: "{$player->guild}")
							: "{$player->name}",
						$name
					);
				}
			});
		} elseif (count($matches = Safe::pregMatch('/^onlinereq$/', $text))) {
			$onlineList = $this->getOnlineList();
			if (isset($onlineList)) {
				$data = $this->getOnlineList();
				if (isset($data)) {
					$this->relay->receiveFromMember(
						$this,
						[$data]
					);
				}
			}
		}
		return null;
	}

	public function getOnlineList(): ?string {
		$chunks = [];
		$onlineOrg = $this->onlineController->getPlayers('guild', $this->config->main->character);
		foreach ($onlineOrg as $char) {
			$chunks []= "{$char->name},gc,{$char->guild_rank_id}";
		}
		$onlineOrg = $this->onlineController->getPlayers('priv', $this->config->main->character);
		foreach ($onlineOrg as $char) {
			$chunks []= "{$char->name},pg";
		}
		if (!count($chunks)) {
			return null;
		}
		return $this->prefix.$this->command . 'c online ' . implode(';', $chunks);
	}

	/** Parse and replace BeBot-style color-codes (##red##) with their actual colors (<font>) */
	public function replaceBeBotColors(string $text): string {
		$colors = [
			'aqua'         => '#00FFFF',
			'beige'        => '#FFE3A1',
			'black'        => '#000000',
			'blue'         => '#0000FF',
			'bluegray'     => '#8CB6FF',
			'bluesilver'   => '#9AD5D9',
			'brown'        => '#999926',
			'darkaqua'     => '#2299FF',
			'darklime'     => '#00A651',
			'darkorange'   => '#DF6718',
			'darkpink'     => '#FF0099',
			'forestgreen'  => '#66AA66',
			'fuchsia'      => '#FF00FF',
			'gold'         => '#CCAA44',
			'gray'         => '#808080',
			'green'        => '#008000',
			'lightbeige'   => '#FFFFC9',
			'lightfuchsia' => '#FF63FF',
			'lightgray'    => '#D9D9D2',
			'lightgreen'   => '#00DD44',
			'brightgreen'  => '#00F000',
			'lightmaroon'  => '#FF0040',
			'lightteal'    => '#15E0A0',
			'dullteal'     => '#30D2FF',
			'lightyellow'  => '#DEDE42',
			'lime'         => '#00FF00',
			'maroon'       => '#800000',
			'navy'         => '#000080',
			'olive'        => '#808000',
			'orange'       => '#FF7718',
			'pink'         => '#FF8CFC',
			'purple'       => '#800080',
			'red'          => '#FF0000',
			'redpink'      => '#FF61A6',
			'seablue'      => '#6699FF',
			'seagreen'     => '#66FF99',
			'silver'       => '#C0C0C0',
			'tan'          => '#DDDD44',
			'teal'         => '#008080',
			'white'        => '#FFFFFF',
			'yellow'       => '#FFFF00',
			'omni'         => '#00FFFF',
			'clan'         => '#FF9933',
			'neutral'      => '#FFFFFF',
		];
		$hlColor = $this->settingManager->getString('default_highlight_color') ?? '';
		if (count($matches = Safe::pregMatch('/(#[A-F0-9]{6})/i', $hlColor))) {
			$colors['highlight'] = $matches[1];
		}

		$colorAliases = [
			'admin'          => 'pink',
			'cash'           => 'gold',
			'ccheader'       => 'white',
			'cctext'         => 'lightgray',
			'clan'           => 'brightgreen',
			'emote'          => 'darkpink',
			'error'          => 'red',
			'feedback'       => 'yellow',
			'gm'             => 'redpink',
			'infoheader'     => 'lightgreen',
			'infoheadline'   => 'tan',
			'infotext'       => 'forestgreen',
			'infotextbold'   => 'white',
			'megotxp'        => 'yellow',
			'meheald'        => 'bluegray',
			'mehitbynano'    => 'white',
			'mehitother'     => 'lightgray',
			'menubar'        => 'lightteal',
			'misc'           => 'white',
			'monsterhitme'   => 'red',
			'mypet'          => 'orange',
			'newbie'         => 'seagreen',
			'news'           => 'brightgreen',
			'none'           => 'fuchsia',
			'npcchat'        => 'bluesilver',
			'npcdescription' => 'yellow',
			'npcemote'       => 'lightbeige',
			'npcooc'         => 'lightbeige',
			'npcquestion'    => 'lightgreen',
			'npcsystem'      => 'red',
			'npctrade'       => 'lightbeige',
			'otherhitbynano' => 'bluesilver',
			'otherpet'       => 'darkorange',
			'pgroup'         => 'white',
			'playerhitme'    => 'red',
			'seekingteam'    => 'seablue',
			'shout'          => 'lightbeige',
			'skillcolor'     => 'beige',
			'system'         => 'white',
			'team'           => 'seagreen',
			'tell'           => 'aqua',
			'tooltip'        => 'black',
			'tower'          => 'lightfuchsia',
			'vicinity'       => 'lightyellow',
			'whisper'        => 'dullteal',
			'logon_level'    => 'highlight',
			'logon_ailevel'  => 'lightgreen',
			'logon_organization' => 'highlight',
		];
		$colorizedText = Safe::pregReplaceCallback(
			'/##([a-zA-Z_]+)##/',
			/** @param string[] $matches */
			static function (array $matches) use ($colorAliases, $colors): string {
				$color = strtolower($matches[1]);
				if (isset($colorAliases[$color])) {
					$color = $colorAliases[$color];
				}
				if (isset($colors[$color])) {
					return "<font color={$colors[$color]}>";
				} elseif ($color === 'end') {
					return '</font>';
				}
				return $matches[0];
			},
			$text
		);
		return $colorizedText;
	}

	public function init(callable $callback): array {
		$callback();
		if ($this->syncOnline) {
			return array_values(Safe::removeNull([
				$this->getOnlineList(),
				$this->prefix.$this->command . 'c onlinereq',
			]));
		}
		return [];
	}

	public function deinit(callable $callback): array {
		$callback();
		return [];
	}

	public function setRelay(Relay $relay): void {
		$this->relay = $relay;
	}

	public static function supportsFeature(int $feature): bool {
		return (static::$supportedFeatures & $feature) === $feature;
	}

	protected function getBeBotLogonOffStatus(Player $player, RoutableEvent $event): ?string {
		if (!$this->syncOnline) {
			return null;
		}
		$path = $event->getPath();
		if (!count($path)) {
			return null;
		}
		$data = $event->getData();
		if (!isset($data) || !($data instanceof \stdClass) || !isset($data->online)) {
			return null;
		}
		$lastHop = $path[count($path)-1];
		$onlineUpdate = $this->prefix.$this->command . 'c buddy '.
			(int)$data->online . " {$player->name} ";
		if ($lastHop->type === Source::ORG) {
			return $onlineUpdate . "gc {$player->guild_rank_id}";
		} elseif ($lastHop->type === Source::PRIV) {
			return $onlineUpdate . 'pg';
		}
		return null;
	}

	protected function getBeBotLogonOffMsg(Player $player, RoutableEvent $event): ?string {
		if (!$this->spamOnline) {
			return null;
		}
		$path = $event->getPath();
		if (!count($path)) {
			return null;
		}
		$lastHop = $path[count($path)-1] ?? null;
		if (!isset($lastHop) || $lastHop->type !== Source::ORG) {
			return null;
		}
		$data = $event->getData();
		if (!($data instanceof \stdClass) || !isset($data->online)) {
			return null;
		}
		if (!$data->online) {
			return $this->prefix.$this->command . ' '.
				"##logon_logoff_spam##{$player->name} logged off##end##";
		}
		$msg = $this->prefix.$this->command . ' '.
			'##logon_logon_spam##'.
			"##highlight##{$player->name}##end## ".
			"(Lvl ##logon_level##{$player->level}##end##/".
			"##logon_ailevel##{$player->ai_level}##end## ".
			$player->faction->value;
		if (isset($player->profession)) {
			$msg .= ' ' . $player->profession->value;
		}
		if (strlen($player->guild??'')) {
			$msg .= ", ##logon_organization##{$player->guild_rank} ".
			"of {$player->guild}##end##";
		}
		$msg .= ') logged On##end##';
		return $msg;
	}
}
