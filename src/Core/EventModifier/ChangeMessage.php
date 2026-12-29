<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use ErrorException;

use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Routing\FilteredMessage,
	Routing\RoutableEvent,
	Safe,
	Types\EventModifier,
};
use Psr\Log\LoggerInterface;

/**
 * This modifier allows you to modify the message of an
 * event by replacing text, or adding a prefix.
 */
#[NCA\EventModifier(name: 'change-message')]
class ChangeMessage implements EventModifier {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * @param null|string $addPrefix If set, prefix the message with the given string. Note that it will
	 *                               not automatically add a space between prefix and message
	 * @param null|string $search    If set, search for the given string and replace it with the "replace" parameter
	 * @param null|string $replace   If search is set, this is the text to replace with
	 * @param bool        $isRegExp  If set to true, do a regular expression search and replace
	 */
	public function __construct(
		#[NCA\Param(name: 'add-prefix')] protected ?string $addPrefix=null,
		#[NCA\Param] protected ?string $search=null,
		#[NCA\Param] protected ?string $replace=null,
		#[NCA\Param(name: 'regexp')] protected bool $isRegExp=false,
	) {
		if (isset($search) && !isset($replace)) {
			throw new Exception("Missing parameter 'replace'");
		}
		try {
			if (isset($search) && $isRegExp) {
				// @phpstan-ignore-next-line
				Safe::exceptionWrapper(Safe::pregMatches(...), chr(1) . $search . chr(1) . 'si', '');
			}
		} catch (ErrorException $e) {
			$error = Safe::pregReplace("/^preg_match\(\): (Compilation failed: )?/", '', $e->getMessage());
			throw new Exception(
				message: "Invalid regular expression '{$search}': {$error}.",
				previous: $e
			);
		}
	}

	/** {@inheritDoc} */
	public function modify(?RoutableEvent $event=null): ?RoutableEvent {
		if (!isset($event)) {
			return $event;
		}
		$message = FilteredMessage::of($event, $this->markup);
		if (!isset($message)) {
			return $event;
		}
		$text = $this->replaceText($message->text);
		if ($text !== $message->text) {
			$changed = $message->withText($text);
			if (!isset($changed)) {
				$this->logger->warning('Replacing {search} leaves broken AoXml, so the message is not changed: {text}', [
					'search' => $this->search,
					'text' => $text,
				]);
			}
			$event = $changed ?? $event;
		}
		return $this->prependPrefix($event);
	}

	private function replaceText(string $text): string {
		if (!isset($this->search, $this->replace)) {
			return $text;
		}
		if ($this->isRegExp) {
			return Safe::pregReplace(chr(1) . $this->search . chr(1) . 's', $this->replace, $text);
		}
		return str_replace($this->search, $this->replace, $text);
	}

	private function prependPrefix(RoutableEvent $event): RoutableEvent {
		if (!isset($this->addPrefix) || $this->addPrefix === '') {
			return $event;
		}
		$document = $this->markup->parseValid($this->addPrefix);
		$prefix = isset($document) ? $this->markup->inlineAoXml($this->addPrefix) : null;
		if (!isset($prefix)) {
			$this->logger->warning('The prefix {prefix} is not a line of valid AoXml, so it is not added', [
				'prefix' => $this->addPrefix,
			]);
			return $event;
		}
		return FilteredMessage::of($event, $this->markup)?->withPrefix(
			$prefix,
			rtrim($this->addPrefix) !== $this->addPrefix
		) ?? $event;
	}
}
