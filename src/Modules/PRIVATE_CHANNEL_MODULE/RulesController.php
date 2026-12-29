<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE;

use Amp\File\FilesystemException;
use AO\Markup\{Build as B, Document};
use AO\Markup\Builder\WindowBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	Events\JoinMyPrivEvent,
	Markup\DocumentFiles,
	ModuleInstance,
	Nadybot,
	Types\AccessLevel,
};

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'rules',
		accessLevel: AccessLevel::All,
		description: 'Rules of this bot',
	),
	NCA\DefineCommand(
		command: 'raidrules',
		accessLevel: AccessLevel::All,
		description: 'Raid rules of this bot',
	)
]
class RulesController extends ModuleInstance {
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DocumentFiles $files;

	#[NCA\Inject]
	private BotConfig $config;

	/** See the rules for this bot */
	#[NCA\HandlesCommand('rules')]
	#[NCA\Untestable]
	#[NCA\Help\Epilogue(
		'To set up rules for this bot, put a file into'.
		'<indent><strong>data/rules.aoxml</strong> or <strong>data/rules.txt</strong></indent>'.
		'Files ending in .aoxml are written in AoXML.'
	)]
	public function rulesCommand(CmdContext $context): void {
		$rulesPath = "{$this->config->paths->data}/rules";
		try {
			$file = $this->files->find($rulesPath);
			if (!isset($file)) {
				$context->reply(B::text('This bot does not have any rules defined yet.'));
				return;
			}
			$content = $this->files->load($file);
		} catch (FilesystemException) {
			$context->reply(B::error('This bot has rules defined, but I was unable to read them.'));
			return;
		}
		$context->reply($this->getRulesWindow($content, 'rules')->asDocument());
	}

	/** See the raid rules for this bot */
	#[NCA\HandlesCommand('raidrules')]
	#[NCA\Untestable]
	#[NCA\Help\Epilogue(
		'To set up raid rules for this bot, put a file into'.
		'<indent><strong>data/raidrules.aoxml</strong> or <strong>data/raidrules.txt</strong></indent>'.
		'Files ending in .aoxml are written in AoXML.'
	)]
	public function raidrulesCommand(CmdContext $context): void {
		$rulesPath = "{$this->config->paths->data}/raidrules";
		try {
			$file = $this->files->find($rulesPath);
			if (!isset($file)) {
				$context->reply(B::text('This bot does not have any raid rules defined yet.'));
				return;
			}
			$content = $this->files->load($file);
		} catch (FilesystemException) {
			$context->reply(B::error('This bot has raid rules defined, but I was unable to read them.'));
			return;
		}
		$context->reply($this->getRulesWindow($content, 'raid rules')->asDocument());
	}

	/** If you defined rules, send them to people joining the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivateChannelShowRulesEvent(JoinMyPrivEvent $eventObj): void {
		$rulesPath = "{$this->config->paths->data}/rules";
		try {
			$file = $this->files->find($rulesPath);
			if (!isset($file)) {
				return;
			}
			$content = $this->files->load($file);
		} catch (FilesystemException) {
			return;
		}
		$this->chatBot->sendMassTell(
			$this->getRulesWindow($content, 'rules')->asDocument(),
			$eventObj->sender
		);
	}

	/** The rules file as a popup window of this bot */
	private function getRulesWindow(Document $content, string $what): WindowBuilder {
		return B::window($this->config->main->character . "'s {$what}")
			->add($content);
	}
}
