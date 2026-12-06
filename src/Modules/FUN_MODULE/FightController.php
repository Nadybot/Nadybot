<?php declare(strict_types=1);

namespace Nadybot\Modules\FUN_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	ParamClass\PCharacter,
	Types\AccessLevel,
	Util,
};

/**
 * @author Tyrence (RK2)
 * @author Mdkdoc420 (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'fight',
		accessLevel: AccessLevel::Guest,
		description: 'Let two people fight against each other',
	)
]
class FightController extends ModuleInstance {
	/**
	 * Let 2 people fight against each other
	 *
	 * Note: Chuck Norris never loses
	 */
	#[NCA\HandlesCommand('fight')]
	public function fightCommand(
		CmdContext $context,
		PCharacter $player1,
		#[NCA\Parameter\Str('vs')] ?string $vs,
		PCharacter $player2
	): void {
		$player1 = $player1();
		$player2 = $player2();

		// Checks if user is trying to get Chuck Norris to fight another Chuck Norris
		if ($this->isChuckNorris($player1) && $this->isChuckNorris($player2)) {
			$context->reply(B::formatError(
				"There's only enough room in this world for one Chuck Norris!"
			));
			return;
		}

		// This checks if the user is trying to get two of the same people fighting each other
		if (strcasecmp($player1, $player2) === 0) {
			$twin = [
				'Déjà vu?',
				"{$player1} can't fight {$player2}, it may break the voids of space and time!",
				"As much as I'd love to see {$player1} punching himself/herself in the face, it just isn't theoretical...", ];

			$context->reply(B::error(Util::randomArrayValue($twin)));
			return;
		}

		$fighter1 = $this->getFighter($player1);
		$fighter2 = $this->getFighter($player2);

		$hits = [];
		while ($fighter1->hp > 0 && $fighter2->hp > 0) {
			$hits []= $this->doAttack($fighter1, $fighter2);
			$hits []= $this->doAttack($fighter2, $fighter1);
		}

		if ($fighter1->hp > $fighter2->hp) {
			$winner = B::text('And the winner is …… ', B::strong("{$player1}!"));
			$msg = $this->fightWindow($player1, $player2, "{$player1} wins!", $winner, $hits);
		} elseif ($fighter2->hp > $fighter1->hp) {
			$winner = B::text('And the winner is …… ', B::strong("{$player2}!"));
			$msg = $this->fightWindow($player1, $player2, "{$player2} wins!", $winner, $hits);
		} else {
			$winner = B::text("It's a tie!!");
			$msg = $this->fightWindow($player1, $player2, "It's a tie!", $winner, $hits);
		}

		$context->reply($msg);
	}

	public function getFighter(string $name): Fighter {
		$weaponNames = [
			'with a nerfstick' => 'nerfed damage',
			'with bad breath' => 'disease damage',
			'with spaghetti code' => 'headache damage',
			'with a glass cannon build' => 'odd damage types',
			'with a yet unknown nano' => 'illegal nano damage',
			'with bare fists' => 'melee damage',
			'with a mechanical keyboard' => 'iron damage',
			'with a deadly joke' => 'imaginary damage',
			'with a very mean-tempered leet' => 'cuteness damage',
			'with an invalid opcode' => 'coding damage',
			'with a floating ghost light' => 'haunted damage',
			'with a thrown shoe' => 'rubber damage',
			'with a bottle of pisco' => 'alcohol damage',
			'with a fight macro' => 'broken link damage',
			'with a bunch of pets' => 'trample damage',
			'with a badly drawn planet map' => 'brain damage',
			'with an old, used sock' => 'stinky damage',
			'with a mean-looking cheezeburger' => 'cheese damage',
			'with an illegally modified damage dice' => 'illegal damage',
			'with a squid' => 'ink damage',
			'while no one was watching' => 'unknown damage',
			'with a heavy book' => 'intellectual damage',
			'with a paperback book' => 'reading damage',
			'with social media' => 'fake news damage',
			'with facts' => 'science damage',
			"with Schrödinger's cat" => 'unknown damage',
			'in their imagination' => 'imaginary damage',
			'with a protest placard' => 'arguments',
			'with a Funcom petition' => 'patience damage',
			'with a froob-sent Funcom petition' => 'extra patience damage',
		];
		if ($this->isChuckNorris($name)) {
			return new Fighter(
				name: $name,
				weapon: 'with a round house kick',
				damageType: 'otherworldly damage',
				minDamage: 4_001,
				maxDamage: 6_000,
				hp: 20_000,
			);
		}
		$weapon = array_rand($weaponNames);
		return new Fighter(
			name: $name,
			weapon: $weapon,
			damageType: $weaponNames[$weapon],
			minDamage: 1_000,
			maxDamage: 4_000,
			hp: 20_000,
		);
	}

	public function doAttack(Fighter $attacker, Fighter $defender): InlineContent {
		$dmg = rand($attacker->minDamage, $attacker->maxDamage);
		if ($this->isCriticalHit($attacker, $dmg)) {
			$crit = B::red('Critical Hit!');
		} else {
			$crit = null;
		}
		$defender->hp -= $dmg;
		return B::text(
			B::strong($attacker->name),
			' hits ',
			B::strong($defender->name),
			" {$attacker->weapon} for ",
			$dmg,
			" {$attacker->damageType}.",
			$crit,
		);
	}

	public function isCriticalHit(Fighter $fighter, int $dmg): bool {
		return ($dmg / $fighter->maxDamage) > 0.9;
	}

	public function isChuckNorris(string $name): bool {
		$name = strtolower($name);
		return $name === 'chuck' || $name === 'chuck norris' || $name === 'chucknorris';
	}

	/**
	 * The window with the fight round-up
	 *
	 * The window title keeps the outcome visible without opening the popup,
	 * like the title of the old blob did. One `<li>` is one row of the log: an
	 * attack is one row, and the old blob's empty lines between round pairs are
	 * lost with the list mapping — they are not recreated by stacking line
	 * breaks inside the items.
	 *
	 * @param list<InlineContent> $hits
	 */
	private function fightWindow(
		string $player1,
		string $player2,
		string $outcome,
		InlineContent $line,
		array $hits,
	): Content {
		$roundUp = B::ol();
		foreach ($hits as $hit) {
			$roundUp->addItem($hit);
		}
		return B::window("{$player1} vs {$player2}: {$outcome}")
			->add(B::section(
				"Fight {$player1} vs {$player2}",
				$roundUp,
				$line,
			))
			->asDocument();
	}
}
