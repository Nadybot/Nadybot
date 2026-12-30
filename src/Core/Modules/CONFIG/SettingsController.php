<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Export\PlainExporter;
use Exception;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	DB,
	DBSchema\Setting,
	Exceptions\UserException,
	HelpManager,
	Markup,
	ModuleInstance,
	SettingHandlers\SettingHandler,
	SettingHandlers\TemplateSettingHandler,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
	Types\Status,
};
use Nadybot\Core\CommandText;
use Nadybot\Core\ParamClass\PCommandLine;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'settings',
		accessLevel: AccessLevel::Mod,
		description: 'Change settings on the bot',
		defaultStatus: Status::Enabled
	)
]
class SettingsController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private HelpManager $helpManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$this->settingManager->upload();
	}

	/**
	 * Get a list of all the settings of the bot
	 *
	 * Note: When a setting is editable, it will include a 'Modify' link next to the setting name.
	 */
	#[NCA\HandlesCommand('settings')]
	public function settingsCommand(CmdContext $context): void {
		$window = B::window('Bot Settings')->add(B::p(
			'Changing any of these settings will take effect immediately. '.
			'Please note that some of these settings are read-only and cannot be changed.'
		));

		$data = $this->db->table(Setting::getTable())
			->orderBy('module')
			->asObj(Setting::class);

		/** @var array<string,\AO\Markup\Builder\ListBuilder> */
		$modules = [];
		foreach ($data as $row) {
			$module = $row->module ?? '';
			$list = $modules[$module] ??= B::ul();
			$item = B::text($this->multiline($row->description ?? 'No description given'));
			if ($row->mode === SettingMode::Edit) {
				$item = B::format('{description} ({modify})', description: $item, modify: B::cmd("settings change {$row->name}", 'Modify'));
			}

			$settingHandler = $this->settingManager->getSettingHandler($row);
			if ($settingHandler instanceof SettingHandler) {
				$item = B::format('{item}: {value}', item: $item, value: $this->visibleValue($settingHandler, $context));
			}
			$list->addItem($item);
		}
		foreach ($modules as $module => $list) {
			$window->add(B::pagebreak(), B::section(str_replace('_', ' ', $module))->add($list));
		}

		$context->reply($window->asDocument());
	}

	/** See info about a setting and its allowed values */
	#[NCA\HandlesCommand('settings')]
	public function changeCommand(
		CmdContext $context,
		#[Str('change')] string $action,
		#[WordStr] string $setting,
	): void {
		$settingName = strtolower($setting);

		$row = $this->db->table(Setting::getTable())
			->where('name', $settingName)
			->firstObj(Setting::class);
		if ($row === null) {
			$context->reply(B::formatError('Could not find setting <kbd>{name}</kbd>.', name: $settingName));
			return;
		}
		$settingHandler = $this->settingManager->getSettingHandler($row);
		if (!isset($settingHandler)) {
			$context->reply(B::formatError('There is no setting handler for <strong>{type}</strong> defined.', type: $row->type));
			return;
		}
		$info = B::dl()
			->addField('Name', $row->name)
			->addField('Module', $row->module ?? '')
			->addField('Description', $this->multiline($row->description ?? ''))
			->addField('Current Value', $this->visibleValue($settingHandler, $context));
		if ($settingHandler instanceof TemplateSettingHandler) {
			$info->addField('Raw value', $settingHandler->getData()->value ?? '<empty>');
		}
		try {
			$options = $settingHandler->getOptions();
		} catch (UserException $e) {
			$options = B::section('Predefined Options', $this->markup->error($e->markup));
		}
		$window = B::window("Settings Info for {$settingName}")->add(
			B::section('Basic Info')->add($info),
			$settingHandler->getDescription(),
			$options,
		);

		// show help topic if there is one
		$help = $this->helpManager->findDocument($settingName, $context->char->name);
		if ($help !== null) {
			$window->add(B::section("Help ({$settingName})", $help));
		}

		$context->reply($window->asDocument());
	}

	/** Set &lt;setting&gt; to &lt;new value&gt; and save it */
	#[NCA\HandlesCommand('settings')]
	public function saveCommand(
		CmdContext $context,
		#[Str('save')] string $action,
		#[WordStr] string $setting,
		PCommandLine $newValue
	): void {
		$name = strtolower($setting);

		$setting = $this->db->table(Setting::getTable())
			->where('name', $name)
			->firstObj(Setting::class);
		if ($setting === null) {
			$context->reply(B::formatError('Could not find setting <kbd>{name}</kbd>.', name: $name));
			return;
		}
		if ($setting->mode === SettingMode::NoEdit) {
			$context->reply(B::formatError('Setting <strong>{name}</strong> is read-only and cannot be changed.', name: $name));
			return;
		}
		if (!$this->accessManager->checkAccess($context->char->name, $setting->access_level??AccessLevel::Superadmin)) {
			$context->reply(B::error("You don't have the necessary rights to change this setting."));
			return;
		}
		$settingHandler = $this->settingManager->getSettingHandler($setting);
		if (!isset($settingHandler)) {
			$context->reply(B::formatError('The setting <strong>{name}</strong> uses an unsupported type.', name: $setting->name));
			return;
		}
		try {
			$newValueToSave = $settingHandler->save(
				$settingHandler instanceof TemplateSettingHandler
					? CommandText::toTemplate($newValue())
					: (string)$newValue
			);
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
			return;
		} catch (Exception $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}
		if (!$this->settingManager->save($name, $newValueToSave)) {
			$context->reply(B::formatError('Setting <strong>{name}</strong> could not be saved.', name: $name));
			return;
		}
		$settingHandler->getData()->value = $newValueToSave;
		$dispValue = $settingHandler->displayValue($context->char->name);
		if ($this->plain($dispValue) !== $newValueToSave) {
			$dispValue = B::format('{shown} (<strong>{raw}</strong>)', shown: $dispValue, raw: $newValueToSave);
		}
		$context->reply(B::formatSuccess(
			'Setting <strong>{name}</strong> has been saved with new value {value}.',
			name: $name,
			value: $dispValue,
		));
	}

	/** The value of a setting, or stars if the user must not see it */
	private function visibleValue(SettingHandler $settingHandler, CmdContext $context): InlineContent {
		if (!$settingHandler->canViewValue($context)) {
			return B::strong('*********');
		}
		return $settingHandler->displayValue($context->char->name);
	}

	/** A text with line breaks */
	private function multiline(string $text): InlineContent {
		return B::join(explode("\n", $text), separator: B::br());
	}

	/** The text of some content, without formatting */
	private function plain(Content $content): string {
		return trim((new PlainExporter())->export(B::document($content), $this->markup->context()));
	}
}
