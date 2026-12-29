<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol;

use AO\Markup\InlineContent;

/** A relay protocol that has several versions */
interface VersionedProtocol {
	/** Which version is being sent, and why it is not the latest */
	public function describeVersion(): InlineContent;
}
