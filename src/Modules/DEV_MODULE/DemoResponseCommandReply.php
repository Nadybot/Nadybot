<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\{Content};
use Nadybot\Core\{Safe, Types\CommandReply};

class DemoResponseCommandReply implements CommandReply {
	public function __construct(
		private string $source,
		private CommandReply $sendto,
		private string $botname
	) {
	}

	/** @param string|Content|list<string|Content> $msg */
	public function reply(string|array|Content $msg): void {
		foreach (is_array($msg) ? $msg : [$msg] as $page) {
			if ($page instanceof Content) {
				$this->sendto->reply($page);
				continue;
			}
			if ($this->source === 'aopriv') {
				$page = str_replace("chatcmd:///tell {$this->botname} ", 'chatcmd:///g <myname> <symbol>demo ', $page);
				$page = str_replace('chatcmd:///tell <myname> ', 'chatcmd:///g <myname> <symbol>demo ', $page);
			} elseif (count($matches = Safe::pregMatch("/^aopriv\((.+)\)$/", $this->source))) {
				$page = str_replace("chatcmd:///tell {$this->botname} ", "chatcmd:///g {$matches[1]} <symbol>demo ", $page);
				$page = str_replace('chatcmd:///tell <myname> ', "chatcmd:///g {$matches[1]} <symbol>demo ", $page);
			} elseif ($this->source === 'aoorg') {
				$page = str_replace("chatcmd:///tell {$this->botname} ", 'chatcmd:///o <symbol>demo ', $page);
				$page = str_replace('chatcmd:///tell <myname> ', 'chatcmd:///o <symbol>demo ', $page);
			}
			$this->sendto->reply($page);
		}
	}
}
