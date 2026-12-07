<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE;

use AO\Markup\{Build as B, Content};
use Closure;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	EventManager,
	ModuleInstance,
	Nadybot,
	Types\AccessLevel,
};
use Revolt\EventLoop;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'countdown',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Start a 5-second countdown',
		alias: 'cd'
	),
]
class CountdownController extends ModuleInstance {
	public const int LOC_PRIV = 1;
	public const int LOC_ORG = 2;

	/** Where to display countdowns received via tells */
	#[NCA\Setting\Options(options: [
		'Private channel' => self::LOC_PRIV,
		'Org channel' => self::LOC_ORG,
		'Private and Org channel' => self::LOC_PRIV|self::LOC_ORG,
	])]
	public int $cdTellLocation = self::LOC_PRIV;

	/** Default text to say at the end of a countdown */
	#[NCA\Setting\Text]
	public string $cdDefaultText = 'GO';

	/** How long is the cool-down between starting 2 countdowns */
	#[NCA\Setting\Time(options: ['6s', '15s', '30s', '1m', '5m'])]
	public int $cdCooldown = 30;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private EventManager $eventManager;

	private int $lastCountdown = 0;

	/** Start a 5s countdown timer with an optional custom message */
	#[NCA\HandlesCommand('countdown')]
	#[NCA\Help\Epilogue(
		'By default, this command can only be run once every 30s'
	)]
	public function countdownCommand(CmdContext $context, ?string $message): void {
		$message ??= $this->cdDefaultText;
		$cooldown = $this->cdCooldown;

		if ($this->lastCountdown >= (time() - $cooldown)) {
			$context->reply(B::formatError('You can only start a countdown once every {cooldown}.', cooldown: B::count($cooldown, 'second')));
			return;
		}

		$callback = [$context, 'reply'];
		if ($context->isDM()) {
			$callback = $this->getDmCallback();
		}
		$this->startCountdown($callback, $message);
		$sEvent = new SyncCdEvent(
			owner: $context->char->name,
			message: $message,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($sEvent);
	}

	/** @psalm-param callable(Content) $callback */
	public function startCountdown(callable $callback, string $message): void {
		$this->lastCountdown = time();

		for ($i = 5; $i > 0; $i--) {
			$msg = self::countdownLine($i);
			EventLoop::delay(6 - $i, static function (string $callbackId) use ($callback, $msg): void {
				$callback($msg);
			});
		}

		$msg = B::text('[', B::green("------> {$message} <-------"), ']');
		EventLoop::delay(6, static function (string $callbackId) use ($callback, $msg): void {
			$callback($msg);
		});
	}

	/** The line to show $remaining seconds before the countdown ends */
	public static function countdownLine(int $remaining): Content {
		$arrows = "-------> {$remaining} <-------";
		$line = match (true) {
			$remaining > 3 => B::red($arrows),
			$remaining > 1 => B::orange($arrows),
			default => B::yellow($arrows),
		};
		return B::text('[', $line, ']');
	}

	/** Process externally started countdowns */
	#[NCA\HandlesEvent]
	public function syncCountdown(SyncCdEvent $event): void {
		if (time() - $this->lastCountdown < 7) {
			return;
		}
		if ($event->isLocal()) {
			return;
		}
		$callback = $this->getDmCallback();
		$this->startCountdown($callback, $event->message);
	}

	/** @return Closure(Content):void */
	protected function getDmCallback(): Closure {
		return function (Content $text): void {
			if ($this->cdTellLocation & self::LOC_PRIV) {
				$this->chatBot->sendPrivate($text, true);
			}
			if ($this->cdTellLocation & self::LOC_ORG) {
				$this->chatBot->sendGuild($text, true);
			}
		};
	}
}
