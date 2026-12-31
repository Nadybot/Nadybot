<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PVP_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\PVP_MODULE\{TrackerArgumentParser, TrackerArgumentParserException};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(TrackerArgumentParser::class)]
class TrackerArgumentParserTest extends TestCase {
	#[Test]
	public function parsesArgumentsAndEvents(): void {
		$config = (new TrackerArgumentParser())->parse('faction=omni ql=10-20 site-*');
		$this->assertSame(['faction', 'ql'], array_map(static fn ($argument): string => $argument->name, $config->arguments));
		$this->assertSame(['omni', '10-20'], array_map(static fn ($argument): string => $argument->value, $config->arguments));
		$this->assertSame(['site-*'], $config->events);
	}

	#[Test]
	public function showsTheUserWhereTheExpressionIsWrong(): void {
		try {
			(new TrackerArgumentParser())->parse('faction=omnix=');
			$this->fail('The expression should not parse');
		} catch (TrackerArgumentParserException $e) {
			$this->assertInstanceOf(UserException::class, $e, 'The error must reach the user');
			$context = new RenderContext(new ArrayPlaceholderProvider([]));
			$this->assertSame(
				"<kbd>faction=omnix<red>=</red></kbd>\n".
				'expected: <strong>argumentList</strong> or <strong>eventList</strong>, found: <kbd>"="</kbd>.',
				trim((new AoXmlSerializer())->export(B::document(B::p($e->markup)), $context)),
			);
		}
	}
}
