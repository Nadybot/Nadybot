<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\MOB_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Playfield;
use Nadybot\Modules\MOB_MODULE\Mob;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Mob::class)]
class MobTest extends TestCase {
	private const int NOW = 1_000_000;

	/** @return iterable<string,array{Mob,string}> */
	public static function mobStates(): iterable {
		yield 'up with full health' => [
			self::mob(Mob::STATUS_UP, hp: 80.4),
			'<on>UP</on>, <strong>80</strong>% HP',
		];
		yield 'attacked and hurt' => [
			self::mob(Mob::STATUS_ATTACKED, hp: 50.0),
			'<on>UP</on>, <yellow>50</yellow>% HP',
		];
		yield 'up and almost dead' => [
			self::mob(Mob::STATUS_UP, hp: 25.0),
			'<on>UP</on>, <red>25</red>% HP',
		];
		yield 'never seen' => [
			self::mob(Mob::STATUS_UNKNOWN),
			'<unknown>UNKNOWN</unknown>',
		];
		yield 'unknown, but seen before' => [
			self::mob(Mob::STATUS_UNKNOWN, hp: 90.0, lastSeen: self::NOW - 120),
			'<yellow>OUT OF RANGE</yellow> (last seen <duration seconds="120"/> ago with <strong>90</strong>% HP)',
		];
		yield 'out of range, never seen' => [
			self::mob(Mob::STATUS_OUT_OF_RANGE),
			'<yellow>OUT OF RANGE</yellow>',
		];
		yield 'dead, kill time unknown' => [
			self::mob(Mob::STATUS_DOWN),
			'<off>DEAD</off>',
		];
		yield 'dead without respawn timer' => [
			self::mob(Mob::STATUS_DOWN, lastKilled: self::NOW - 300),
			'<off>DEAD</off> (killed <duration seconds="300"/> ago)',
		];
		yield 'dead, respawns later' => [
			self::mob(Mob::STATUS_DOWN, lastKilled: self::NOW - 300, respawn: 900),
			'<off>DEAD</off> (respawns in <duration seconds="600"/>)',
		];
		yield 'dead, respawn overdue' => [
			self::mob(Mob::STATUS_DOWN, lastKilled: self::NOW - 1_000, respawn: 900),
			'<off>DEAD</off> (respawns any moment now)',
		];
	}

	#[Test]
	#[DataProvider('mobStates')]
	public function rendersTheStatus(Mob $mob, string $expected): void {
		$this->assertSame($expected, self::render($mob->renderStatus(self::NOW)));
	}

	private static function mob(
		string $status,
		?float $hp=null,
		?int $lastSeen=null,
		?int $lastKilled=null,
		?int $respawn=null,
		string $name='Some Mob',
		string $key='mob',
	): Mob {
		return new Mob(
			name: $name,
			key: $key,
			type: Mob::T_HI,
			x: 100,
			y: 200,
			playfield: Playfield::from(605),
			instance: null,
			status: $status,
			last_killed: $lastKilled,
			hp_percent: $hp,
			respawn_timer: $respawn,
			last_seen: $lastSeen,
		);
	}

	private static function render(InlineContent $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
