<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

use AO\Markup\{Build as B, InlineContent};
use EventSauce\ObjectHydrator\PropertyCasters\CastListToType;
use Nadybot\Core\{Attributes as NCA, DBTable};
use Ramsey\Uuid\{Uuid, UuidInterface};

#[NCA\DB\Table(name: 'relay_layer')]
/** A layer of a relay (transport, protocol, etc.) */
class RelayLayer extends DBTable {
	/** The id of the relay layer. Lower id means higher priority */
	#[NCA\JSON\Ignore] #[NCA\DB\PK] public UuidInterface $id;

	/**
	 * @param string               $layer     Which relay stack layer does this represent?
	 * @param UuidInterface        $relay_id  The id of the relay where this layer belongs to
	 * @param ?UuidInterface       $id        The id of the relay layer. Lower id means higher priority
	 * @param RelayLayerArgument[] $arguments
	 *
	 * @psalm-param list<RelayLayerArgument> $arguments
	 */
	public function __construct(
		public string $layer,
		#[NCA\JSON\Ignore] public UuidInterface $relay_id,
		?UuidInterface $id=null,
		#[
			NCA\DB\Ignore,
			CastListToType(RelayLayerArgument::class)
		] public array $arguments=[],
	) {
		$this->id = $id ?? Uuid::uuid7();
	}

	/** The layer as it is given to the command that creates the relay */
	public function toString(): string {
		return $this->layer . $this->argumentsToString([]);
	}

	/**
	 * The layer with a link to its description
	 *
	 * @param string       $type    What it is: transport, layer or protocol
	 * @param list<string> $secrets The names of the arguments whose value is hidden
	 */
	public function render(string $type, array $secrets): InlineContent {
		return B::text(
			B::cmd("relay list {$type} {$this->layer}", $this->layer),
			$this->argumentsToString($secrets),
		);
	}

	/** @return array<string,string> */
	public function getKVArguments(): array {
		/** @var array<string,string> */
		$result = [];
		return array_reduce(
			$this->arguments,
			/**
			 * @param array<string,string> $kv
			 *
			 * @return array<string,string>
			 */
			static function (array $kv, RelayLayerArgument $argument): array {
				$kv[$argument->name] = $argument->value;
				return $kv;
			},
			$result
		);
	}

	/** @param list<string> $secrets */
	private function argumentsToString(array $secrets): string {
		$arguments = array_map(
			static fn (RelayLayerArgument $argument): string =>
				$argument->toString(in_array($argument->name, $secrets, true)),
			$this->arguments
		);
		return '(' . implode(', ', $arguments) . ')';
	}
}
