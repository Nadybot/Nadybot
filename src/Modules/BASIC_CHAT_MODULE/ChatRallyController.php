<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	EventManager,
	Events\JoinMyPrivEvent,
	ModuleInstance,
	Nadybot,
	Safe,
	SettingManager,
	Types\AccessLevel,
	Types\CommandReply,
	Types\Playfield,
	Types\SettingMode,
};

/**
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'rally',
		accessLevel: AccessLevel::Guest,
		description: 'Shows the rally waypoint',
	),
	NCA\DefineCommand(
		command: ChatRallyController::CMD_RALLY_SET,
		accessLevel: AccessLevel::RaidLeader,
		description: 'Sets the rally waypoint',
	),
]
class ChatRallyController extends ModuleInstance {
	public const string CMD_RALLY_SET = 'rally set/clear';

	/** Rally waypoint for topic */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $rally = '';

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	/** Display the current rally location */
	#[NCA\HandlesCommand('rally')]
	public function rallyCommand(CmdContext $context): void {
		$this->replyCurrentRally($context);
	}

	/** Clear the current rally location */
	#[NCA\HandlesCommand(self::CMD_RALLY_SET)]
	public function rallyClearCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('clear')] string $action
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->clear();
		$context->reply(B::success('Rally has been cleared.'));
		$rEvent = new SyncRallyClearEvent(
			owner: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($rEvent);
	}

	/** Set the rally waypoint */
	#[NCA\HandlesCommand(self::CMD_RALLY_SET)]
	#[NCA\Help\Example('rally 10.9 x 30 x 560')]
	#[NCA\Help\Example('rally 10.9 . 30 . 4HO')]
	#[NCA\Help\Example('rally 10.9, 30, 560')]
	public function rallySet2Command(
		CmdContext $context,
		#[NCA\Parameter\Regexp("[0-9.]+\s*(?:[x,.]*)")] string $x,
		#[NCA\Parameter\Regexp("[0-9.]+\s*(?:[x,.]*)")] string $y,
		#[NCA\Parameter\WordStr] string $playfield
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		/** @mago-ignore analysis:invalid-type-cast */
		$xCoords = (float)$x;

		/** @mago-ignore analysis:invalid-type-cast */
		$yCoords = (float)$y;

		$playfieldName = $playfield;
		if (is_numeric($playfield)) {
			$playfieldId = (int)$playfield;
			$playfieldName = (string)$playfieldId;

			$pfObj = Playfield::tryFrom($playfieldId);
			if ($pfObj !== null && $pfObj !== Playfield::Unknown) {
				$playfieldName = $pfObj->short();
			}
		} else {
			$pfObj = Playfield::tryFromName($playfieldName);
			if ($pfObj === null) {
				$context->reply(B::formatError('Could not find playfield <kbd>{pf}</kbd>.', pf: $playfieldName));
				return;
			}
			$playfieldId = $pfObj->value;
		}
		$this->set($playfieldName, $playfieldId, (string)$xCoords, (string)$yCoords);
		$this->replyCurrentRally($context);
		$rEvent = new SyncRallySetEvent(
			x: (int)round($xCoords),
			y: (int)round($yCoords),
			pf: $playfieldId,
			owner: $context->char->name,
			name: $playfieldName,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($rEvent);
	}

	/** Set the rally waypoint */
	#[NCA\HandlesCommand(self::CMD_RALLY_SET)]
	#[NCA\Help\Example('rally (10.9 30.0 y 20.1 550)')]
	public function rallySet1Command(CmdContext $context, string $pasteFromF9): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		if (count($matches = Safe::pregMatch("/(\d+\.\d) (\d+\.\d) y \d+\.\d (\d+)/", $pasteFromF9)) === 4) {
			$xCoords = $matches[1];
			$yCoords = $matches[2];
			$playfieldId = (int)$matches[3];
		} else {
			$context->reply(B::error('This does not look like full coordinates. Please press shift+F9 and paste the first line starting with a dash.'));
			return;
		}

		$name = (string)$playfieldId;
		$playfield = Playfield::tryFrom($playfieldId);
		if ($playfield !== null && $playfield !== Playfield::Unknown) {
			$name = $playfield->short();
		}
		$this->set($name, $playfieldId, $xCoords, $yCoords);
		$this->replyCurrentRally($context);

		$rEvent = new SyncRallySetEvent(
			/** @mago-ignore analysis:invalid-type-cast */
			x: (int)round((float)$xCoords),
			/** @mago-ignore analysis:invalid-type-cast */
			y: (int)round((float)$yCoords),
			pf: $playfieldId,
			name: $name,
			owner: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($rEvent);
	}

	/** Handle synced rally sets */
	#[NCA\HandlesEvent]
	public function handleExtRallySet(SyncRallySetEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->set($event->name, $event->pf, (string)$event->x, (string)$event->y);
	}

	/** Handle synced rally clears */
	#[NCA\HandlesEvent]
	public function handleExtRallyClear(SyncRallyClearEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->clear();
	}

	/** Sends rally to players joining the private channel */
	#[NCA\HandlesEvent]
	public function sendRally(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;

		$rally = $this->get();
		if (isset($rally)) {
			$this->chatBot->sendMassTell($rally, $sender);
		}
	}

	public function set(string $name, int $playfieldId, string $xCoords, string $yCoords): ?Content {
		/** @psalm-suppress MixedArgument */
		$this->settingManager->save('rally', implode(':', array_map('strval', func_get_args())));

		return $this->get();
	}

	public function get(): ?Content {
		$rally = self::parseRally($this->rally);
		if (!isset($rally)) {
			return null;
		}
		[$name, $playfieldId, $xCoords, $yCoords] = $rally;
		$title = "Rally: {$xCoords}x{$yCoords} {$name}";
		$window = B::window($title)->add(
			B::p('Click here to use rally: ', self::waypoint($xCoords, $yCoords, $playfieldId, $title)),
			B::p(B::cmd('rally clear', 'Clear Rally')),
		);
		return $window->asDocument();
	}

	public function clear(): void {
		$this->settingManager->save('rally', '');
	}

	public function replyCurrentRally(CommandReply $sendto): void {
		$rally = $this->get();
		if (!isset($rally)) {
			$sendto->reply(B::text('No rally set.'));
			return;
		}
		$sendto->reply($rally);
	}

	#[
		NCA\NewsTile(
			name: 'rally',
			description: 'Will show a waypoint-link to the current rally-point - if any',
			example: '<section title="Rally">'.
				'We are rallying <u>here</u>'.
				'</section>'
		)
	]
	public function rallyTile(string $sender): ?Content {
		$rally = self::parseRally($this->rally);
		if (!isset($rally)) {
			return null;
		}
		[, $playfieldId, $xCoords, $yCoords] = $rally;
		return B::section('Rally', B::p('We are rallying ', self::waypoint($xCoords, $yCoords, $playfieldId, 'here')));
	}

	/**
	 * The stored rally "name:playfield id:x:y", or null if there is none or it is broken
	 *
	 * @return ?array{string,int,float,float}
	 */
	public static function parseRally(string $data): ?array {
		$parts = explode(':', $data);
		if (count($parts) !== 4) {
			return null;
		}
		[$name, $playfieldId, $x, $y] = $parts;
		if (!ctype_digit($playfieldId) || !is_numeric($x) || !is_numeric($y)) {
			return null;
		}
		return [$name, (int)$playfieldId, (float)$x, (float)$y];
	}

	/** A waypoint link to the stored coordinates, rounded to whole metres */
	private static function waypoint(float $x, float $y, int $playfieldId, string $label): InlineContent {
		return B::waypoint((int)round($x), (int)round($y), $playfieldId, $label);
	}
}
