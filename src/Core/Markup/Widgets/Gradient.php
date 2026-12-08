<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\Node\{Color, Emoji, Fragment, Node, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget};
use Nadybot\Core\Safe;

/**
 * Text in changing colours, for decoration like announcements
 *
 *   <gradient style="rainbow">CONGRATULATIONS!</gradient>
 *   <gradient from="#000000" to="#FFEEDD">Fading in</gradient>
 *
 * The text is coloured in chunks of $chunk characters. A style repeats its
 * colours, from and to blend from one colour to the other over the whole
 * text. Only the text directly inside the gradient is coloured; elements in
 * it keep their own look.
 *
 * A style has an emoji on both sides of the text, which only targets that
 * can show emojis show: the game shows the colours, Discord the emojis and
 * the text, HTML both. A gradient without a style is just text there.
 */
#[AsWidget('gradient', void: false)]
final class Gradient implements Widget {
	public function __construct(
		/** A predefined sequence of colours; wins over from and to */
		public readonly ?GradientStyle $style=null,
		/** The colour of the first chunk, #RRGGBB */
		public readonly ?string $from=null,
		/** The colour of the last chunk, #RRGGBB */
		public readonly ?string $to=null,
		/** How many characters get the same colour */
		public readonly int $chunk=1,
	) {
	}

	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		$colored = $this->colored($ctx, ...$children);
		$emoji = $this->style?->emoji();
		if (!isset($emoji)) {
			return $colored;
		}
		// The spaces go with the emojis, so the game shows no stray space
		return new Fragment(new Emoji("{$emoji} ", ''), $colored, new Emoji(" {$emoji}", ''));
	}

	/** The text in the colours of the gradient, without the emojis of its style */
	public function colored(ExpansionContext $ctx, Node ...$children): Fragment {
		$chunks = [];
		foreach ($children as $i => $child) {
			if ($child instanceof Text) {
				foreach (mb_str_split($child->text, max(1, $this->chunk)) as $chunk) {
					$chunks []= [$i, $chunk];
				}
			}
		}
		$colors = $this->colors(count($chunks));
		if (!isset($colors)) {
			$ctx->render->logger->warning('<gradient> needs a style, or the colours from and to as #RRGGBB');
			return new Fragment(...$children);
		}
		$nodes = [];
		$next = 0;
		foreach ($children as $i => $child) {
			if (!($child instanceof Text)) {
				$nodes []= $child;
				continue;
			}
			while ($next < count($chunks) && $chunks[$next][0] === $i) {
				$nodes []= new Color($colors[$next], new Text($chunks[$next][1]));
				$next++;
			}
		}
		return new Fragment(...$nodes);
	}

	/**
	 * The colour of each of $count chunks, or null if the gradient has none
	 *
	 * @return ?list<string>
	 */
	private function colors(int $count): ?array {
		if (isset($this->style)) {
			$style = $this->style->colors();
			$colors = [];
			for ($i = 0; $i < $count; $i++) {
				$colors []= $style[$i % count($style)];
			}
			return $colors;
		}
		$from = self::rgb($this->from);
		$to = self::rgb($this->to);
		if (!isset($from, $to)) {
			return null;
		}
		$colors = [];
		for ($i = 0; $i < $count; $i++) {
			$share = ($count > 1) ? $i / ($count - 1) : 0;
			$colors []= sprintf(
				'#%02X%02X%02X',
				...array_map(
					static fn (int $a, int $b): int => (int)round($a + ($b - $a) * $share),
					$from,
					$to,
				)
			);
		}
		return $colors;
	}

	/** @return ?array{int,int,int} */
	private static function rgb(?string $hex): ?array {
		if (!isset($hex) || !Safe::pregMatches('/^#[0-9a-f]{6}$/i', $hex)) {
			return null;
		}
		return [(int)hexdec(substr($hex, 1, 2)), (int)hexdec(substr($hex, 3, 2)), (int)hexdec(substr($hex, 5, 2))];
	}
}
