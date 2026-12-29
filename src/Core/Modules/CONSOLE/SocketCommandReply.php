<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONSOLE;

use Amp\Socket\ResourceSocket;
use AO\Markup\Content;
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Types\CommandReply,
};

use Throwable;

/** Sends replies as ANSI to a client of the management interface */
class SocketCommandReply implements CommandReply {
	#[NCA\Inject]
	private Markup $markup;

	public function __construct(private ResourceSocket $socket) {
	}

	/** {@inheritDoc} */
	public function reply(string|array|Content $msg): void {
		foreach (is_array($msg) ? $msg : [$msg] as $message) {
			$text = rtrim($this->markup->ansi($message, consoleLayout: true));
			try {
				$this->socket->write("{$text}\n");
			} catch (Throwable) {
			}
		}
	}
}
