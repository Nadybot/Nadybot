<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Context\RenderContext;
use AO\Markup\Document;
use AO\Markup\Node\{ClientCommandLink, CommandChannel, CommandDisplay, CommandLink, Node, Text};
use AO\Markup\Transform\{Transformer, Tree};
use AO\Markup\Widget\Builtin\Choice;
use AO\Markup\Widget\WidgetNode;
use Nadybot\Core\{Routing\Source, Safe};

/**
 * Makes the command links of a message run in the channel $source, with "demo" in front
 *
 * Only links that would send a tell are changed, and only if $source is the org chat or
 * a private channel. The options of a choice cannot be sent to the private channel of
 * someone else, they stay tells.
 */
final class DemoLinks implements Transformer {
	private ?CommandChannel $via = null;

	/** The name of the private channel if it is not the bot's own */
	private ?string $foreignChannel = null;

	public function __construct(string $source, string $botName, private string $symbol) {
		if ($source === Source::ORG) {
			$this->via = CommandChannel::Org;
		} elseif ($source === Source::PRIV) {
			$this->via = CommandChannel::Priv;
		} elseif (count($matches = Safe::pregMatch('/^' . Source::PRIV . "\((.+)\)$/", $source))) {
			if (strtolower($matches[1]) === strtolower($botName)) {
				$this->via = CommandChannel::Priv;
			} else {
				$this->foreignChannel = $matches[1];
			}
		}
	}

	public function transform(Document $document, RenderContext $context): Document {
		if (!isset($this->via) && !isset($this->foreignChannel)) {
			return $document;
		}
		return Tree::mapDocument($document, $this->map(...));
	}

	private function map(Node $node): Node {
		if ($node instanceof CommandLink && $node->via === CommandChannel::Tell && !$node->unavailable) {
			return $this->commandLink($node);
		}
		$node = Tree::mapChildren($node, $this->map(...));
		if (
			isset($this->via)
			&& $node instanceof WidgetNode
			&& $node->widget instanceof Choice
			&& $node->widget->via === CommandChannel::Tell
		) {
			$choice = new Choice("demo {$node->widget->command}", $this->via, $node->widget->inline);
			return new WidgetNode($choice, ...$node->children);
		}
		return $node;
	}

	private function commandLink(CommandLink $link): Node {
		// A generated link text would show the "demo", too
		$label = ($link->label instanceof CommandDisplay) ? $this->symbol . $link->text() : $link->label;
		if (isset($this->via)) {
			return new CommandLink([new Text('demo '), ...$link->command], $label, $this->via);
		}
		return new ClientCommandLink("/g {$this->foreignChannel} {$this->symbol}demo {$link->text()}", new Text($label));
	}
}
