<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	EventManager,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	MyOrg,
	Nadybot,
	SettingHandlers\ColorSettingHandler,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'topic',
		accessLevel: AccessLevel::Guest,
		description: 'Shows Topic',
	),
	NCA\DefineCommand(
		command: ChatTopicController::CMD_TOPIC_SET,
		accessLevel: AccessLevel::RaidLeader,
		description: 'Changes Topic',
	),
]
class ChatTopicController extends ModuleInstance {
	public const string CMD_TOPIC_SET = 'topic set/clear';

	/** Topic for Private Channel, stored as AoXML */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $topic = '';

	/** Character who set the topic */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $topicSetby = '';

	/** Time the topic was set */
	#[NCA\Setting\Timestamp(mode: SettingMode::NoEdit)]
	public int $topicTime = 0;

	/** Color of the topic */
	#[NCA\Setting\Color]
	public string $topicColor = '#FF0000';

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private ChatRallyController $chatRallyController;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MyOrg $myOrg;

	/** Show the current topic */
	#[NCA\HandlesCommand('topic')]
	public function topicCommand(CmdContext $context): void {
		if ($this->topic === '') {
			$context->reply(B::text('No topic set.'));
			return;
		}
		$context->reply($this->buildTopicMessage());
	}

	/** Clear the topic */
	#[NCA\HandlesCommand(self::CMD_TOPIC_SET)]
	public function topicClearCommand(CmdContext $context, #[NCA\Parameter\Str('clear')] string $action): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$event = new TopicClearEvent(
			player: $context->char->name,
			topic: $this->topic,
		);
		$this->setTopic($context->char->name, '');
		$context->reply(B::success('Topic has been cleared.'));
		$this->eventManager->dispatch($event);
	}

	/** Set a new topic */
	#[NCA\HandlesCommand(self::CMD_TOPIC_SET)]
	public function topicSetCommand(CmdContext $context, InlineContent $topic): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$topic = StoredText::fromContent($topic);
		$this->setTopic($context->char->name, $topic);
		$context->reply(B::success('Topic has been updated.'));
		$event = new TopicSetEvent(
			topic: $topic,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/** Shows topic on logon of members */
	#[NCA\HandlesEvent]
	public function logonEvent(LogonEvent $eventObj): void {
		if ($this->topic === ''
			|| !$this->myOrg->isMember($eventObj->sender)
			|| !$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$msg = $this->buildTopicMessage();
		$this->chatBot->sendMassTell($msg, $eventObj->sender);
	}

	/** Shows topic when someone joins the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivEvent(JoinMyPrivEvent $eventObj): void {
		if ($this->topic === '') {
			return;
		}
		$msg = $this->buildTopicMessage();
		$this->chatBot->sendMassTell($msg, $eventObj->sender);
	}

	/**
	 * Set the topic, or clear it if $msg is empty
	 *
	 * @param string $name Who set it
	 * @param string $msg  The topic, as AoXML
	 */
	public function setTopic(string $name, string $msg): void {
		$this->settingManager->save('topic_time', (string)time());
		$this->settingManager->save('topic_setby', $name);
		$this->settingManager->save('topic', $msg);

		if ($msg === '') {
			$this->chatRallyController->clear();
		}
	}

	/** Builds current topic information message and returns it. */
	public function buildTopicMessage(): InlineContent {
		$topic = StoredText::display($this->markup, $this->topic);
		return B::text(
			'Topic: ',
			B::color(ColorSettingHandler::hexOf($this->topicColor) ?? '#FF0000', $topic),
			' (set by ',
			B::char($this->topicSetby, $this->topicSetby),
			', ',
			B::strong(B::duration(time() - $this->topicTime), ' ago'),
			')',
		);
	}
}
