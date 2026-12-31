<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/** @extends RuleTestCase<CommandMessageRule> */
final class CommandMessageRuleTest extends RuleTestCase {
	#[Test]
	public function findsReadableTextUsedAsCommand(): void {
		$this->analyse([__DIR__ . '/data/command-message.php'], array_map(
			static fn (int $line): array => [
				'The message of a CmdContext must come from a PCommandLine or from CommandText.',
				$line,
				'See .agents/skills/command-parameters.',
			],
			[9, 10, 11, 12, 13]
		));
	}

	protected function getRule(): Rule {
		return new CommandMessageRule(['Nadybot\Tests\PHPStan\Data\CommandMessage::listed' => 'test']);
	}
}
