<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\MOB_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Playfield;
use Nadybot\Modules\MOB_MODULE\{HollowIsland, Mob};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test, UsesClass};
use PHPUnit\Framework\TestCase;

#[CoversClass(HollowIsland::class)]
#[UsesClass(Mob::class)]
class HollowIslandTest extends TestCase {
	private const int NOW = 1_000_000;

	/** @return iterable<string,array{array<string,Mob>,string}> */
	public static function hollowIslandStates(): iterable {
		yield 'sapling up' => [
			['sapling' => self::mob(Mob::STATUS_UP, name: 'A sapling', key: 'sapling')],
			'A sapling: <on>UP</on>',
		];
		yield 'weed attacked' => [
			['weed' => self::mob(Mob::STATUS_ATTACKED, hp: 60.0, key: 'weed')],
			'Weed: <on>UP</on>, <yellow>60</yellow>% HP',
		];
		yield 'wave running' => [
			[
				'sapling-3' => self::mob(Mob::STATUS_UP, key: 'sapling-3'),
				'sapling-4' => self::mob(Mob::STATUS_DOWN, key: 'sapling-4'),
			],
			'Wave 3 <yellow>RUNNING</yellow>',
		];
		yield 'sapling respawns later' => [
			['sapling' => self::mob(Mob::STATUS_DOWN, key: 'sapling', lastKilled: self::NOW - 3_600, respawn: 7_200)],
			'<off>COOLDOWN</off> (Sapling respawns in <duration seconds="3600"/>)',
		];
		yield 'sapling respawn overdue' => [
			['sapling' => self::mob(Mob::STATUS_DOWN, key: 'sapling', lastKilled: self::NOW - 30_000)],
			'<off>COOLDOWN</off> (Sapling respawns any moment now)',
		];
		yield 'no data' => [
			[],
			'<unknown>UNKNOWN</unknown>',
		];
		yield 'weed out of range' => [
			['weed' => self::mob(Mob::STATUS_OUT_OF_RANGE, key: 'weed', lastSeen: self::NOW - 600)],
			'<off>COOLDOWN</off> (wiped at Weed <duration seconds="600"/> ago)',
		];
		yield 'weed killed' => [
			['weed' => self::mob(Mob::STATUS_DOWN, key: 'weed', lastKilled: self::NOW - 600)],
			'<off>COOLDOWN</off> (Weed killed <duration seconds="600"/> ago)',
		];
		yield 'abandoned at a wave' => [
			['sapling-5' => self::mob(Mob::STATUS_DOWN, key: 'sapling-5', lastKilled: self::NOW - 600)],
			'<off>COOLDOWN</off> (abandoned at wave 5, <duration seconds="600"/> ago)',
		];
	}

	/** @param array<string,Mob> $mobs */
	#[Test]
	#[DataProvider('hollowIslandStates')]
	public function rendersTheState(array $mobs, string $expected): void {
		$this->assertSame($expected, self::render((new HollowIsland($mobs))->renderStatus(self::NOW)));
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
