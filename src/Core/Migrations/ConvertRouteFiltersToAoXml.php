<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Core\DBSchema\{RouteModifier, RouteModifierArgument};
use Nadybot\Core\Routing\FilterConverter;
use Psr\Log\LoggerInterface;

/**
 * Route filters see messages as AoXml now, so their texts have to be AoXml, too
 *
 * Filters that cannot be converted are kept as they are and logged; the lists of
 * routes and relays mark them, see BbmlFilters.
 */
#[NCA\Migration(order: 2026_12_30_12_00_00)]
class ConvertRouteFiltersToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		// AoXml is a bit longer than BBML, so 200 characters may not be enough
		$db->schema()->table(RouteModifierArgument::getTable(), static function (Blueprint $table): void {
			$table->text('value')->change();
		});
		$modifiers = $db->table(RouteModifier::getTable())->asObj(RouteModifier::class);
		foreach ($modifiers as $modifier) {
			$modifier->arguments = $db->table(RouteModifierArgument::getTable())
				->where('route_modifier_id', $modifier->id)
				->orderBy('id')
				->asObjArr(RouteModifierArgument::class);
			$old = $modifier->toString();
			$values = FilterConverter::convertArguments($modifier->modifier, array_map(
				static fn (RouteModifierArgument $argument): array => [$argument->name, $argument->value],
				$modifier->arguments
			));
			if (!isset($values)) {
				$logger->warning(
					'The route filter {filter} could not be converted to AoXml, please change it yourself. '.
					'You can find its route with the command "route".',
					['filter' => $old]
				);
				continue;
			}
			$changed = false;
			foreach ($modifier->arguments as $i => $argument) {
				$value = $values[$i][1] ?? $argument->value;
				if ($value === $argument->value) {
					continue;
				}
				$argument->value = $value;
				$changed = true;
				$db->table(RouteModifierArgument::getTable())
					->where('id', $argument->id)
					->update(['value' => $value]);
			}
			if ($changed) {
				$logger->notice('Converted the route filter {old} to {new}', [
					'old' => $old,
					'new' => $modifier->toString(),
				]);
			}
		}
	}
}
