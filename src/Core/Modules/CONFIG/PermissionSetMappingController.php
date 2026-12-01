<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, Content};
use Closure;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	Collection,
	CommandManager,
	DB,
	DBSchema\CmdPermSetMapping,
	DBSchema\Setting,
	Exceptions\SQLException,
	Exceptions\UserException,
	Markup,
	ModuleInstance,
	SettingManager,
	Types\AccessLevel,
	Types\Status,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'cmdmap',
		accessLevel: AccessLevel::Superadmin,
		description: 'Manages command to permission mappings',
		defaultStatus: Status::Enabled
	)
]
class PermissionSetMappingController extends ModuleInstance {
	#[NCA\Inject]
	private CommandManager $cmdManager;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private Markup $markup;

	/** Show a list of the current permission set mapping */
	#[NCA\HandlesCommand('cmdmap')]
	#[NCA\Help\Prologue(
		"<header2>Permission set mappings<end>\n\n".
		"Permission set mappings tell the bot which permission set to use when\n".
		"receiving commands from a command source.\n".
		"They also describe which symbol a message has to start with, in order\n".
		'to be treated as a command, along with some other flags.'
	)]
	public function cmdmapListCommand(CmdContext $context): void {
		$srcs = new Collection($this->cmdManager->getSources());
		$maps = $this->cmdManager->getPermSetMappings();
		$unusedSrcs = $srcs->filter(static function (string $source) use ($maps): bool {
			foreach ($maps as $map) {
				if (fnmatch($source, $map->source, \FNM_CASEFOLD)) {
					return false;
				}
			}
			return true;
		});
		$window = B::window('Permission set mappings (' . $maps->count() . ')');
		foreach ($maps as $map) {
			$window->add($this->renderPermSetMapping($map));
		}
		if ($unusedSrcs->isNotEmpty()) {
			$unmapped = B::ul();
			foreach ($unusedSrcs as $source) {
				$unmapped->addItem($source);
			}
			$window->add(B::section('Unmapped command sources')->add(
				$unmapped,
				B::aoxml(
					"<i>To start accepting commands from an unmapped source, use</i>\n".
					"<syntax>cmdmap create <param>source</param> <param>permission map</param></syntax>\n".
					"<i>For example:</i>\n".
					'<cmd>cmdmap create {source} {set}</cmd>',
					source: $unusedSrcs->firstOrFail(),
					set: $this->cmdManager->getPermissionSets()->firstOrFail()->name,
				),
			));
		}
		$context->reply($window->asDocument());
	}

	/** Map commands from &lt;source&gt; to use the &lt;permission set&gt; */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapNewCommand(
		CmdContext $context,
		#[Str('new', 'create')] string $action,
		string $source,
		#[WordStr] string $permissionSet
	): void {
		$source = strtolower($source);
		if ($this->cmdManager->getPermSetMappings()->where('source', $source)->isNotEmpty()) {
			$context->reply(B::error(B::format('There is already a permission set map for <strong>{source}</strong>.', source: $source)));
			return;
		}
		$permissionSet = strtolower($permissionSet);
		if (!$this->cmdManager->hasPermissionSet($permissionSet)) {
			$context->reply(B::error(B::format('There is no permission set <kbd>{set}</kbd>.', set: $permissionSet)));
			return;
		}
		$srcValid = (new Collection($this->cmdManager->getSources()))
			->filter(static function (string $mask) use ($source): bool {
				return fnmatch($mask, $source, \FNM_CASEFOLD);
			})->isNotEmpty();
		if (!$srcValid) {
			$context->reply(B::error(B::format(
				'There is no source providing <kbd>{source}</kbd>. See <cmd>cmdmap list src</cmd> for a list of sources.',
				source: $source,
			)));
			return;
		}
		$map = new CmdPermSetMapping(
			source: $source,
			permission_set: $permissionSet,
			symbol: $this->settingManager->getString('symbol') ?? '!',
		);
		try {
			$this->db->insert($map);
		} catch (SQLException) {
			$context->reply(B::error('There was an error saving your mapping into the database.'));
			return;
		}
		$this->cmdManager->loadPermsetMappings();
		$configure = B::window('Configure your mapping')->add($this->renderPermSetMapping($map));
		$context->reply(B::success(B::format(
			'Mapping from {source} to {set} created. {configure}',
			source: $source,
			set: $permissionSet,
			configure: $configure->link('Configure it'),
		)));
	}

	/** Show a list of all command sources */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapListSourcesCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Str('src', 'source', 'sources')] string $subAction,
	): void {
		$sources = (new Collection($this->cmdManager->getSources()))->asort();
		$list = B::ul();
		foreach ($sources as $source) {
			$list->addItem($source);
		}
		$context->reply(
			B::window('Registered cmd sources (' . $sources->count() . ')')
				->add(B::section('Registered sources')->add($list))
				->asDocument()
		);
	}

	/** Delete a permission set mapping. This will stop executing commands from &lt;source&gt; */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapDeleteCommand(
		CmdContext $context,
		#[Remove] string $action,
		string $source,
	): void {
		$source = strtolower($source);
		try {
			if (!$this->cmdManager->deletePermissionSetMapping($source)) {
				$context->reply(B::error(B::format('There is no permission set map for <kbd>{source}</kbd>.', source: $source)));
				return;
			}
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
			return;
		}
		$map = $this->cmdManager->getPermsetMapForSource($source);
		if (isset($map)) {
			$context->reply(B::success(B::format(
				'Commands from <strong>{source}</strong> will now be handled '.
				'by the mapping for <strong>{map}</strong>, run with '.
				'permission set <strong>{set}</strong> with symbol <strong>{symbol}</strong>.',
				source: $source,
				map: $map->source,
				set: $map->permission_set,
				symbol: $map->symbol,
			)));
			return;
		}
		$context->reply(B::success(B::format(
			'Commands from <strong>{source}</strong> will no longer be accepted.',
			source: $source,
		)));
	}

	/** Change the permission set to use for a command source */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapPickPermsetCommand(
		CmdContext $context,
		#[Str('permset')] string $action,
		#[Str('pick')] string $subAction,
		string $source
	): void {
		$source = strtolower($source);

		/** @var null|CmdPermSetMapping */
		$set = $this->cmdManager->getPermSetMappings()->where('source', $source)->first();
		if (!isset($set)) {
			$context->reply($this->noMapping($source));
			return;
		}
		$choices = B::ul();
		foreach ($this->cmdManager->getPermissionSets() as $permSet) {
			$choices->addItem(B::cmd("cmdmap permset set {$source} {$permSet->name}", $permSet->name));
		}
		$context->reply(
			B::window("Choose a permission set for {$source}")
				->add(B::section('Available permission sets')->add($choices))
				->asDocument()
		);
	}

	/** Change the prefix symbol for a command source */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapPickSymbolCommand(
		CmdContext $context,
		#[Str('prefix', 'symbol')] string $action,
		#[Str('pick')] string $subAction,
		string $source
	): void {
		$source = strtolower($source);

		/** @var null|CmdPermSetMapping */
		$set = $this->cmdManager->getPermSetMappings()->where('source', $source)->first();
		if (!isset($set)) {
			$context->reply($this->noMapping($source));
			return;
		}

		$row = $this->db->table(Setting::getTable())
			->where('name', 'symbol')
			->firstObj(Setting::class);
		if ($row === null || !isset($row->options) || !strlen($row->options)) {
			$context->reply(B::error(B::format('Could not find setting <strong>symbol</strong>.')));
			return;
		}
		$choices = B::ul();
		foreach (explode(';', $row->options) as $option) {
			$choices->addItem(B::format(
				'<strong>{option}</strong> [{use}]',
				option: $option,
				use: B::cmd("cmdmap symbol set {$source} {$option}", 'use this'),
			));
		}
		$context->reply(
			B::window("Choose a symbol for {$source}")
				->add(B::section('Available symbols')->add($choices))
				->asDocument()
		);
	}

	/** Set the permission set for a command source */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapSetPermsetCommand(
		CmdContext $context,
		#[Str('permset')] string $action,
		#[Str('set')] string $subAction,
		string $source,
		#[WordStr] string $permissionSet
	): void {
		$permissionSet = strtolower($permissionSet);
		if ($this->cmdManager->getPermissionSets()->where('name', $permissionSet)->isEmpty()) {
			$context->reply(B::error(B::format("The permission set <kbd>{set}</kbd> doesn't exist.", set: $permissionSet)));
			return;
		}
		$this->changeCmdMap($context, $source, static function (CmdPermSetMapping $set) use ($permissionSet): void {
			$set->permission_set = $permissionSet;
		});
	}

	/** Set the prefix symbol for a command source */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapSetSymbolCommand(
		CmdContext $context,
		#[Str('prefix', 'symbol')] string $action,
		#[Str('set')] string $subAction,
		string $source,
		string $symbol
	): void {
		$this->changeCmdMap($context, $source, static function (CmdPermSetMapping $set) use ($symbol): void {
			$set->symbol = $symbol;
		});
	}

	/** Set if the prefix symbol is optional for a command source */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapChangeSymbolOptionalCommand(
		CmdContext $context,
		#[Str('prefixopt', 'symbolopt')] string $action,
		#[Str('set')] string $subAction,
		string $source,
		bool $optional
	): void {
		$this->changeCmdMap($context, $source, static function (CmdPermSetMapping $set) use ($optional): void {
			$set->symbol_optional = $optional;
		});
	}

	/** Set if unknown commands from &lt;source&gt; trigger error messages */
	#[NCA\HandlesCommand('cmdmap')]
	public function cmdmapChangeFeedbackCommand(
		CmdContext $context,
		#[Str('feedback')] string $action,
		#[Str('set')] string $subAction,
		string $source,
		bool $feedback
	): void {
		$this->changeCmdMap($context, $source, static function (CmdPermSetMapping $set) use ($feedback): void {
			$set->feedback = $feedback;
		});
	}

	protected function renderPermSetMapping(CmdPermSetMapping $map): Content {
		$symOptText = $map->symbol_optional ? 'no' : 'yes';
		$feedbackText = $map->feedback ? 'no' : 'yes';
		$lines = [
			B::format('[{delete}]', delete: B::cmd("cmdmap rem {$map->source}", 'delete')),
			B::format(
				'Permission set: <strong>{set}</strong> [{change}]',
				set: $map->permission_set,
				change: B::cmd("cmdmap permset pick {$map->source}", 'change'),
			),
			B::format(
				'Symbol: <strong>{symbol}</strong> [{change}]',
				symbol: strlen($map->symbol) ? $map->symbol : '<none>',
				change: B::cmd("cmdmap symbol pick {$map->source}", 'change'),
			),
			B::format(
				'Symbol optional: <strong>{value}</strong> [{change}]',
				value: $map->symbol_optional ? 'yes' : 'no',
				change: B::cmd("cmdmap symbolopt set {$map->source} {$symOptText}", $symOptText),
			),
			B::format(
				"Feedback if cmd doesn't exist: <strong>{value}</strong> [{change}]",
				value: $map->feedback ? 'yes' : 'no',
				change: B::cmd("cmdmap feedback set {$map->source} {$feedbackText}", $feedbackText),
			),
		];
		return B::section($map->source)->add(B::p(B::join($lines, separator: B::br())));
	}

	/**
	 * Change one or more attributes of a command mapping
	 *
	 * @phpstan-param Closure(CmdPermSetMapping):void $callback
	 */
	protected function changeCmdMap(CmdContext $context, string $source, Closure $callback): void {
		$source = strtolower($source);

		$set = $this->cmdManager->getPermSetMappings()->where('source', $source)->first();
		if (!isset($set)) {
			$context->reply($this->noMapping($source));
			return;
		}
		$callback($set);
		$this->db->update($set);
		$this->cmdManager->loadPermsetMappings();
		$context->reply(B::success(B::format('Setting changed for <strong>{source}</strong>.', source: $source)));
	}

	/** The error that there is no mapping for $source */
	private function noMapping(string $source): Content {
		return B::error(B::format('There is currently no permission set map for <kbd>{source}</kbd>.', source: $source));
	}
}
