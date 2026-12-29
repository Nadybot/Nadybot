<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Routing;

use Nadybot\Core\DBSchema\{RouteModifier, RouteModifierArgument};
use Nadybot\Core\Routing\BbmlFilters;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

#[CoversClass(BbmlFilters::class)]
class BbmlFiltersTest extends TestCase {
	/** @return array<string,array{string,array<string,string>}> */
	public static function bbmlFilters(): array {
		return [
			'tag in if-matches' => ['if-matches', ['text' => '<highlight>Alice<end>']],
			'closing tag' => ['if-matches', ['text' => 'foo</font>']],
			'escaped tag in regexp' => ['if-matches', ['text' => '\\<highlight\\>.+', 'regexp' => 'true']],
			'unclosed tag in add-prefix' => ['change-message', ['add-prefix' => '<red>[x] ']],
			'placeholder' => ['if-matches', ['text' => '<myname>']],
			'numeric entity' => ['if-matches', ['text' => '&#39;']],
			'tag in search' => ['change-message', ['search' => '<end>', 'replace' => '']],
			'tag in replace' => ['change-message', ['search' => 'Alice', 'replace' => '<red>Alice<end>']],
			'tag in add-prefix' => ['change-message', ['add-prefix' => '<highlight>[x]<end> ']],
			'tag in if-has-prefix' => ['if-has-prefix', ['prefix' => '<font color=#FFFFFF>']],
			'upper case modifier name' => ['IF-MATCHES', ['text' => '<HIGHLIGHT>']],
		];
	}

	/** @return array<string,array{string,array<string,string>}> */
	public static function otherModifiers(): array {
		return [
			'AoXml in if-matches' => ['if-matches', ['text' => '<clan>Alice</clan> &lt;none&gt;']],
			'AoXml in add-prefix' => ['change-message', ['add-prefix' => '<red>[x]<br/><myname/></red> ']],
			'opening tag only' => ['if-matches', ['text' => '<strong>Alice']],
			'plain text' => ['if-matches', ['text' => 'Alice']],
			'comparison in regexp' => ['if-matches', ['text' => 'a < b', 'regexp' => 'true']],
			'unknown tag' => ['if-matches', ['text' => '<foo>']],
			'tag-like prefix of a word' => ['if-matches', ['text' => '<another>']],
			'plain prefix' => ['if-has-prefix', ['prefix' => '-']],
			'plain change' => ['change-message', ['add-prefix' => '[x] ']],
			'tag in an argument not matched against the message' => ['if-not-by', ['sender' => '<highlight>']],
			'modifier without text arguments' => ['remove-popups', ['remove-links' => 'true']],
		];
	}

	/** @param array<string,string> $arguments */
	#[Test]
	#[DataProvider('bbmlFilters')]
	public function itFindsFiltersForBbml(string $name, array $arguments): void {
		$modifier = $this->createModifier($name, $arguments);
		$this->assertNotEmpty(BbmlFilters::argumentsOf($modifier));
		$this->assertSame([$modifier], BbmlFilters::filter([$modifier]));
	}

	/** @param array<string,string> $arguments */
	#[Test]
	#[DataProvider('otherModifiers')]
	public function itIgnoresTheOthers(string $name, array $arguments): void {
		$modifier = $this->createModifier($name, $arguments);
		$this->assertSame([], BbmlFilters::argumentsOf($modifier));
		$this->assertSame([], BbmlFilters::filter([$modifier]));
	}

	#[Test]
	public function itReturnsOnlyTheAffectedArguments(): void {
		$modifier = $this->createModifier('change-message', [
			'search' => 'Alice',
			'replace' => '<red>Alice<end>',
		]);
		$arguments = BbmlFilters::argumentsOf($modifier);
		$this->assertCount(1, $arguments);
		$this->assertSame('replace', $arguments[0]->name);
	}

	/** @param array<string,string> $arguments */
	private function createModifier(string $name, array $arguments): RouteModifier {
		$modifier = new RouteModifier(modifier: $name, route_id: Uuid::uuid7());
		foreach ($arguments as $argName => $value) {
			$modifier->arguments []= new RouteModifierArgument(
				name: $argName,
				value: $value,
				route_modifier_id: $modifier->id,
			);
		}
		return $modifier;
	}
}
