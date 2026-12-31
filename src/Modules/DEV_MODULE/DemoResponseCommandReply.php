<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Content;
use Nadybot\Core\{Markup, Types\CommandReply};

/** Sends replies on with links that run in the channel the command was given in */
class DemoResponseCommandReply implements CommandReply {
	public function __construct(
		private CommandReply $sendto,
		private DemoLinks $links,
		private Markup $markup,
	) {
	}

	/** @param string|Content|list<string|Content> $msg */
	public function reply(string|array|Content $msg): void {
		foreach (is_array($msg) ? $msg : [$msg] as $page) {
			$this->sendto->reply($this->links->transform($this->markup->document($page), $this->markup->context()));
		}
	}
}
