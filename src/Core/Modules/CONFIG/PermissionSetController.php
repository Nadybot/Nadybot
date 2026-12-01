<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, Content};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	Collection,
	CommandManager,
	DBSchema\ExtCmdPermissionSet,
	Exceptions\UserException,
	Markup,
	ModuleInstance,
	Types\AccessLevel,
	Types\Status,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'permset',
		accessLevel: AccessLevel::Superadmin,
		description: 'Manages permission sets',
		defaultStatus: Status::Enabled
	),
]
class PermissionSetController extends ModuleInstance {
	#[NCA\Inject]
	private CommandManager $cmdManager;

	#[NCA\Inject]
	private Markup $markup;

	/** Create a new permission &lt;name&gt; set with default permissions */
	#[NCA\HandlesCommand('permset')]
	#[NCA\Help\Prologue(
		"<header2>Permission sets<end>\n\n".
		"Permission sets describe which commands should be enabled or disabled,\n".
		"but also which access level is required to execute each command.\n".
		"Since you might want to have different permissions for commands via tells\n".
		"and the guild channel, or you want to disable certain commands in the\n".
		"private channel, you might want to use more than just one permission set.\n\n".
		"By default there are 3 pre-defined permission sets: msg, priv and guild.\n".
		"Each permission set has a name and a letter. The letter is used to show\n".
		"if a command is enabled/disable for a permission set in the <symbol>config\n".
		"command.\n"
	)]
	public function permsetNewCommand(
		CmdContext $context,
		#[Str('new', 'create')] string $action,
		#[WordStr] string $name,
		?string $letter
	): void {
		try {
			$this->cmdManager->createPermissionSet($name, $letter ?? substr($name, 0, 1));
		} catch (Exception $e) {
			$context->reply($this->failure($e));
			return;
		}
		$context->reply(B::success(B::format('Permission set <strong>{name}</strong> successfully created.', name: $name)));
	}

	/** Create a new permission set based on another permission set */
	#[NCA\HandlesCommand('permset')]
	public function permsetCloneCommand(
		CmdContext $context,
		#[Str('clone')] string $action,
		#[WordStr] string $toClone,
		#[Str('into')] ?string $into,
		#[WordStr] string $name,
		string $letter
	): void {
		try {
			$this->cmdManager->clonePermissionSet($toClone, $name, $letter);
		} catch (Exception $e) {
			$context->reply($this->failure($e));
			return;
		}
		$context->reply(B::success(B::format('Permission set <strong>{name}</strong> successfully created.', name: $name)));
	}

	/** Delete a permission set that is not used */
	#[NCA\HandlesCommand('permset')]
	public function permsetRemoveCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[WordStr] string $name,
	): void {
		try {
			$this->cmdManager->deletePermissionSet($name);
		} catch (Exception $e) {
			$context->reply($this->failure($e));
			return;
		}
		$context->reply(B::success(B::format('Permission set <strong>{name}</strong> successfully deleted.', name: $name)));
	}

	/** Change the name of a permission set */
	#[NCA\HandlesCommand('permset')]
	public function permsetRenameCommand(
		CmdContext $context,
		#[Str('rename')] string $action,
		#[WordStr] string $oldName,
		#[Str('to')] ?string $to,
		#[WordStr] string $newName
	): void {
		$old = $this->cmdManager->getPermissionSet($oldName);
		if (!isset($old)) {
			$context->reply(B::error(B::format("The permission set <kbd>{name}</kbd> doesn't exist.", name: $oldName)));
			return;
		}
		$old->name = $newName;
		try {
			$this->cmdManager->changePermissionSet($oldName, $old);
		} catch (Exception $e) {
			$context->reply($this->failure($e));
			return;
		}
		$context->reply(B::success(B::format(
			'Permission set <strong>{old}</strong> successfully renamed to <strong>{new}</strong>.',
			old: $oldName,
			new: $newName,
		)));
	}

	/** Change the letter of a permission set */
	#[NCA\HandlesCommand('permset')]
	public function permsetChangeLetterCommand(
		CmdContext $context,
		#[Str('letter')] string $action,
		#[WordStr] string $name,
		#[WordStr] string $newLetter
	): void {
		$old = $this->cmdManager->getPermissionSet($name);
		if (!isset($old)) {
			$context->reply(B::error(B::format("The permission set <kbd>{name}</kbd> doesn't exist.", name: $name)));
			return;
		}
		$oldLetter = $old->letter;
		$old->letter = strtoupper($newLetter);
		try {
			$this->cmdManager->changePermissionSet($name, $old);
		} catch (Exception $e) {
			$context->reply($this->failure($e));
			return;
		}
		$context->reply(B::success(B::format(
			'Changed the letter of Permission set <strong>{name}</strong> from <strong>{old}</strong> to <strong>{new}</strong>.',
			name: $name,
			old: $oldLetter,
			new: $old->letter,
		)));
	}

	/** Show a list of all permission sets */
	#[NCA\HandlesCommand('permset')]
	public function permsetListCommand(CmdContext $context): void {
		$sets = $this->cmdManager->getExtPermissionSets();
		$window = B::window('Permission sets (' . $sets->count() . ')');
		foreach ($sets as $set) {
			$window->add($this->renderPermissionSet($set));
		}
		$context->reply($window->asDocument());
	}

	protected function renderPermissionSet(ExtCmdPermissionSet $set): Content {
		$channelNames = '<none>';
		if (count($set->mappings) > 0) {
			$channelNames = (new Collection($set->mappings))->pluckStrings('source')->join(', ', ' and ');
		}
		$fields = B::dl()
			->addField('Letter', $set->letter)
			->addField('Channels', $channelNames);
		$section = B::section($set->name)->add($fields);
		if (!count($set->mappings)) {
			$section->add(B::format('Actions: [{delete}]', delete: B::cmd("permset rem {$set->name}", 'delete')));
		}
		return $section;
	}

	/** The error message of $e, to reply with */
	private function failure(Exception $e): Content {
		return ($e instanceof UserException)
			? $this->markup->error($e->markup)
			: B::error($e->getMessage());
	}
}
