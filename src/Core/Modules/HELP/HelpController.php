<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\HELP;

use AO\Markup\{Build as B, Document};
use AO\Markup\Builder\ListBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\ExposeToAI,
	Attributes\Parameter\Str,
	BotRunner,
	ClassLoader,
	CmdContext,
	Collection,
	CommandAlias,
	CommandManager,
	DB,
	DBSchema\HelpTopic,
	Filesystem,
	HelpManager,
	Markup,
	ModuleInstance,
	Modules\CONFIG\ConfigController,
	Modules\PREFERENCES\Preferences,
	Safe,
	Text,
	Types\AccessLevel,
	Types\Status,
};
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'help',
		accessLevel: AccessLevel::All,
		description: 'Show help topics',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'adminhelp',
		accessLevel: AccessLevel::Mod,
		description: 'Show admin help topics',
		defaultStatus: Status::Enabled
	),
]
class HelpController extends ModuleInstance {
	public const string LEGEND_PREF = 'help_legend';

	/** Show mods the required access level for each command */
	#[NCA\Setting\Boolean] public bool $helpShowAL = true;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private HelpManager $helpManager;

	#[NCA\Inject]
	private Preferences $preferences;

	#[NCA\Inject]
	private ClassLoader $classLoader;

	#[NCA\Inject]
	private ConfigController $configController;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Setup]
	public function setup(): void {
		$this->helpManager->register(
			$this->moduleName,
			'about',
			'about.aoxml',
			AccessLevel::All,
			'Info about the development of Nadybot'
		);

		$this->commandAlias->register($this->moduleName, 'help about', 'about');
		$this->commandAlias->register($this->moduleName, 'help modules', 'modules');
	}

	public function getAbout(): Document {
		$version = BotRunner::getVersion();
		return B::window("About Nadybot {$version}")
			->add(B::aoxml(trim($this->fs->read(__DIR__ . '/about.aoxml')), version: $version))
			->asDocument();
	}

	/**
	 * Get a list of all commands defined on the bot
	 *
	 * @return list<array{"name":string, "description":string, "module": string}>
	 */
	#[ExposeToAI('help_topics')]
	public function aiGetAllHelp(CmdContext $context): array {
		$this->logger->notice('AI Getting list of help topics');
		return Collection::make($this->helpManager->getAllHelpTopics($context))
			/** @return array{"name":string, "description":string, "module": string} */
			->map(static function (HelpTopic $topic): array {
				return [
					'name' => $topic->name,
					'description' => $topic->description,
					'module' => $topic->module,
				];
			})->toList();
	}

	/** Get a list of all help topics */
	#[NCA\HandlesCommand('help')]
	public function helpListCommand(
		CmdContext $context,
		#[Str('topics', 'list')] string $action
	): void {
		$data = new Collection($this->helpManager->getAllHelpTopics($context));

		if (count($data) === 0) {
			$context->reply(B::format('No help files found.'));
			return;
		}

		/** @var array<string,ListBuilder> */
		$modules = [];
		foreach ($data as $row) {
			$modules[$row->module] ??= B::ul();
			$modules[$row->module]->addItem(
				B::cmd("help {$row->name}", $row->name),
				': ',
				$this->markup->inlineBbml($row->description) ?? $row->description,
			);
		}

		$window = B::window('Help (main)');
		$first = true;
		foreach ($modules as $module => $topics) {
			if (!$first) {
				$window->add(B::pagebreak());
			}
			$first = false;
			$window->add(B::section($module)->add($topics));
		}
		$context->reply($window->asDocument());
	}

	/** Get the initial help overview */
	#[NCA\HandlesCommand('help')]
	public function helpCommand(CmdContext $context): void {
		$overview = B::aoxml(
			trim($this->fs->read(__DIR__ . '/overview.aoxml')),
			version: BotRunner::getVersion(),
			database: $this->db->getVersion(),
			php_version: \PHP_VERSION,
		);
		$context->reply(B::window('Help')->add($overview)->asDocument());
	}

	/** Get an explanation of the syntax used throughout the help */
	#[NCA\HandlesCommand('help')]
	public function helpSyntaxCommand(
		CmdContext $context,
		#[Str('syntax')] string $action
	): void {
		$context->reply(
			B::window('Help')->add($this->helpManager->readHelpFile(__DIR__ . '/syntax.aoxml'))->asDocument()
		);
	}

	/** Get a list of all modules with their short description */
	#[NCA\HandlesCommand('help')]
	public function helpModulesCommand(
		CmdContext $context,
		#[Str('modules')] string $action
	): void {
		$modules = $this->classLoader->getRegisteredModules();

		/** @var array<string,string> */
		$data = [];
		foreach ($modules as $module => $path) {
			// The descriptions are the modules' README.txt, so they are BBML
			$data[$module] = Safe::pregReplaceCallback(
				"/(https?:\/\/[^\s\n<]+)/s",
				static function (array $matches): string {
					return Text::makeChatcmd($matches[1], "/start {$matches[1]}");
				},
				$this->configController->getModuleDescription($module) ?? '&lt;no description&gt;',
			);
		}
		ksort($data);

		$window = B::window('Help');
		if ($this->commandManager->couldRunCommand($context, 'config HELP')) {
			$window->add(B::format(
				"Use {command} to configure a module's settings, events and commands.",
				command: B::syntax('config <module name>'),
			));
		}
		foreach ($data as $module => $description) {
			$window->add(B::pagebreak(), B::section($module)->add($this->markup->importBbml($description)));
		}
		$context->reply($window->asDocument());
	}

	/** Get the initial adminhelp overview */
	#[NCA\HandlesCommand('adminhelp')]
	public function adminhelpCommand(CmdContext $context): void {
		$context->reply(
			B::window('Help')->add($this->helpManager->readHelpFile(__DIR__ . '/adminhelp.aoxml'))->asDocument()
		);
	}

	/** Enable or disable showing the syntax explanation on every help page */
	#[NCA\HandlesCommand('help')]
	public function helpLegendSettingCommand(
		CmdContext $context,
		bool $enable,
		#[Str('explanation', 'legend')] string $topic
	): void {
		$this->preferences->save(
			$context->char->name,
			self::LEGEND_PREF,
			$enable ? '1' : '0'
		);
		$context->reply(B::format(
			'Showing the syntax explanation is now {state}.',
			state: $enable ? B::on('on') : B::off('off'),
		));
	}

	/**
	 * See help for a given topic
	 *
	 * The topic can be a module name, a command or a topic like 'budatime'
	 */
	#[NCA\HandlesCommand('help')]
	public function helpShowCommand(CmdContext $context, string $topic): void {
		$topic = strtolower($topic);

		if ($topic === 'about') {
			$context->reply($this->getAbout());
			return;
		}

		// check for alias
		$row = $this->commandAlias->get($topic);
		if ($row !== null && $row->status === Status::Enabled) {
			$topic = explode(' ', $row->cmd)[0];
		}

		$help = $this->helpManager->findDocument($topic, $context->char->name);
		if ($help === null) {
			$context->reply($this->commandManager->getCmdHelpFromCode($topic, $context));
			return;
		}
		$topic = ucfirst($topic);
		$context->reply(B::window("Help ({$topic})")->add($help)->asDocument());
	}

	/**
	 * Get help for a given topic/command
	 *
	 * The topic can be a module name, a command or a topic like 'budatime'
	 *
	 * @param string $topic The topic/command to get help for
	 */
	#[ExposeToAI('help')]
	public function aiGetHelp(CmdContext $context, string $topic): string {
		$topic = strtolower($topic);

		$this->logger->notice("AI Getting help for '{topic}'", ['topic' => $topic]);

		// check for alias
		$row = $this->commandAlias->get($topic);
		if ($row !== null && $row->status === Status::Enabled) {
			$topic = explode(' ', $row->cmd)[0];
		}

		$blob = $this->helpManager->find($topic, $context->char->name);
		if ($blob === null) {
			return $this->commandManager->getCmdHelpFromCode($topic, $context);
		}
		$topic = ucfirst($topic);
		return Text::makeBlob("Help ({$topic})", $blob);
	}
}
