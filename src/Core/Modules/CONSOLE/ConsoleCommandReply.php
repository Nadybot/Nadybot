<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONSOLE;

use AO\Markup\Content;
use Nadybot\Core\{
	Attributes as NCA,
	Config\BotConfig,
	Markup,
	Markup\PlaceholderLinkResolver,
	MessageHub,
	Nadybot,
	Routing\Character,
	Routing\Source,
	Types\CommandReply,
	Types\MessageEmitter,
};
use Revolt\EventLoop;

/**
 * Console command reply handler that formats and outputs messages to the console
 *
 * Every message is exported as ANSI, see Markup::ansi(); strings are BBML.
 */
class ConsoleCommandReply implements CommandReply, MessageEmitter {
	#[NCA\Inject]
	private ConsoleController $consoleController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Markup $markup;

	public function __construct(
		private Nadybot $chatBot
	) {
	}

	/**
	 * Get the channel name for this reply handler
	 *
	 * @return string Always returns Source::CONSOLE
	 */
	public function getChannelName(): string {
		return Source::CONSOLE;
	}

	/**
	 * Reply with a message, routing it through the message hub and outputting to console
	 *
	 * This method processes the message through the routing system and formats it
	 * for console output with proper character name prefix.
	 *
	 * @param string|Content|list<string|Content> $msg The message or
	 *                                                 list of messages
	 *                                                 to reply with
	 */
	public function reply(string|array|Content $msg): void {
		$msg = is_array($msg) ? $msg : [$msg];
		foreach ($msg as $text) {
			$rMessage = $this->markup->routableMessage($text);
			$rMessage->setCharacter(new Character($this->config->main->character, $this->chatBot->char?->id));
			$rMessage->prependPath(new Source(Source::CONSOLE, 'Console'));
			EventLoop::queue($this->messageHub->handle(...), $rMessage);
			$this->echo($text);
		}
	}

	/**
	 * Reply with a message directly to console without routing through message hub
	 *
	 * @param string|Content|list<string|Content> $msg The message or
	 *                                                 list of messages
	 *                                                 to reply with
	 */
	public function replyOnly(string|array|Content $msg): void {
		$msg = is_array($msg) ? $msg : [$msg];
		foreach ($msg as $text) {
			$this->echo($text);
		}
	}

	/** Print one message on the console */
	private function echo(string|Content $message): void {
		$colors = $this->consoleController->consoleColor;
		$background = $colors && $this->consoleController->consoleBGColor;
		$text = rtrim($this->markup->ansi(
			$message,
			$this->linkResolver(),
			colors: $colors,
			blackBackground: $background,
			consoleLayout: true,
		));
		if ($background) {
			// Fill every line with the background
			$text = str_replace("\n", "\e[K\n", $text);
		}
		echo("{$this->config->main->character}: {$text}\n");
	}

	/**
	 * The link resolver for the console's item and nano URLs
	 *
	 * With the "placeholders" setting, items and nanos are not linked at all.
	 */
	private function linkResolver(): PlaceholderLinkResolver {
		$template = $this->consoleController->consoleItemDisplay;
		if ($template === ConsoleController::PLACEHOLDERS) {
			$template = '';
		}
		return new PlaceholderLinkResolver($template);
	}
}
