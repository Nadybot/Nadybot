<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\{AoXmlSerializer, AomlExporter, PlainExporter};
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use Nadybot\Modules\RECIPE_MODULE\Display\StepRepeat;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(StepRepeat::class)]
class StepRepeatTest extends TestCase {
	#[Test]
	public function theLineSaysHowOftenWithWhatAndTheStepIsQuoted(): void {
		$this->assertSame(
			"Do this 4 times, each time with a new Bracelet Circuitry:\n\n".
			"| Step 3\n".
			"|     Circuitry + Bracelet = Bracelet\n",
			(new PlainExporter())->export(self::repeat(), self::context()),
		);
	}

	#[Test]
	public function theGameShowsTheTimesStrongAndAGreyBar(): void {
		$aoml = (new AomlExporter())->export(self::repeat(), self::context());
		$this->assertStringContainsString('Do this <font color=#FFFFFF>4 times</font>, each time with a new Bracelet Circuitry:', $aoml);
		$this->assertStringContainsString('<font color=#C3C3C3>|</font> <font color=#FCA712>Step 3</font>', $aoml);
	}

	#[Test]
	public function itIsAnElementWithItsAttributesInAoXml(): void {
		$this->assertSame(
			"<step-repeat times=\"4\" item=\"Bracelet Circuitry\">\n".
			"\t<section title=\"Step 3\">\n".
			"\t\tCircuitry + Bracelet = Bracelet\n".
			"\t</section>\n".
			"</step-repeat>\n",
			(new AoXmlSerializer())->export(self::repeat(), self::context()),
		);
	}

	#[Test]
	public function aParsedStepRepeatIsTheWidget(): void {
		$registry = WidgetRegistry::withBuiltins();
		$registry->register(StepRepeat::class);
		$parsed = (new AoXmlParser($registry))->parse((new AoXmlSerializer())->export(self::repeat(), self::context()));
		$this->assertSame(
			(new PlainExporter())->export(self::repeat(), self::context()),
			(new PlainExporter())->export($parsed, self::context()),
		);
	}

	private static function repeat(): Document {
		return B::document(StepRepeat::of(4, 'Bracelet Circuitry', B::section('Step 3')->add(B::p('Circuitry + Bracelet = Bracelet'))));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
