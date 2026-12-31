<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

use function Safe\json_encode;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use Nadybot\Core\{ClassSpec, EventType, Safe, Types\ParamType};
use ReflectionClass;
use Safe\Exceptions\JsonException;

/** The windows about the parts of relays, and the events a relay can sync */
final class RelayRenderer {
	/**
	 * All available transports, layers or protocols
	 *
	 * @param array<string,ClassSpec> $specs
	 * @param string                  $name       What they are, e.g. "relay protocol"
	 * @param string                  $subCommand The command for the details, e.g. "protocol"
	 */
	public static function components(array $specs, string $name, string $subCommand): WindowBuilder {
		ksort($specs);
		$window = B::window("Available {$name}s (" . count($specs) . ')');
		foreach ($specs as $spec) {
			$window->add(B::section(
				count($spec->params)
					? B::text($spec->name, ' [', B::cmd("relay list {$subCommand} {$spec->name}", 'details'), ']')
					: $spec->name,
				...self::description($spec),
			));
		}
		return $window;
	}

	/** A transport, layer or protocol with its parameters */
	public static function component(ClassSpec $spec): WindowBuilder {
		$constructor = (new ReflectionClass($spec->class))->getConstructor();
		$refParams = $constructor?->getParameters() ?? [];
		$list = B::ul();
		foreach ($spec->params as $i => $param) {
			$type = ($param->type === ParamType::Secret) ? ParamType::String : $param->type;
			$optional = null;
			if (!$param->required) {
				$optional = ' (optional)';
				if (isset($refParams[$i]) && $refParams[$i]->isDefaultValueAvailable()) {
					try {
						$default = json_encode(
							$refParams[$i]->getDefaultValue(),
							\JSON_UNESCAPED_SLASHES|\JSON_THROW_ON_ERROR|\JSON_INVALID_UTF8_SUBSTITUTE
						);
						$optional = " (optional, default={$default})";
					} catch (JsonException) {
						// Then it is only optional
					}
				}
			}
			$list->add(B::li(B::text(
				B::green($type->value),
				' ',
				B::strong($param->name),
				$optional,
				B::br(),
				B::i(self::unwrap($param->description ?? 'No description')),
			)));
		}
		return B::window("Detailed description for {$spec->name}")->add(
			B::section('Description', ...self::description($spec)),
			count($spec->params) ? B::section('Parameters', $list) : null,
		);
	}

	/**
	 * Which events a relay sends and receives, with the commands to change it
	 *
	 * @param iterable<EventType> $events All events that can be synced
	 */
	public static function eventConfig(RelayConfig $relay, iterable $events): WindowBuilder {
		$list = B::ul();
		foreach ($events as $event) {
			$config = $relay->getEvent($event->name) ?? new RelayEvent(relay_id: $relay->id, event: $event->name);
			$directions = array_map(
				static function (EventDirection $direction) use ($relay, $event, $config): InlineContent {
					$enabled = $config->getEnabled($direction);
					$action = $enabled ? 'disable' : 'enable';
					return B::text(
						$enabled ? B::on($direction->name) : B::off($direction->name),
						' [',
						B::cmd("relay config {$relay->name} eventmod {$event->name} {$action} {$direction->value}", $action),
						']',
					);
				},
				EventDirection::cases()
			);
			$list->add(B::li(B::text(
				B::strong($event->name),
				': ',
				B::join($directions, ' '),
				isset($event->description) ? B::text(B::br(), B::i($event->description)) : null,
			)));
		}
		return B::window("Relay configuration for {$relay->name}")->add(
			B::p(
				'This relay protocol supports sending events between bots on the same relay. '.
				'For this to work, the bot sending the event must allow outgoing events of '.
				'that event type and the receiving bot(s) must allow incoming events of that '.
				'very type.'
			),
			B::p(
				"If bot 'Alice' allows outgoing sync(cd) and 'Bobby' allows incoming sync(cd), ".
				"then every time someone on 'Alice' starts a countdown, the same countdown will ".
				'be started on Bobby in sync.'
			),
			B::p(
				'If you only want to send these events selectively, you can prefix your commands '.
				"with 'sync' instead of enabling that outgoing sync-event, e.g. '",
				B::symbol(),
				"sync cd KILL!'.",
			),
			B::section('Syncable events', $list),
		);
	}

	/** @return list<Content> */
	private static function description(ClassSpec $spec): array {
		$description = trim($spec->description ?? 'Someone forgot to add a description');
		return array_map(
			static fn (string $paragraph): Content => B::p(self::unwrap($paragraph)),
			Safe::pregSplit("/\n\s*\n/", $description)
		);
	}

	/** The descriptions come from docblocks, whose lines are wrapped for the source code */
	private static function unwrap(string $text): string {
		return Safe::pregReplace('/\s*\n\s*/', ' ', trim($text));
	}
}
