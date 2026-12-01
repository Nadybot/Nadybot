<?php declare(strict_types=1);

namespace Nadybot\Core\DBSchema;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{Attributes as NCA, DBTable};
use Ramsey\Uuid\{Uuid, UuidInterface};

/** This table defines which route modifiers should be applied to which route */
#[NCA\DB\Table(name: 'route_modifier')]
class RouteModifier extends DBTable {
	/** The id of the route modifier. Lower id means higher priority */
	#[NCA\DB\PK] public UuidInterface $id;

	/**
	 * @param string                  $modifier  The name of the modifier
	 * @param UuidInterface           $route_id  The id of the route where this modifier belongs to
	 * @param ?UuidInterface          $id        The id of the route modifier. Lower id means higher priority
	 * @param RouteModifierArgument[] $arguments
	 *
	 * @psalm-param list<RouteModifierArgument> $arguments
	 */
	public function __construct(
		public string $modifier,
		public UuidInterface $route_id,
		?UuidInterface $id=null,
		#[NCA\DB\Ignore] public array $arguments=[],
	) {
		$this->id = $id ?? Uuid::uuid7();
	}

	/** The modifier as it is written in a route: name(arg=value, ...) */
	public function toString(): string {
		return $this->modifier . '(' . implode(', ', $this->argumentStrings()) . ')';
	}

	/** The modifier like toString(), with its name linking to its description */
	public function render(): InlineContent {
		return B::format(
			'{name}({arguments})',
			name: B::cmd("route list mod {$this->modifier}", $this->modifier),
			arguments: implode(', ', $this->argumentStrings()),
		);
	}

	/** @return array<string,string|list<string>> */
	public function getKVArguments(): array {
		/** @var array<string,string|list<string>> */
		$result = array_reduce(
			$this->arguments,
			static function (array $kv, RouteModifierArgument $argument): array {
				if (isset($kv[$argument->name])) {
					if (is_array($kv[$argument->name])) {
						$kv[$argument->name] []= $argument->value;
					} else {
						$kv[$argument->name] = [$kv[$argument->name], $argument->value];
					}
				} else {
					$kv[$argument->name] = $argument->value;
				}
				return $kv;
			},
			[]
		);
		return $result;
	}

	/** @return list<string> */
	private function argumentStrings(): array {
		return array_map(
			static fn (RouteModifierArgument $argument): string => $argument->toString(),
			$this->arguments
		);
	}
}
