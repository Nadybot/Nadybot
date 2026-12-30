<?php declare(strict_types=1);

namespace Nadybot\Modules\BESTQL_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	ParamClass\PItem,
	Safe,
	Types\AccessLevel,
};

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'bestql',
		accessLevel: AccessLevel::Guest,
		description: 'Find breakpoints for bonuses',
		alias: 'breakpoints'
	)
]
class BestQLController extends ModuleInstance {
	/**
	 * Try to determine the bonus for an interpolated QL
	 *
	 * @param array<int,int> $itemSpecs  An associative array [QLX => bonus X, QLY => bonus Y]
	 * @param int            $searchedQL The QL we want to interpolate to
	 *
	 * @return null|float The interpolated bonus at the given QL or null if out of range
	 */
	public function calcStatFromQL(array $itemSpecs, int $searchedQL): ?float {
		$lastSpec = null;
		foreach ($itemSpecs as $itemQL => $itemBonus) {
			if ($lastSpec === null) {
				$lastSpec = [$itemQL, $itemBonus];
			} else {
				if ($lastSpec[0] <= $searchedQL && $itemQL >= $searchedQL) {
					$multi = 1 / ($itemQL - $lastSpec[0]);
					return $lastSpec[1] + (($itemBonus-$lastSpec[1]) * ($multi *($searchedQL-($lastSpec[0]-1)-1)));
				}
				$lastSpec = [$itemQL, $itemBonus];
			}
		}
		return null;
	}

	/** Find the breakpoints for all possible bonuses of an item */
	#[NCA\HandlesCommand('bestql')]
	public function bestql1Command(
		CmdContext $context,
		int $lowQl,
		int $lowqlBonus,
		int $highQl,
		int $highqlBonus,
		?PItem $pastedItem
	): void {
		$this->bestqlCommand($context, "{$lowQl} {$lowqlBonus} {$highQl} {$highqlBonus}", $pastedItem);
	}

	/** Find the highest usable QL of an item */
	#[NCA\HandlesCommand('bestql')]
	public function bestql2Command(
		CmdContext $context,
		int $lowQl,
		int $lowqlRequirement,
		int $highQl,
		int $highqlRequirement,
		int $attributeValue,
		?PItem $pastedItem
	): void {
		$this->bestqlCommand($context, "{$lowQl} {$lowqlRequirement} {$highQl} {$highqlRequirement} {$attributeValue}", $pastedItem);
	}

	/** General syntax, need at least 4 values for the specs. Paste item for links */
	#[NCA\HandlesCommand('bestql')]
	#[NCA\Help\Epilogue(
		'<section title="Examples:">'.
		"Platinum Filigree Ring set with a Perfectly Cut Amber. QL 1 bonus is 6, QL 400 bonus is 23:\n".
		'<indent><syntax>bestql 1 6 400 23</syntax></indent>'.
		'<quote><table>'.
		'<tr><td>QL</td><td align="right"><strong>1</strong></td><td>has stat <strong>6</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>13</strong></td><td>has stat <strong>7</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>37</strong></td><td>has stat <strong>8</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>60</strong></td><td>has stat <strong>9</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>84</strong></td><td>has stat <strong>10</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>107</strong></td><td>has stat <strong>11</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>131</strong></td><td>has stat <strong>12</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>154</strong></td><td>has stat <strong>13</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>178</strong></td><td>has stat <strong>14</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>201</strong></td><td>has stat <strong>15</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>224</strong></td><td>has stat <strong>16</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>248</strong></td><td>has stat <strong>17</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>271</strong></td><td>has stat <strong>18</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>295</strong></td><td>has stat <strong>19</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>318</strong></td><td>has stat <strong>20</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>342</strong></td><td>has stat <strong>21</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>366</strong></td><td>has stat <strong>22</strong>.</td></tr>'.
		'<tr><td>QL</td><td align="right"><strong>389</strong></td><td>has stat <strong>23</strong>.</td></tr>'.
		'</table></quote>'.
		"Carbonum armor. Agility requirement at QL 1 is 8 at QL 200 it's 476. Our agility is 200:\n".
		'<indent><syntax>bestql 1 8 200 476 200</syntax></indent>'.
		'<quote>The highest QL is <strong>82</strong> with a requirement of <strong>198</strong>.</quote>'.
		'</section>'.
		"Note: in order to get the best results, it's important to get the correct QLs of an item.\n".
		"The <syntax>items</syntax> command should work in most cases.\n".
		'<i>Thanks to AOItems, which was the best place to look them up for many years.</i>'
	)]
	public function bestqlCommand(
		CmdContext $context,
		#[NCA\Parameter\Regexp('[0-9 ]+')] string $specs,
		?PItem $pastedItem
	): void {
		$context->reply($this->bestQL(Safe::pregSplit('/\s+/', trim($specs)), $pastedItem));
	}

	/**
	 * The breakpoints of an item, or its highest QL for an attribute value
	 *
	 * @param list<string> $specPairs QL and value pairs, optionally followed by the attribute value
	 * @param ?PItem       $item      The item to link at each breakpoint
	 */
	public function bestQL(array $specPairs, ?PItem $item=null): Content {
		if (count($specPairs) < 4) {
			return B::error('You have to provide at least 2 bonuses at 2 different QLs.');
		}

		/** @var array<int,int> */
		$itemSpecs = [];
		for ($i = 1; $i < count($specPairs); $i += 2) {
			$itemSpecs[(int)$specPairs[$i-1]] = (int)$specPairs[$i];
		}

		/** @phpstan-var non-empty-array<int,int> $itemSpecs */

		ksort($itemSpecs);

		$findHighestQL = (count($specPairs) % 2) === 1;
		$table = B::table();
		$numFoundItems = 0;
		$oldRequirement = 0;
		$maxAttribute = (int)$specPairs[count($specPairs)-1];
		$oldValue = null;
		$minQL = min(array_keys($itemSpecs));
		$maxQL = max(array_keys($itemSpecs));
		for ($searchedQL = $minQL; $searchedQL <= $maxQL; $searchedQL++) {
			$value = $this->calcStatFromQL($itemSpecs, $searchedQL);
			if ($value === null) {
				return B::error('I was unable to find any breakpoints for the given stats.');
			}
			$value = (int)round($value);
			if ($findHighestQL) {
				if ($value > $maxAttribute) {
					if ($searchedQL === 1) {
						return B::text('Your stats are too low to equip any QL of this item.');
					}
					return B::format(
						'The highest QL is <strong>{ql}</strong> with a requirement of <strong>{requirement}</strong>. '.
							'QL {next} already requires {nextRequirement}.',
						ql: $searchedQL - 1,
						requirement: $oldRequirement,
						next: $searchedQL,
						nextRequirement: $value,
					);
				}
				$oldRequirement = $value;
			} elseif ($oldValue !== $value) {
				$cells = ['QL', B::td(B::strong($searchedQL), align: Align::Right), B::text('has stat ', B::strong($value), '.')];
				if (isset($item)) {
					$cells []= $item->itemLink($searchedQL);
				}
				$table->addRow(...$cells);
				$numFoundItems++;
				$oldValue = $value;
			}
		}
		if ($findHighestQL) {
			return B::format(
				'The highest QL is <strong>{ql}</strong> with a requirement of <strong>{requirement}</strong>.',
				ql: $maxQL,
				requirement: $itemSpecs[$maxQL],
			);
		}

		$window = B::window('Calculated breakpoints for your item')->add(B::section('Breakpoints', $table));
		return B::format(
			'Found <strong>{count}</strong> {breakpoints} with different stats.',
			count: $numFoundItems,
			breakpoints: $window->link('breakpoints'),
		);
	}
}
