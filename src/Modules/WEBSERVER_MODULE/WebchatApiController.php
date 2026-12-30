<?php declare(strict_types=1);

namespace Nadybot\Modules\WEBSERVER_MODULE;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	CmdContext,
	CommandManager,
	CommandText,
	EventManager,
	Markup,
	MessageHub,
	ModuleInstance,
	Nadybot,
	Registry,
	Routing\Character,
	Routing\Source,
};
use Nadybot\Core\Types\{AccessLevel, HopColorType};
use Nadybot\Modules\{
	WEBSOCKET_MODULE\WebsocketCommandReply,
};
use Revolt\EventLoop;

#[NCA\Instance]
class WebchatApiController extends ModuleInstance {
	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private WebChatConverter $webChatConverter;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandManager->registerSource(Source::WEB);
	}

	/** Send a message to the org chat */
	#[
		Http\Api('/chat/web'),
		Http\POST,
		Http\AccessLevel(AccessLevel::Member),
		Http\RequestBody(class: 'string', desc: 'The text to send', required: true),
		Http\ApiResult(code: 204, desc: 'Message sent')
	]
	public function sendWebMessageEndpoint(Request $request): Response {
		/** @var ?string */
		$user = $request->getAttribute(WebserverController::USER);

		/** @var ?string */
		$message = $request->getAttribute(WebserverController::BODY);
		if (!is_string($message) || !isset($user)) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}
		$message = CommandText::fromPlainWithItems($message);
		$content = CommandText::toContent($message);
		$src = new WebSource(
			type: Source::WEB,
			name: 'Web',
			color: '',
		);
		$src->renderAs = $src->render(null);
		$color = $this->messageHub->getHopColor([$src], Source::WEB, new Source(Source::WEB, 'Web'), HopColorType::TagColor);
		if (isset($color->tag_color)) {
			$src->color = $color->tag_color;
		} else {
			$src->color = '';
		}
		$eventColor = '';
		$color = $this->messageHub->getHopColor([$src], Source::WEB, new Source(Source::WEB, 'Web'), HopColorType::TextColor);
		if (isset($color->text_color)) {
			$eventColor = $color->text_color;
		}
		$eventMessage = $this->webChatConverter->convertMessage($this->markup->bbml($content)[0]);
		$event = new AOWebChatEvent(
			channel: 'web',
			color: $eventColor,
			sender: $user,
			message: $eventMessage,
			path: [
				$src,
			]
		);
		$this->eventManager->dispatch($event);

		$rMessage = $this->markup->routableMessage($content);
		$rMessage->setCharacter(
			new Character($user)
		);
		$rMessage->prependPath(new Source(Source::WEB, 'Web'));
		$this->messageHub->handle($rMessage);

		$sendto = new WebsocketCommandReply();
		Registry::injectDependencies($sendto);
		$context = new CmdContext(
			charName: $user,
			source: Source::WEB,
			sendto: $sendto,
			message: $message,
		);
		EventLoop::queue(function () use ($context): void {
			$uid = $this->chatBot->getUid($context->char->name);
			$context->char->id = $uid;
			$this->commandManager->checkAndHandleCmd($context);
		});
		return new Response(status: HttpStatus::NO_CONTENT);
	}
}
