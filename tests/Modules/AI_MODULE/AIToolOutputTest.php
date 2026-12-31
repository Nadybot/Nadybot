<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\AI_MODULE;

use Amp\Cancellation;
use Amp\Http\Client\{ApplicationInterceptor, DelegateHttpClient, HttpClientBuilder, Request, Response};
use AO\Markup\{Build as B, Content};
use Nadybot\Core\{CmdContext, Markup, Safe};
use Nadybot\Modules\AI_MODULE\{AIController, CommandOutput, Conversation, ConversationStore, ExposedFunction};
use Nadybot\Modules\AI_MODULE\Models\Role;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** What an AI gets from a tool, and what the user sees if the AI passes it on */
#[CoversClass(AIController::class)]
#[CoversClass(CommandOutput::class)]
class AIToolOutputTest extends TestCase {
	use CreatesMarkup;

	private const string FORWARD = 'FORWARD_LAST_TOOL_OUTPUT';

	private Markup $markup;

	private Conversation $conversation;

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
	}

	#[Test]
	public function forwardsTheRepliesOfACommandUnchanged(): void {
		$output = new CommandOutput();
		$output->reply(B::text('Hi ', B::emoji('🙂', ':-)')));
		$output->reply(['one', B::window('Popup')->add(B::p(B::cmd('help')))->asDocument()]);
		$this->assertSame($output->getReplies(), $this->ask($output, self::FORWARD));
	}

	#[Test]
	public function theModelReadsLinksItCanRepeat(): void {
		$output = new CommandOutput();
		$output->reply(B::p('Wear ', B::item(1, 2, 3, 'Cloak'), ' & go'));
		$output->reply('second');
		$reply = $this->ask($output, "Wear <a href='itemref://1/2/3'>Cloak</a>.");

		$seen = Safe::jsonDecode($this->conversation->getLastToolResult() ?? '', \Nadylib\Type\string());
		$this->assertMatchesRegularExpression("~^Wear <a href=['\"]?itemref://1/2/3['\"]?>Cloak</a> &amp; go\nsecond\n$~", $seen);
		$this->assertCount(1, $reply);
		$this->assertStringContainsString('Wear <item id="1/2" ql="3">Cloak</item>.', $this->markup->aoxml($reply[0]));
	}

	/** E.g. a website: whatever is in there must not become a link or a color */
	#[Test]
	public function theResultOfOtherToolsIsText(): void {
		$reply = $this->ask("<a href='chatcmd:///tell Nady hi'>x</a>\n<red>\"y\"", self::FORWARD);
		$this->assertCount(1, $reply);
		$this->assertSame("<a href='chatcmd:///tell Nady hi'>x</a>\n<red>\"y\"", $this->markup->plain($reply[0]));
	}

	#[Test]
	public function aLaterToolReplacesTheRepliesOfACommand(): void {
		$conversation = new Conversation();
		$conversation->push(Conversation::msg(Role::TOOL, 'a'), replies: ['a']);
		$this->assertSame(['a'], $conversation->getLastToolReplies());
		$conversation->push(Conversation::msg(Role::ASSISTANT, 'b'));
		$this->assertSame(['a'], $conversation->getLastToolReplies());
		$conversation->push(Conversation::msg(Role::TOOL, 'c'));
		$this->assertSame([], $conversation->getLastToolReplies());
	}

	/**
	 * Let the AI call one tool, and then answer
	 *
	 * @param string|CommandOutput $toolResult What the tool returns
	 * @param string               $answer     What the AI answers after that
	 *
	 * @return list<string|Content> What the user gets
	 */
	private function ask(string|CommandOutput $toolResult, string $answer): array {
		$store = new ConversationStore();
		$this->conversation = $store->getOrCreate('key');
		$this->conversation->push(Conversation::msg(Role::USER, 'question'));
		$controller = new AIController();
		$this->setProperties($controller, [
			'markup' => $this->markup,
			'logger' => new NullLogger(),
			'config' => (new \ReflectionProperty(Markup::class, 'config'))->getValue($this->markup),
			'settingManager' => (new \ReflectionProperty(Markup::class, 'settingManager'))->getValue($this->markup),
			'conversationStore' => $store,
			'http' => (new HttpClientBuilder())->intercept($this->api([
				[
					'finish_reason' => 'tool_calls',
					'message' => ['role' => 'assistant', 'tool_calls' => [[
						'id' => '1',
						'type' => 'function',
						'function' => ['name' => 'tool', 'arguments' => '{}'],
					]]],
				],
				['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $answer]],
			])),
		]);
		(new \ReflectionProperty($controller, 'toolFunctions'))->setValue($controller, [
			'tool' => new ExposedFunction('tool', static fn (): string|CommandOutput => $toolResult),
		]);
		$context = (new \ReflectionClass(CmdContext::class))->newInstanceWithoutConstructor();
		$context->shutdownFunctions = [];
		(new \ReflectionProperty($context, 'started'))->setValue($context, microtime(true));
		$result = $controller->sendCommand($context, 'model', 'key');

		/** @var list<string|Content> */
		return (new \ReflectionMethod($controller, 'formatReply'))->invoke($controller, $result);
	}

	/** @param list<array<string,mixed>> $choices What the API answers, one per request */
	private function api(array $choices): ApplicationInterceptor {
		return new class ($choices) implements ApplicationInterceptor {
			/** @param list<array<string,mixed>> $choices */
			public function __construct(private array $choices) {
			}

			public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response {
				$body = \Safe\json_encode([
					'id' => '1',
					'object' => 'chat.completion',
					'created' => 1_700_000_000,
					'model' => 'model',
					'choices' => [['index' => 0, ...(array_shift($this->choices) ?? [])]],
				]);
				return new Response('1.1', 200, null, [], $body, $request);
			}
		};
	}
}
