<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	ModuleInstance,
	Routing\Source,
	Types\AccessLevel,
	Util,
};
use Ramsey\Uuid\Uuid;

/**
 * @author Tyrence
 * @author Nadyita
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'quickrelay',
		accessLevel: AccessLevel::Member,
		description: 'Print commands to easily setup relays',
	)
]
class QuickRelayController extends ModuleInstance {
	private const string TYR_RELAY = 'https://github.com/Budabot/Tyrbot/wiki/Websocket-Relay';

	/** List all supported quick relay types */
	#[NCA\HandlesCommand('quickrelay')]
	public function quickrelayListCommand(CmdContext $context): void {
		$types = [
			'nady' => B::p(
				'Use this to setup relaying between two or more Nadybots. '.
				'This relay type only works between Nadybots. It provides near-instant messages, '.
				'encryption and shared online lists.'
			),
			'alliance' => B::p(
				'Use this to setup relaying between two or more bots of mixed type. '.
				'This relay type is supported by all bots, but it requires a private channel for relaying. '.
				'It provides Funcom-speed messages, but no encryption or shared online lists. '.
				'Colors usually cannot be configured on the other bots and Nadybot can only detect '.
				'org and guest chat for colorization.'
			),
			'tyr' => B::p(
				'Use this to setup relaying between a mixed setup of only Tyrbots and Nadybots. '.
				'Currently, the only way to use this in practice is by setting up your own '.
				'local relay server from ',
				B::url(self::TYR_RELAY, 'here'),
				' and have all bots connect to it. '.
				'It provides near-realtime-speed messages, encryption and shared online lists. '.
				'Customization of all colors is possible.',
			),
			'old' => B::p(
				'Use this to setup relaying between two or more (older) bots of mixed type. '.
				'This relay type is supported by all bots, except for BeBot, and it requires '.
				'a private channel for relaying. '.
				'It provides Funcom-speed messages, but no encryption or shared online lists. '.
				'Colors can be configured on participating Nadybots, but they can only detect '.
				"org, guest and raidbot chat. Don't use it unless you have to."
			),
		];
		$window = B::window(count($types) . ' relay-types found');
		foreach ($types as $type => $description) {
			$window->add(B::section(
				B::text(ucfirst($type), ' [', B::cmd("quickrelay {$type}", 'instructions'), ']'),
				$description,
			));
		}
		$context->reply($window->asDocument());
	}

	/** Show a quick setup for a Tyrbot-relay */
	#[NCA\HandlesCommand('quickrelay')]
	public function quickrelayTyrCommand(CmdContext $context, #[Str('tyr')] string $type): void {
		$password = Util::getPassword(16);
		$context->reply(B::window("Instructions to setup the relay \"{$type}\"")->add(
			B::p(
				'First, you have to run a local installation of ',
				B::url(self::TYR_RELAY, "Tyrence's Websocket relay"),
				'.',
				B::br(),
				'This example assumes that we can connect to it at ws://127.0.0.1:8000.',
			),
			B::p("To setup a relay called \"{$type}\" between multiple Nadybots and Tyrbots, run this on all bots:"),
			self::commands(
				"relay add {$type} websocket(server=\"ws://127.0.0.1:8000/subscribe/relay\") ".
				"tyr-relay() tyr-encryption(password=\"{$password}\") tyrbot()"
			),
			$this->getRouteInformation($type, true),
			self::getDisclaimer($type),
		)->asDocument());
	}

	/** Show a quick setup for a Nadybot-relay */
	#[NCA\HandlesCommand('quickrelay')]
	public function quickrelayNadyCommand(CmdContext $context, #[Str('nady')] string $type): void {
		$password = Util::getPassword(16);
		$room = Uuid::uuid7()->toString();
		$context->reply(B::window('Instructions to setup the relay "nady"')->add(
			B::p('To setup a relay called "nady" between multiple Nadybots, run this on all bots:'),
			self::commands(
				'relay add nady websocket(server="wss://ws.nadybot.org") '.
				"highway(room=\"{$room}\") aes-gcm-encryption(password=\"{$password}\") nadynative()"
			),
			$this->getRouteInformation('nady', true),
			self::getDisclaimer('nady'),
		)->asDocument());
	}

	/** Show a quick setup for an Alliance-relay */
	#[NCA\HandlesCommand('quickrelay')]
	public function quickrelayAllianceCommand(CmdContext $context, #[Str('alliance', 'agcr')] string $type): void {
		$context->reply(B::window('Instructions to setup the relay "alliance"')->add(
			B::p(
				'To setup a relay called "alliance" between multiple bots that use the agcr-protocol '.
				'and relay via a private-channel called "Privchannel", run this on all bots:'
			),
			self::commands('relay add alliance private-channel(channel="Privchannel") agcr()'),
			B::p(
				'For this to work, the bot "Privchannel" must invite ',
				B::myname(),
				' to its private channel. '.
				'Contact the bot person of your alliance to take care of that.',
			),
			$this->getRouteInformation('alliance'),
			self::getDisclaimer('alliance'),
		)->asDocument());
	}

	/** Show a quick setup for an old GRC-relay */
	#[NCA\HandlesCommand('quickrelay')]
	public function quickrelayOldCommand(CmdContext $context, #[Str('old', 'grc')] string $type): void {
		$context->reply(B::window('Instructions to setup the relay "compat"')->add(
			B::p(
				'To setup a relay called "compat" between multiple bots that use the grc-protocol '.
				'and relay via a private-channel called "Privchannel", run this on all bots:'
			),
			self::commands('relay add compat private-channel(channel="Privchannel") grcv2()'),
			B::p(
				'For this to work, the bot "Privchannel" must invite ',
				B::myname(),
				' to its private channel. '.
				'Contact the bot person of your alliance to take care of that.',
			),
			$this->getRouteInformation('compat'),
			self::getDisclaimer('compat'),
		)->asDocument());
	}

	/**
	 * How to route messages to and from the relay called $name
	 *
	 * @param bool $sharedOnline Whether the relay shares who is online
	 */
	public function getRouteInformation(string $name, bool $sharedOnline=false): Document {
		$routes = [
			"route add relay({$name}) <-> " . Source::ORG,
			"route add relay({$name}) <-> " . Source::PRIV,
		];
		$prefixed = array_map(
			static fn (string $route): string => $route . ' if-has-prefix(prefix="-")',
			$routes
		);
		return B::document(
			B::p('To relay all messages between your chats and the relay, run this on all Nadybots:'),
			self::commands(...$routes),
			B::p('Or, to only relay messages when they start with "-", run this on all Nadybots:'),
			self::commands(...$prefixed),
			$sharedOnline
				? B::p(
					'By default, this will route online/offline/join/leave messages to '.
					'and from the relay. If you only want to share online lists between the bots, '.
					"but don't want to display these messages, add ",
					B::strong('remove-online-messages()'),
					' to the end of all route commands.',
				)
				: null,
		);
	}

	private static function getDisclaimer(string $name): Content {
		return B::footer(
			"This will create a relay named \"{$name}\". ".
			'Feel free to change the name or any of the parameters to your needs. '.
			'Except for the name, the ',
			B::symbol(),
			'relay-command must be executed exactly the same on all the bots.',
			B::br(),
			B::br(),
			'The Nadybot Wiki has a more detailed documentation of ',
			B::url('https://github.com/Nadybot/Nadybot/wiki/Relaying-(form-5.2-onward)', 'the relay stack'),
			' and ',
			B::url('https://github.com/Nadybot/Nadybot/wiki/Routing', 'how routing is configured'),
			'.',
		);
	}

	/** Commands to type, one per line */
	private static function commands(string ...$commands): Content {
		return B::indent(B::p(B::join(
			array_map(
				static fn (string $command): InlineContent => B::strong(B::symbol(), $command),
				$commands
			),
			B::br()
		)));
	}
}
