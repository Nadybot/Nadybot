<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PROFILE;

use AO\Markup\{Content, Document};
use Nadybot\Core\{Markup, Registry, Types\CommandReply};

class ProfileCommandReply implements CommandReply {
	public string $result = '';

	/** {@inheritDoc} */
	public function reply(string|array|Content|Document $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $chunk) {
			if ($chunk instanceof Content || $chunk instanceof Document) {
				$chunk = $markup->bbml($chunk)[0];
			}
			$this->result .= $chunk . "\n";
		}
	}
}
