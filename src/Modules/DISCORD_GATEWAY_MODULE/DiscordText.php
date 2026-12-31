<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use function Safe\mb_ord;
use AO\Markup\{Build as B, InlineContent};
use Closure;
use Nadybot\Core\Safe;

use Safe\Exceptions\PcreException;

/**
 * Reads what people write on Discord
 *
 * Discord has its own dialect of Markdown: HTML is text, every line break counts, and
 * users and custom emojis are written as <@id> and <:name:id>.
 */
final class DiscordText {
	/** What to show for an emoji in the game, by the emoji without its variation selector */
	private const array SMILEYS = [
		'☺' => ':-3',
		'🙂' => ':-)',
		'😊' => ':o)',
		'😀' => ':-D',
		'😁' => '^_^',
		'😂' => ":'-)",
		'😃' => ':-)',
		'😄' => 'xD',
		'😆' => 'xDD',
		'😍' => '(*_*)',
		'☹' => ':-<',
		'🙁' => ':o(',
		'😠' => '>:-[',
		'😡' => '>:-@',
		'😞' => ':-c',
		'😟' => ':-<',
		'😣' => '(>_<)',
		'😖' => '(>_<)>',
		'😢' => ":'-(",
		'😭' => 'T_T',
		'😨' => 'D-:',
		'😧' => '>:-|',
		'😦' => 'D:<',
		'😱' => ':panic:',
		'😫' => 'v.v',
		'😩' => 'v.v',
		'😮' => ':-O',
		'😯' => ':-o',
		'😲' => '>:O',
		'😗' => ':-*',
		'😙' => ':-*',
		'😚' => ':-*',
		'😘' => ':-*',
		'😉' => ';-)',
		'😜' => ';-P',
		'😛' => ':-P',
		'😝' => ':‑Þ',
		'🤑' => ':-$',
		'🤔' => ':S',
		'😕' => ':-\\',
		'😐' => ':-|',
		'😑' => '-_-',
		'😳' => ':$',
		'🤐' => ':-X',
		'😶' => ':-#',
		'😇' => 'O:-)',
		'👼' => 'O:-]',
		'😈' => '>:-)',
		'😎' => 'B-)',
		'😪' => '|-O',
		'😏' => ':-J',
		'😒' => '(-.-)',
		'😵' => '%-O',
		'🤕' => '%-|',
		'🤒' => ':-###',
		'😷' => ':-#',
		'🤢' => ':-X',
		'🤨' => 'o.O',
		'😬' => ':E',
		'🌹' => "@}‑;‑'‑‑‑",
		'❤' => '<3',
		'💔' => '<\\3',
		'😴' => 'zzZ',
		'🙄' => '(°_°)',
		'😅' => "^_^'",
		'🤦' => ':facepalm:',
		'🤷' => ':shrug:',
	];

	/** The formatting of Discord, and the text in between; the first one that matches wins */
	private const string TOKENS = '~'.
		'\\\\(?<escaped>[!-/:-@[-`{-\~])'.
		'|```(?:[a-z0-9_+-]*\n)?(?<block>.+?)\n?```'.
		'|`(?<code>[^`]+)`'.
		'|\*\*(?<bold>.+?)\*\*(?!\*)'.
		'|\*(?!\s)(?<italic>(?:\\\\.|\*\*[^*]+\*\*|[^*\\\\])+?)(?<!\s)\*'.
		'|\[(?<label>[^\]\n]+)\]\(<?(?<url>https?://[^\s<>)]+)>?\)'.
		'|<(?<bareUrl>https?://[^\s<>]+)>'.
		'|<a?:(?<emote>\w+):\d+>'.
		'|<@!?(?<user>\d+)>'.
		'|(?<text>[^\\\\`*\[<]+|.)'.
		'~si';

	/** Characters that the game cannot show */
	private const string SYMBOL = '[\x{0450}-\x{2018}\x{2020}-\x{fffff}]';

	/** Variation selectors, joiners and skin tones: they only change the emoji next to them */
	private const string MODIFIER = '[\x{FE00}-\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]';

	/** @param Closure(string):?string $userName The name of a user by their Discord ID, null if unknown */
	public function __construct(private Closure $userName) {
	}

	/** A text from Discord as inline content, with its line breaks */
	public function convert(string $text): InlineContent {
		try {
			$tokens = Safe::pregMatchOrderedAll(self::TOKENS, $text);
		} catch (PcreException) {
			// Too complicated, so show it as it is
			return self::text($text);
		}
		return B::text(...array_map($this->format(...), $tokens));
	}

	/** @param array<array-key,string> $groups The groups of TOKENS; the ones that did not match are empty or missing */
	private function format(array $groups): InlineContent {
		$groups = array_filter($groups, static fn (string $group): bool => $group !== '');
		if (isset($groups['bold'])) {
			return B::strong($this->convert($groups['bold']));
		}
		if (isset($groups['italic'])) {
			return B::i($this->convert($groups['italic']));
		}
		if (isset($groups['label'], $groups['url'])) {
			return B::url($groups['url'], $this->convert($groups['label']));
		}
		if (isset($groups['emote'])) {
			return B::text(":{$groups['emote']}:");
		}
		if (isset($groups['user'])) {
			$name = ($this->userName)($groups['user']);
			return B::text(isset($name) ? "@{$name}" : "<@{$groups['user']}>");
		}
		return self::text(
			$groups['escaped'] ?? $groups['block'] ?? $groups['code'] ?? $groups['bareUrl'] ?? $groups['text'] ?? ''
		);
	}

	/** Text without formatting: only emojis and line breaks are special */
	private static function text(string $text): InlineContent {
		$emoji = '[\x{1F1E6}-\x{1F1FF}]{2}'.
			'|[0-9#*]\x{FE0F}?\x{20E3}'.
			'|(?!' . self::MODIFIER . ')' . self::SYMBOL . self::MODIFIER . '*'.
				'(?:(?<=\x{200D})' . self::SYMBOL . self::MODIFIER . '*)*';
		$parts = [];
		foreach (Safe::pregSplit("/({$emoji}|\\r?\\n)/u", $text, captureDelimiter: true) as $i => $part) {
			$parts []= match (true) {
				$i % 2 === 0 => $part,
				trim($part) === '' => B::br(),
				default => self::emoji($part),
			};
		}
		return B::text(...$parts);
	}

	/** An emoji with the text that replaces it in the game */
	private static function emoji(string $emoji): InlineContent {
		$alt = '';
		foreach (mb_str_split($emoji) as $char) {
			$alt .= self::SMILEYS[$char] ?? self::describe($char) ?? $char;
		}
		return B::emoji($emoji, $alt);
	}

	/** The name of a character, null if it needs none or if there is no way to find out */
	private static function describe(string $char): ?string {
		if (Safe::pregMatches('/^(?:' . self::MODIFIER . '|\x{20E3})$/u', $char)) {
			return '';
		}
		$flagLetter = mb_ord($char) - 0x1_F1E6;
		if ($flagLetter >= 0 && $flagLetter < 26) {
			return chr(ord('A') + $flagLetter);
		}
		if (strlen($char) === 1) {
			return null;
		}
		if (!class_exists('IntlChar')) {
			return null;
		}

		/**
		 * @var ?string
		 *
		 * @phpstan-ignore-next-line
		 */
		$name = \IntlChar::charName($char);
		return (isset($name) && $name !== '') ? ":{$name}:" : null;
	}
}
