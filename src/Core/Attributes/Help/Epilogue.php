<?php declare(strict_types=1);

namespace Nadybot\Core\Attributes\Help;

use Attribute;

/**
 * Add an epilogue to the help page where this command is displayed.
 * An epilogue is a text at the bottom of a help page.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class Epilogue {
	/** @param string $text The text, as AoXml */
	public function __construct(
		public string $text,
	) {
	}
}
