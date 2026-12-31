<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PROFILE;

use AO\Markup\{Content};
use Nadybot\Core\{Markup, Registry, Types\CommandReply};

/** Collects the replies of the commands a profile runs */
class ProfileCommandReply implements CommandReply {
	/** @var list<Content> */
	private array $replies = [];

	/** {@inheritDoc} */
	public function reply(string|array|Content $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $chunk) {
			$this->replies []= ($chunk instanceof Content) ? $chunk : $markup->document($chunk);
		}
	}

	/**
	 * The replies since the last call, as documents
	 *
	 * @return list<Content>
	 */
	public function take(): array {
		$replies = $this->replies;
		$this->replies = [];
		return $replies;
	}
}
