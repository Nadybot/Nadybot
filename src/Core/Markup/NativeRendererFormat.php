<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

/**
 * The export formats that modules can register native widget renderers for
 *
 * The format of a renderer decides which exporter's output its render() result
 * becomes a part of. There is no `bbml`: the BbmlExporter expands every widget
 * to its fallback, as relays need the receiving bot's theme anyway.
 */
enum NativeRendererFormat: string {
	case Discord = 'discord';
	case Html = 'html';
}
