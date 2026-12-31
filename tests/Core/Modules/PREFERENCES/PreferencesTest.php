<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\PREFERENCES;

use InvalidArgumentException;
use Nadybot\Core\Modules\PREFERENCES\{PreferenceDefinition, Preferences};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Preferences::class)]
class PreferencesTest extends TestCase {
	#[Test]
	public function aRegisteredPreferenceHasItsDefinition(): void {
		$preferences = new Preferences();
		$definition = new PreferenceDefinition('recipe-layout', perCharacter: false, setting: 'recipe_layout');
		$preferences->register($definition);
		$this->assertSame($definition, $preferences->definition('recipe-layout'));
	}

	#[Test]
	public function theNameOfADefinitionIsLookedUpCaseInsensitively(): void {
		$preferences = new Preferences();
		$definition = new PreferenceDefinition('help-legend', perCharacter: true);
		$preferences->register($definition);
		$this->assertSame($definition, $preferences->definition('Help-Legend'));
	}

	#[Test]
	public function anUnknownPreferenceHasNoDefinition(): void {
		$this->assertNull((new Preferences())->definition('recipe-layout'));
	}

	#[Test]
	public function theSameDefinitionMayBeRegisteredTwice(): void {
		$preferences = new Preferences();
		$preferences->register(new PreferenceDefinition('logon-msg', perCharacter: true));
		$preferences->register(new PreferenceDefinition('logon-msg', perCharacter: true));
		$this->assertTrue($preferences->definition('logon-msg')?->perCharacter);
	}

	#[Test]
	public function aDifferentDefinitionOfTheSameNameIsRefused(): void {
		$preferences = new Preferences();
		$preferences->register(new PreferenceDefinition('logon-msg', perCharacter: true));
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('already registered differently');
		$preferences->register(new PreferenceDefinition('logon-msg', perCharacter: false));
	}

	#[Test]
	public function aDifferentSettingOfTheSameNameIsRefused(): void {
		$preferences = new Preferences();
		$preferences->register(new PreferenceDefinition('recipe-layout', perCharacter: false, setting: 'recipe_layout'));
		$this->expectException(InvalidArgumentException::class);
		$preferences->register(new PreferenceDefinition('recipe-layout', perCharacter: false));
	}

	/** @return array<string,array{string}> */
	public static function namesThatAreNoKebabCase(): array {
		return [
			'snake_case' => ['reminder_format'],
			'camelCase' => ['reminderFormat'],
			'upper case' => ['RECIPE-LAYOUT'],
			'leading dash' => ['-recipe'],
			'trailing dash' => ['recipe-'],
			'double dash' => ['recipe--layout'],
			'space' => ['recipe layout'],
			'empty' => [''],
		];
	}

	#[Test]
	#[DataProvider('namesThatAreNoKebabCase')]
	public function aNameThatIsNoKebabCaseIsRefused(string $name): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('not kebab-case');
		(new Preferences())->register(new PreferenceDefinition($name, perCharacter: true));
	}

	/** @return array<string,array{string}> */
	public static function kebabCaseNames(): array {
		return [
			'one word' => ['massmsgs'],
			'two words' => ['reminder-format'],
			'three words' => ['recipe-not-consumed-style'],
			'digits' => ['slot-2'],
		];
	}

	#[Test]
	#[DataProvider('kebabCaseNames')]
	public function aKebabCaseNameIsAccepted(string $name): void {
		$preferences = new Preferences();
		$preferences->register(new PreferenceDefinition($name, perCharacter: true));
		$this->assertNotNull($preferences->definition($name));
	}
}
