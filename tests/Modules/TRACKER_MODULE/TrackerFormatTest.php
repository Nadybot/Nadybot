<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\TRACKER_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\PlainExporter;
use Nadybot\Core\{Config\BotConfig, Markup};
use Nadybot\Core\Attributes\Setting\Template;
use Nadybot\Core\DBSchema\Player;
use Nadybot\Core\Types\{Faction, Profession};
use Nadybot\Modules\TRACKER_MODULE\Migrations\MigrateTrackerFormatToAoXml;
use Nadybot\Modules\TRACKER_MODULE\TrackerController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(TrackerController::class)]
#[CoversClass(MigrateTrackerFormatToAoXml::class)]
class TrackerFormatTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function formerOptions(): iterable {
		yield 'highlighted name' => [
			'TRACK: <highlight>{name}<end> logged <on>on<end>.',
			'TRACK: <strong>{name}</strong> logged <on>on</on>.',
		];
		yield 'former default for logons' => [
			'TRACK: <{faction}>{name}<end> ({level}, {profession}), <{faction}>{org}<end> logged <on>on<end>.',
			'TRACK: {c-name}{?level: ({c-level}/{c-ai-level}, {profession})}{?org:, {c-org}} logged <on>on</on>.',
		];
		yield 'title level' => [
			'<{faction}>{FACTION}<end>: <{faction}>{name}<end>, TL<highlight>{tl}<end> {prof} logged <on>on<end>.',
			'{c-faction}: {c-name}{?tl:, TL<strong>{tl}</strong> {short-prof}} logged <on>on</on>.',
		];
		yield 'short' => ['<on>+<end> <{faction}>{name}<end>', '<on>+</on> {c-name}'];
		yield 'short with details' => [
			'<on>+<end> <{faction}>{name}<end> ({level}, {prof}), <{faction}>{org}<end>',
			'<on>+</on> {c-name}{?level: ({c-level}/{c-ai-level}, {short-prof})}{?org:, {c-org}}',
		];
		yield 'former default for logoffs' => [
			'TRACK: <{faction}>{name}<end> logged <off>off<end>.',
			'TRACK: {c-name} logged <off>off</off>.',
		];
		yield 'title level for logoffs' => [
			'<{faction}>{FACTION}<end>: <{faction}>{name}<end>, TL<highlight>{tl}<end> {prof} logged <off>off<end>',
			'{c-faction}: {c-name}{?tl:, TL<strong>{tl}</strong> {short-prof}} logged <off>off</off>',
		];
		yield 'short for logoffs' => ['<off>-<end> <{faction}>{name}<end>', '<off>-</off> {c-name}'];
	}

	#[Test]
	#[DataProvider('formerOptions')]
	public function formerOptionsBecomeTheNewOnes(string $old, string $new): void {
		$this->assertSame($new, MigrateTrackerFormatToAoXml::convert($old));
		$options = [];
		foreach (['trackerLogon', 'trackerLogoff'] as $property) {
			$attribute = (new \ReflectionProperty(TrackerController::class, $property))->getAttributes(Template::class)[0];
			$options = [...$options, ...$attribute->getArguments()['options']];
		}
		$this->assertContains($new, $options);
	}

	/** @return iterable<string,array{string,?string}> */
	public static function customFormats(): iterable {
		yield 'rank and org' => [
			'{name}, {org_rank} of <highlight>{org}<end> is on',
			'{name},{?org: {org-rank}}{?org: of <strong>{org}</strong>} is on',
		];
		yield 'plain org' => ['{name} of {org}', '{name}{?org: of {org}}'];
		yield 'level outside of brackets' => ['{name} L{level} on', '{name} L{c-level}/{c-ai-level} on'];
		yield 'gender, breed and dimension' => ['{Gender} {breed} {name} {dimension}', '{gender} {breed} {name} {dimension}'];
		yield 'faction as color of other text' => ['<{faction}>Player {name}<end> is on', null];
	}

	#[Test]
	#[DataProvider('customFormats')]
	public function customFormatsAreConvertedIfPossible(string $old, ?string $new): void {
		$this->assertSame($new, MigrateTrackerFormatToAoXml::convert($old));
	}

	#[Test]
	public function messagesOnlyShowWhatIsKnown(): void {
		$tracker = self::tracker();
		$nady = self::player('Rainbow & Co');
		$this->assertSame(
			'TRACK: Nady (220/30, Bureaucrat), Rainbow & Co logged on.',
			self::plain($tracker->getLogonMessage($nady, 'Nady'))
		);
		$this->assertSame(
			'TRACK: Nady (220/30, Bureaucrat) logged on.',
			self::plain($tracker->getLogonMessage(self::player(''), 'Nady'))
		);
		$this->assertSame('TRACK: Nady logged on.', self::plain($tracker->getLogonMessage(null, 'Nady')));
		$this->assertSame('TRACK: Nady logged off.', self::plain($tracker->getLogoffMessage($nady, 'Nady')));

		$tracker->trackerLogon = '{c-faction}: {c-name}{?tl:, TL{tl} {short-prof}} on RK{dimension}';
		$this->assertSame('Clan: Nady, TL7 Crat on RK5', self::plain($tracker->getLogonMessage($nady, 'Nady')));
		$this->assertSame('Unknown: Nady on RK5', self::plain($tracker->getLogonMessage(null, 'Nady')));
	}

	private static function player(string $org): Player {
		return new Player(
			charid: 1,
			name: 'Nady',
			dimension: 5,
			level: 220,
			faction: Faction::Clan,
			profession: Profession::Bureaucrat,
			ai_level: 30,
			guild: $org,
			guild_rank: 'Advisor',
		);
	}

	private static function tracker(): TrackerController {
		$markup = new Markup();
		self::inject($markup, 'logger', new NullLogger());
		$config = (new \ReflectionClass(BotConfig::class))->newInstanceWithoutConstructor();
		$mainType = (new \ReflectionProperty(BotConfig::class, 'main'))->getType();
		self::assertInstanceOf(\ReflectionNamedType::class, $mainType);
		/** @var class-string $mainClass */
		$mainClass = $mainType->getName();
		$main = (new \ReflectionClass($mainClass))->newInstanceWithoutConstructor();
		self::inject($main, 'dimension', 5);
		self::inject($config, 'main', $main);
		$tracker = new TrackerController();
		self::inject($tracker, 'markup', $markup);
		self::inject($tracker, 'config', $config);
		return $tracker;
	}

	private static function inject(object $instance, string $name, object|int $value): void {
		(new \ReflectionProperty($instance::class, $name))->setValue($instance, $value);
	}

	private static function plain(Content $content): string {
		return trim((new PlainExporter())->export(B::document($content), new RenderContext(new ArrayPlaceholderProvider([]))));
	}
}
