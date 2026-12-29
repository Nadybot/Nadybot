<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\FUN_MODULE;

use AO\Markup\Content;
use Nadybot\Core\{DB, MyOrg, Nadybot, QueryBuilder};
use Nadybot\Core\Events\LogonEvent;
use Nadybot\Core\Modules\ALTS\AltsController;
use Nadybot\Core\Modules\PREFERENCES\Preferences;
use Nadybot\Modules\FUN_MODULE\{Fun, FunController, GreetController};
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(GreetController::class)]
class GreetControllerTest extends TestCase {
	use CreatesMarkup;

	#[Test]
	public function logonGreetingsWithoutTheirCondition(): void {
		$this->assertSame(['Welcome back, Nady'], $this->greetingsOnLogon('name=Nady Welcome back, *name*'));
	}

	#[Test]
	public function logonGreetingsOfOthersAreNotUsed(): void {
		$this->assertSame([], $this->greetingsOnLogon('name=Nadya Welcome back, *name*'));
	}

	/** @return list<string> What the bot sends to the org if Nady logs on */
	private function greetingsOnLogon(string $greeting): array {
		$query = $this->createStub(QueryBuilder::class);
		$query->method('whereIn')->willReturnSelf();
		$query->method('asObjArr')->willReturn([new Fun(type: GreetController::TYPE_CUSTOM, content: $greeting)]);
		$db = $this->createStub(DB::class);
		$db->method('table')->willReturn($query);
		$myOrg = $this->createStub(MyOrg::class);
		$myOrg->method('isMember')->willReturn(true);
		$alts = $this->createStub(AltsController::class);
		$alts->method('getMainOf')->willReturnArgument(0);

		$markup = $this->createMarkup();
		$sent = [];
		$chatBot = $this->createStub(Nadybot::class);
		$chatBot->method('isReady')->willReturn(true);
		$chatBot->method('sendGuild')->willReturnCallback(
			static function (string|Content|iterable $message) use (&$sent, $markup): void {
				assert($message instanceof Content);
				$sent []= implode('', $markup->bbml($message));
			}
		);

		$fun = new FunController();
		$this->setProperties($fun, ['markup' => $markup]);
		$controller = new GreetController();
		$controller->greetDelay = 0;
		$controller->greetPropability = 100;
		$this->setProperties($controller, [
			'chatBot' => $chatBot,
			'fun' => $fun,
			'altsController' => $alts,
			'prefs' => $this->createStub(Preferences::class),
			'db' => $db,
			'myOrg' => $myOrg,
		]);
		$controller->sendRandomLogonGreeting(new LogonEvent(sender: 'Nady', uid: 1, wasOnline: false));
		return $sent;
	}
}
