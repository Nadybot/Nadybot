<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PROFILE;

use function Safe\json_encode;
use Amp\File\FilesystemException;

use AO\Markup\{Build as B, Content, Document};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandAlias,
	CommandManager,
	Config\BotConfig,
	DB,
	Exceptions\UserException,
	Filesystem,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Nadybot,
	Safe,
	SettingManager,
	SubcommandManager,
	Types\AccessLevel,
	Types\CommandReply,
	Types\SettingMode,
	Types\Status,
};
use Nadybot\Core\Attributes\Parameter\{FilenameStr,Remove,Str};
use Nadybot\Core\CommandText;
use Nadybot\Core\DBSchema\{
	CmdAlias,
	CmdPermSetMapping,
	CmdPermission,
	CmdPermissionSet,
	EventCfg,
	ExtCmdPermissionSet,
	RouteHopColor,
	RouteHopFormat,
	Setting,
};
use Nadybot\Modules\RELAY_MODULE\RelayController;
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\HasTests,
	NCA\Instance,
	NCA\DefineCommand(
		command: 'profile',
		accessLevel: AccessLevel::Admin,
		description: 'View, add, remove, and load profiles',
		alias: 'profiles'
	)
]
class ProfileController extends ModuleInstance {
	/** @var string */
	public const string FILE_EXT = '.txt';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private RelayController $relayController;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private Markup $markup;

	private string $path;

	#[NCA\Setup]
	public function setup(): void {
		$dataPath = $this->config->paths->data;
		$this->path = "{$dataPath}/profiles/";

		// make sure that the profile folder exists
		if (!$this->fs->isDirectory($this->path)) {
			try {
				$this->fs->createDirectory($this->path, 0o777);
			} catch (Exception $e) {
				$this->logger->warning('Unable to create profile directory {dir}: {error}', [
					'dir' => $this->path,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
			}
		}
	}

	/**
	 * Get a list of all stored profiles
	 *
	 * @return list<string>
	 */
	public function getProfileList(): array {
		$fileList = $this->fs->listFiles($this->path);
		$profileList = [];

		foreach ($fileList as $fileName) {
			// if file has the correct extension, it's a profile file
			if (str_ends_with($fileName, static::FILE_EXT)) {
				$profileList []= str_replace(static::FILE_EXT, '', $fileName);
			}
		}

		sort($profileList);
		return $profileList;
	}

	/** See the list of available profiles */
	#[NCA\HandlesCommand('profile')]
	#[NCA\Help\Epilogue(
		'Note: Profiles are stored in ./data/profiles. '.
		"Only lines that start with '!' will be executed and all other lines will ".
		'be ignored. Feel free to add or edit profiles as you wish.'
	)]
	public function profileListCommand(CmdContext $context): void {
		try {
			$profileList = $this->getProfileList();
		} catch (Exception $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}
		if (count($profileList) === 0) {
			$context->reply(B::text('No profiles available.'));
			return;
		}

		$list = B::ul();
		foreach ($profileList as $profile) {
			$list->addItem(B::format(
				'{name} [{view}] [{load}]',
				name: ucfirst(strtolower($profile)),
				view: B::cmd("profile view {$profile}", 'view'),
				load: B::cmd("profile load {$profile}", 'load'),
			));
		}
		$context->reply(B::window('Profiles (' . count($profileList) . ')')->add(
			$list,
			B::orange(
				'Warning: Running a profile script will change your configuration. '.
				'Proceed only if you understand the consequences.'
			),
		)->asDocument());
	}

	/** View a profile */
	#[NCA\HandlesCommand('profile')]
	public function profileViewCommand(
		CmdContext $context,
		#[Str('view')] string $action,
		#[FilenameStr] string $profileName
	): void {
		$filename = $this->getFilename($profileName);
		if (!$this->fs->exists($filename)) {
			$context->reply(self::noSuchProfile($profileName));
			return;
		}
		$context->reply(
			B::window("Profile {$profileName}")
				->add($this->renderProfile($this->fs->read($filename)))
				->asDocument()
		);
	}

	/** Save the current configuration as a profile */
	#[NCA\HandlesCommand('profile')]
	public function profileSaveCommand(
		CmdContext $context,
		#[Str('save')] string $action,
		#[FilenameStr] string $profileName
	): void {
		try {
			$saved = $this->saveProfile($profileName);
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
			return;
		}
		if (!$saved) {
			$context->reply(B::formatError('The profile <strong>{name}</strong> could not be written.', name: $profileName));
			return;
		}
		$context->reply(B::formatSuccess('Profile <strong>{name}</strong> has been saved.', name: $profileName));
	}

	/**
	 * Save the current configuration as profile $profileName
	 *
	 * @return bool false if the file could not be written
	 *
	 * @throws UserException if the profile already exists
	 */
	public function saveProfile(string $profileName): bool {
		$filename = $this->getFilename($profileName);
		if ($this->fs->exists($filename)) {
			throw new UserException(B::format('Profile <strong>{name}</strong> already exists.', name: $profileName));
		}
		$contents = "# Permission maps\n";
		$sets = $this->commandManager->getExtPermissionSets();
		$setData = json_encode($sets, \JSON_UNESCAPED_SLASHES|\JSON_UNESCAPED_UNICODE);
		$setData = Safe::pregReplace("/\"id\":\d+,/", '', $setData);

		/** @var string $setData */
		$contents .= "!permissions {$setData}\n";

		$contents .= "\n# Settings\n";

		// Read-only settings cannot be loaded with !settings save
		$readOnly = array_flip(
			$this->db->table(Setting::getTable())
				->where('mode', SettingMode::NoEdit->value)
				->pluckStrings('name')
				->toArray()
		);
		foreach ($this->settingManager->getSettings() as $name => $value) {
			if ($name === 'botid' || $name === 'version' || str_ends_with($name, '_db_version')) {
				continue;
			}
			if (isset($readOnly[$name])) {
				continue;
			}
			$contents .= "!settings save {$name} {$value->value}\n";
		}
		$contents .= "\n# Events\n";

		$data = $this->db->table(EventCfg::getTable())->asObj(EventCfg::class);
		foreach ($data as $row) {
			$status = 'disable';
			if ($row->status === Status::Enabled) {
				$status = 'enable';
			}
			$contents .= "!config event {$row->type} {$row->file} {$status} all\n";
		}
		$contents .= "\n# Commands\n";

		$data = $this->commandManager->getAll(true);
		foreach ($data as $row) {
			foreach ($row->permissions as $channel => $permissions) {
				$status = $permissions->enabled ? 'enable' : 'disable';
				$contents .= "!config {$row->cmdevent} {$row->cmd} {$status} {$channel}\n";
				$contents .= "!config {$row->cmdevent} {$row->cmd} admin {$channel} {$permissions->access_level->value}\n";
			}
		}
		$contents .= "\n# Aliases\n";

		$data = $this->db->table(CmdAlias::getTable())
			->where('status', 1)
			->orderBy('alias')
			->asObj(CmdAlias::class);
		foreach ($data as $row) {
			$contents .= "!alias rem {$row->alias}\n";
			$contents .= "!alias add {$row->alias} {$row->cmd}\n";
		}

		$contents .= "\n# Relays\n".
			"!relay remall\n".
			implode("\n", $this->relayController->getRelayDump()) . "\n";

		$contents .= "\n# Routes\n".
			"!route remall\n".
			implode("\n", $this->messageHub->getRouteDump(true)) . "\n";

		$contents .= "\n# Route colors\n".
			"!route color remall\n";

		$data = $this->db->table(RouteHopColor::getTable())
			->asObj(RouteHopColor::class);
		foreach ($data as $row) {
			if (isset($row->text_color)) {
				$contents .= "!route color text set {$row->hop} ";
				if (isset($row->where)) {
					$contents .= "-> {$row->where} ";
				}
				$contents .= $row->text_color . "\n";
			}
			if (isset($row->tag_color)) {
				$contents .= "!route color tag set {$row->hop} ";
				if (isset($row->where)) {
					$contents .= "-> {$row->where} ";
				}
				$contents .= $row->tag_color . "\n";
			}
		}

		$contents .= "\n# Route format\n".
			"!route format remall\n";

		$data = $this->db->table(RouteHopFormat::getTable())
			->asObj(RouteHopFormat::class);
		foreach ($data as $row) {
			if ($row->render === false) {
				$contents .= "!route format render {$row->hop} false\n";
			}
			$contents .= "!route format display {$row->hop} {$row->format}\n";
		}

		try {
			$this->fs->write($filename, $contents);
			return true;
		} catch (FilesystemException) {
			return false;
		}
	}

	/** Remove a profile */
	#[NCA\HandlesCommand('profile')]
	public function profileRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[FilenameStr] string $profileName
	): void {
		$filename = $this->getFilename($profileName);
		if (!$this->fs->exists($filename)) {
			$context->reply(self::noSuchProfile($profileName));
			return;
		}
		try {
			$this->fs->deleteFile($filename);
		} catch (FilesystemException $e) {
			$context->reply(B::formatError(
				'Unable to delete the profile <strong>{name}</strong>: {error}',
				name: $profileName,
				error: $e->getMessage(),
			));
			return;
		}
		$context->reply(B::formatSuccess('Profile <strong>{name}</strong> has been deleted.', name: $profileName));
	}

	/** Load a profile, replacing all your settings with the profile's */
	#[NCA\HandlesCommand('profile')]
	public function profileLoadCommand(
		CmdContext $context,
		#[Str('load')] string $action,
		#[FilenameStr] string $profileName
	): void {
		$filename = $this->getFilename($profileName);

		if (false === $this->fs->exists($filename)) {
			$context->reply(self::noSuchProfile($profileName));
			return;
		}
		$context->reply(B::format('Loading profile <strong>{name}</strong>...', name: $profileName));
		$output = $this->loadProfile($filename, $context->char->name);
		if ($output === null) {
			$context->reply(B::formatError('There was an error loading the profile <strong>{name}</strong>.', name: $profileName));
			return;
		}
		$context->reply(B::window("Profile Results: {$profileName}")->add($output)->asDocument());
	}

	public function getFilename(string $profileName): string {
		return $this->path . \DIRECTORY_SEPARATOR . $profileName . static::FILE_EXT;
	}

	/**
	 * Run the commands of the profile in $filename as $sender
	 *
	 * @return ?Document What each command replied, or null on error
	 */
	public function loadProfile(string $filename, string $sender): ?Document {
		$profileData = $this->fs->read($filename);
		$lines = explode("\n", $profileData);
		$this->db->awaitBeginTransaction();
		try {
			$profileSendTo = new ProfileCommandReply();
			$context = new CmdContext(
				charName: $sender,
				charId: $this->chatBot->getUid($sender),
				sendto: $profileSendTo,
				permissionSet: $this->commandManager->getPermissionSets()->firstOrFail()->name,
			);
			$numSkipped = 0;
			$results = [];
			for ($profileRow=0; $profileRow < count($lines); $profileRow++) {
				$line = $lines[$profileRow];
				if (substr($line, 0, 15) === '!settings save ') {
					$parts = explode(' ', $line, 4);
					if ($this->settingManager->get($parts[2]) === $parts[3]) {
						$numSkipped++;
						continue;
					}
				} elseif (count($parts = Safe::pregMatch('/^!config (cmd|subcmd) (.+) (enable|disable) ([^ ]+)$/', $line))) {
					$exists = $this->db->table(CmdPermission::getTable())
						->where('cmd', $parts[2])
						->where('permission_set', $parts[4])
						->where('enabled', $parts[3] === 'enable')
						->exists();
					if ($exists) {
						$numSkipped++;
						continue;
					}
				} elseif (count($parts = Safe::pregMatch('/^!config (cmd|subcmd) (.+) admin ([^ ]+) ([^ ]+)$/', $line))) {
					$exists = $this->db->table(CmdPermission::getTable())
						->where('cmd', $parts[2])
						->where('permission_set', $parts[3])
						->where('access_level', $parts[4])
						->exists();
					if ($exists) {
						$numSkipped++;
						continue;
					}
				} elseif (count($parts = Safe::pregMatch('/^!config event (.+) ([^ ]+) (enable|disable) ([^ ]+)$/', $line))) {
					$exists = $this->db->table(EventCfg::getTable())
						->where('type', $parts[1])
						->where('file', $parts[2])
						->where('status', ($parts[3] === 'enable') ? 1 : 0)
						->exists();
					if ($exists) {
						$numSkipped++;
						continue;
					}
				} elseif (substr($line, 0, 11) === '!alias rem ') {
					/** @psalm-suppress PossiblyUndefinedArrayOffset */
					$alias = explode(' ', $line, 3)[2];
					if (count($parts = Safe::pregMatch("/^!alias add \Q{$alias}\E (.+)$/", $lines[$profileRow+1]))) {
						$data = $this->db->table(CmdAlias::getTable())
							->where('status', 1)
							->where('alias', $alias)
							->firstObj(CmdAlias::class);
						if ($data !== null) {
							if ($data->cmd === $parts[1]) {
								$profileRow++;
								$numSkipped+=2;
								continue;
							}
						} else {
							$numSkipped++;
							continue;
						}
					}
				}
				if (count($matches = Safe::pregMatch('/^!permissions (.+)$/', $line))) {
					$this->loadPermissions($matches[1], $profileSendTo);
				} elseif (($line[0] ?? '') === '!') {
					// Aliases are stored as they were typed, everything else is plain text
					$context->message = str_starts_with($line, '!alias ')
						? substr($line, 1)
						: CommandText::fromPlain(substr($line, 1));
					$this->commandManager->syncProcessCmd($context);
				} else {
					$numSkipped++;
					continue;
				}
				$results []= B::pagebreak();
				$results []= B::section($line)->add(...$profileSendTo->take());
			}
			$this->db->commit();
			if ($numSkipped > 0) {
				$results []= B::footer(B::format(
					'Ignored {skipped}/{total} unchanged settings.',
					skipped: $numSkipped,
					total: count($lines),
				));
			}
			return B::document(...$results);
		} catch (Exception $e) {
			$this->logger->error('Could not load profile: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$this->db->rollback();
			return null;
		}
	}

	private function loadPermissions(string $export, CommandReply $reply): void {
		try {
			$json = Safe::jsonDecode($export, Type\vec(Type\dict(Type\string(), Type\mixed())));
			$sets = Hydrator::hydrateObjects(ExtCmdPermissionSet::class, $json)->getIterator();
		} catch (Exception $e) {
			$this->logger->error('Invalid permissions export: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$reply->reply(B::formatError('Invalid permissions export: <strong>{export}</strong>', export: $export));
			return;
		}
		$this->db->table(CmdPermission::getTable())->delete();
		$this->db->table(CmdPermissionSet::getTable())->delete();
		$this->db->table(CmdPermSetMapping::getTable())->delete();
		$reply->reply(B::success('All permissions reset'));

		$this->commandManager->commands = [];
		$this->subcommandManager->subcommands = [];
		foreach ($sets as $set) {
			$this->commandManager->createPermissionSet($set->name, $set->letter);
			$reply->reply(B::formatSuccess(
				'Created permission set <strong>{name}</strong> with letter <strong>{letter}</strong>.',
				name: $set->name,
				letter: $set->letter,
			));
			foreach ($set->mappings as $mapping) {
				$id = (string)$mapping->id;
				$mapping->id = Uuid::fromString($id);
				$map = new CmdPermSetMapping(...get_object_vars($mapping));
				$map->permission_set = $set->name;
				$this->db->insert($map);
				$reply->reply(B::formatSuccess(
					'Mapped <strong>{source}</strong> to <strong>{set}</strong> with {optional}prefix <strong>{symbol}</strong>, '.
					'{not}giving unknown command errors.',
					source: $map->source,
					set: $map->permission_set,
					optional: $map->symbol_optional ? 'optional ' : '',
					symbol: $map->symbol,
					not: $map->feedback ? '' : 'not ',
				));
			}
		}
		$this->commandManager->loadPermsetMappings();
		$this->commandManager->loadCommands();
		$this->subcommandManager->loadSubcommands();
		// The aliases were removed from all permission sets above, as well
		$this->commandAlias->loadAliases();
	}

	/** The error that there is no profile $name */
	private static function noSuchProfile(string $name): Content {
		return B::formatError('Profile <strong>{name}</strong> does not exist.', name: $name);
	}

	/** The text of a profile: a section for every "# heading", one line per command */
	private function renderProfile(string $profile): Content {
		/** @var list<?string> */
		$titles = [null];

		/** @var list<list<string>> */
		$lines = [[]];
		foreach (explode("\n", $profile) as $line) {
			if (count($matches = Safe::pregMatch('/^# (.+)$/', $line))) {
				$titles []= $matches[1];
				$lines []= [];
			} elseif (trim($line) !== '') {
				$lines[count($lines)-1] []= $line;
			}
		}
		$blocks = [];
		foreach ($titles as $i => $title) {
			if (count($lines[$i]) === 0) {
				continue;
			}
			$text = B::join($lines[$i], separator: B::br());
			$blocks []= isset($title) ? B::section($title)->add($text) : B::p($text);
		}
		return B::document(...$blocks);
	}
}
