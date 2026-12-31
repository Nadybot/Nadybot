<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{Attributes as NCA, CmdContext, ModuleInstance};
use Nadybot\Core\Types\AccessLevel;
use ValueError;

/**
 * @author Tyrence (RK2)
 * @author Imoutochan (RK1)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Base'),
	NCA\DefineCommand(
		command: 'ladder',
		accessLevel: AccessLevel::Guest,
		description: 'Show sequence of laddering implants for maximum ability or treatment',
	),
]
class LadderController extends ModuleInstance {
	#[NCA\Inject]
	private ImplantController $impCtr;

	/** Show sequence of laddering implants for an ability or treatment */
	#[NCA\HandlesCommand('ladder')]
	#[NCA\Help\Epilogue(
		'The base amount should be the treatment or ability you have with all nano buffs, '
		. 'perks, and items-buffing equipment equipped, but minus any implants you have '
		. 'equipped.',
	)]
	public function ladderCommand(
		CmdContext $context,
		#[NCA\Parameter\Regexp('\w+', '&lt;treatment|ability&gt;')] string $typeName,
		int $startingValue,
	): void {
		try {
			$type = ImplantBuff::fromName($typeName);
		} catch (ValueError) {
			$context->reply(B::formatError('<kbd>{typed}</kbd> is no valid ability.', typed: $typeName));
			return;
		}

		$value = $startingValue;

		if ($type === ImplantBuff::Skill) {
			if ($value < 11) {
				$context->reply(B::formatError('Base treatment must be at least <strong>11</strong>.'));
				return;
			}

			$getMax = function (int $value): int {
				return $this->impCtr->findHighestEquippableImplant(10_000, $value, false);
			};
		} else {
			if ($value < 6) {
				$context->reply(B::formatError('Base ability must be at least <strong>6</strong>.'));
				return;
			}

			$getMax = function (int $value): int {
				return $this->impCtr->findHighestEquippableImplant($value, 10_000, false);
			};
		}

		/** @var array<int,int> */
		$currentClusters = [];
		$added = true;
		$steps = B::ol();

		// will continue to loop as long as at least one implant is added each loop
		while ($added) {
			$added = false;

			foreach (ClusterGrade::cases() as $grade) {
				$current = $currentClusters[$grade->id()] ?? null;
				$tempValue = isset($current) ? $value - Implant::getBuff($type, $grade, $current) : $value;
				$new = $getMax($tempValue);
				$newBuff = Implant::getBuff($type, $grade, $new);
				if ($current === null || $newBuff > Implant::getBuff($type, $grade, $current)) {
					$added = true;
					$step = [];
					if ($current !== null) {
						$value -= Implant::getBuff($type, $grade, $current);
						$step[] = B::off("Remove {$grade->value} QL {$current}");
						$step[] = ', ';
					}
					$current = $new;
					$value += $newBuff;
					$treatmentReq = Implant::getRequirement(ImplantRequirement::Treatment, false, $current);
					$abilityReq = Implant::getRequirement(ImplantRequirement::Ability, false, $current);
					$step[] = B::text(
						B::on("Add {$grade->value} QL {$current}"),
						" - Treatment: {$treatmentReq}, Ability: {$abilityReq}",
					);
					$steps->addItem(B::text(...$step));
					$currentClusters[$grade->id()] = $current;
				}
			}
		}

		$window = B::window("Laddering from {$startingValue} to {$value} {$type->name}")->add(
			B::p('Starting ', $type->name, ': ', $startingValue),
			B::hr(),
			$steps,
			B::hr(),
			B::p('Ending ', $type->name, ': ', $value),
			B::strong('Inspired by a command written by Lucier of the same name'),
		);

		$context->reply($window->asDocument());
	}
}
