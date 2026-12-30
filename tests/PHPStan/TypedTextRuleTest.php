<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use ReflectionMethod;

/** @extends RuleTestCase<TypedTextRule> */
final class TypedTextRuleTest extends RuleTestCase {
	#[Test]
	public function findsTypedTextReadAsMarkup(): void {
		$errors = [];
		foreach ([
			14 => 'Markup::inlineBbml',
			15 => 'Markup::importExternal',
			16 => 'StoredText::fromBbml',
			17 => 'StoredText::fromBbml',
			18 => 'html_entity_decode',
			19 => 'html_entity_decode',
			20 => 'BbmlImporter::import',
			21 => 'CommandText::toTemplate',
		] as $line => $reader) {
			$readers = ($line === 20) ? [$reader, 'new BbmlImporter'] : [$reader];
			foreach ($readers as $name) {
				$errors []= [
					"{$name}() reads text as markup or decodes it, which is not allowed here.",
					$line,
					'Use an InlineContent or PCommandLine parameter for what players typed, see .agents/skills/command-parameters.',
				];
			}
		}
		$this->analyse([__DIR__ . '/data/typed-text.php'], $errors);
	}

	/** @return iterable<string,array{string}> */
	public static function listedMethods(): iterable {
		foreach (array_keys(TypedTextRule::METHODS + CommandMessageRule::METHODS) as $method) {
			yield $method => [$method];
		}
	}

	/** A renamed method must not stay on the list, where a new one could use its exception */
	#[Test]
	#[DataProvider('listedMethods')]
	public function listsOnlyMethodsThatExist(string $method): void {
		[$class, $name] = explode('::', $method);
		$this->assertSame($class, (new ReflectionMethod($class, $name))->getDeclaringClass()->getName());
	}

	protected function getRule(): Rule {
		return new TypedTextRule([], ['Nadybot\Tests\PHPStan\Data\TypedText::listed' => 'test']);
	}
}
