<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\COMMENT_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Markup;
use Nadybot\Modules\COMMENT_MODULE\{Comment, CommentController, ReputationController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

#[CoversClass(CommentController::class)]
#[CoversClass(ReputationController::class)]
class CommentControllerTest extends TestCase {
	private const string ID = '01a254c4-9bd5-73ff-9a36-a81c17d66e4c';

	#[Test]
	public function showsACommentWithItsAuthorDateAndDeleteLink(): void {
		$this->assertSame(
			'Leaves <item id="1/2" ql="300">Ofab Armor</item> on the floor (<strong>Nady</strong>, '.
				'<datetime value="2026-12-08T08:00:00Z"/>) [<cmd label="delete">comment del ' . self::ID . '</cmd>]',
			$this->render($this->comments()->formatComment(
				self::comment('Leaves <item id="1/2" ql="300">Ofab Armor</item> on the floor')
			)),
		);
	}

	#[Test]
	public function showsTheCategoryIfAsked(): void {
		$this->assertStringContainsString(
			'(<strong>Nady</strong>, <strong>raid</strong>, <datetime',
			$this->render($this->comments()->formatComment(self::comment('x'), true)),
		);
	}

	#[Test]
	public function listsTheCommentsInASectionPerCharacter(): void {
		$formatted = $this->comments()->formatComments(
			[self::comment('first', 'Tara'), self::comment('second', 'Pande'), self::comment('third', 'Tara')],
			false,
		);
		$this->assertSame([2, 2, 3], [$formatted->numChars, $formatted->numMains, $formatted->numComments]);
		$rendered = $this->render(...$formatted->blocks);
		$this->assertMatchesRegularExpression(
			'#^<section title="Tara">\s*<ul>\s*<li>first .*</li>\s*<li>third .*</li>\s*</ul>\s*</section>\s*'.
				'<pagebreak/>\s*<section title="Pande">\s*<ul>\s*<li>second .*</li>\s*</ul>\s*</section>$#s',
			$rendered,
		);
	}

	#[Test]
	public function coloursReputationByItsSign(): void {
		$reputation = new ReputationController();
		self::inject($reputation, 'markup', self::markup());
		$this->assertSame('<green>+1 Nice</green>', $this->render($reputation->commentText(self::comment('+1 Nice'))));
		$this->assertSame('<red>-1 Ninja &amp; looter</red>', $this->render($reputation->commentText(self::comment('-1 Ninja &amp; looter'))));
	}

	private function comments(): CommentController {
		$controller = new CommentController();
		self::inject($controller, 'markup', self::markup());
		return $controller;
	}

	private static function comment(string $text, string $character='Tara'): Comment {
		return new Comment(
			character: $character,
			created_by: 'Nady',
			category: 'raid',
			created_at: 1_796_716_800,
			comment: $text,
			id: Uuid::fromString(self::ID),
		);
	}

	private static function markup(): Markup {
		$markup = new Markup();
		self::inject($markup, 'logger', new NullLogger());
		return $markup;
	}

	private static function inject(object $instance, string $name, object $value): void {
		(new \ReflectionProperty($instance::class, $name))->setValue($instance, $value);
	}

	private function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
