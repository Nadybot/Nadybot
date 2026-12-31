<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\COLORS;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\ContainerBuilder;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Setting\Color,
	CmdContext,
	Collection,
	DB,
	DBSchema\RouteHopColor,
	Filesystem,
	Hydrator,
	MessageHub,
	ModuleInstance,
	Modules\MESSAGES\MessageHubController,
	Safe,
	SettingManager,
	Types\AccessLevel,
	Types\TemplateFormat,
};
use Nadylib\Type;

#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'theme',
		description: 'View installed color theme',
		accessLevel: AccessLevel::Member,
		alias: 'themes',
	),
	NCA\DefineCommand(
		command: 'theme change',
		description: "Change the bot's color theme",
	)
]
class ColorsController extends ModuleInstance {
	/** default guild color */
	#[Color] public string $defaultGuildColor = '#89D2E8';

	/** default private channel color */
	#[Color] public string $defaultPrivColor = '#89D2E8';

	/** default window color */
	#[Color] public string $defaultWindowColor = '#89D2E8';

	/** default tell color */
	#[Color] public string $defaultTellColor = '#89D2E8';

	/** default routed system color */
	#[Color] public string $defaultRoutedSysColor = '#89D2E8';

	/** default highlight color */
	#[Color] public string $defaultHighlightColor = '#FFFFFF';

	/** default header color */
	#[Color] public string $defaultHeaderColor = '#FFFF00';

	/** default header2 color */
	#[Color] public string $defaultHeader2Color = '#FCA712';

	/** default clan color */
	#[Color] public string $defaultClanColor = '#F79410';

	/** default omni color */
	#[Color] public string $defaultOmniColor = '#00FFFF';

	/** default neut color */
	#[Color] public string $defaultNeutColor = '#E6E1A6';

	/** default unknown color */
	#[Color] public string $defaultUnknownColor = '#FF0000';

	/** default enabled/online/join color */
	#[Color] public string $defaultEnabledColor = '#00DE42';

	/** default disabled/offline/leave color */
	#[Color] public string $defaultDisabledColor = '#FF6666';

	/** How to show error messages; {message} is the message */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'<red><emoji alt="×">✗</emoji></red> {message}',
			'<red><emoji alt="x">✖</emoji></red> {message}',
			'<red><emoji alt="×">✗</emoji> {message}</red>',
			'<red><emoji alt="x">✖</emoji> {message}</red>',
			'<red>{message}</red>',
			'{message}',
		],
		exampleValues: ['message' => 'This is an error message.'],
	)]
	public string $errorFormat = '<red><emoji alt="×">✗</emoji></red> {message}';

	/** How to show that something was changed successfully; {message} is the message */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'<green><emoji alt="√">✓</emoji></green> {message}',
			'<green><emoji alt="√">☑</emoji></green> {message}',
			'<green><emoji alt="√">✓</emoji> {message}</green>',
			'<green><emoji alt="√">☑</emoji> {message}</green>',
			'<green>{message}</green>',
			'{message}',
		],
		exampleValues: ['message' => 'This was changed successfully.'],
	)]
	public string $successFormat = '<green><emoji alt="√">✓</emoji></green> {message}';

	/** Where to search for themes - separate with colons for multiple paths */
	#[NCA\Setting\Text(options: ['./Themes'])] public string $themePath = './Themes';
	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private MessageHubController $msgHubCtrl;

	#[NCA\Inject]
	private MessageHub $msgHub;

	/** Get a list of color themes for the bot */
	#[NCA\HandlesCommand('theme')]
	public function cmdThemeList(CmdContext $context): void {
		$themes = $this->getThemeList();
		$list = B::ul();
		foreach ($themes as $theme) {
			$list->addItem($this->renderTheme($theme));
		}
		$context->reply(B::window('Themes (' . count($themes) . ')')->add($list)->asDocument());
	}

	/** Get a preview of all color themes for the bot */
	#[NCA\HandlesCommand('theme')]
	public function cmdThemePreview(
		CmdContext $context,
		#[Str('preview')] string $action,
	): void {
		$themes = $this->getThemeList();
		$window = B::window('Themes (' . count($themes) . ')');
		$first = true;
		foreach ($themes as $theme) {
			if (!$first) {
				$window->add(B::pagebreak());
			}
			$first = false;
			$window->add(B::p($this->renderTheme($theme)), $this->getThemePreview($theme));
		}
		$context->reply($window->asDocument());
	}

	/** Apply a color theme for the bot */
	#[NCA\HandlesCommand('theme change')]
	public function cmdApplyTheme(
		CmdContext $context,
		#[Str('apply')] string $action,
		#[NCA\Parameter\FilenameStr] string $themeName
	): void {
		$paths = explode(':', $this->themePath);

		/** @var Collection<int,string> */
		$files = new Collection();
		foreach ($paths as $path) {
			$fileList = $this->fs->listFiles(__DIR__ . '/' . $path);
			foreach ($fileList as $fileName) {
				if (!str_ends_with($fileName, '.json')) {
					continue;
				}
				$files->push(__DIR__ . "/{$path}/{$fileName}");
			}
		}
		$files = $files->filter(static fn (string $path): bool => basename($path, '.json') === $themeName);
		try {
			$theme = $this->loadTheme($files->firstOrFail());
			if (!isset($theme)) {
				throw new Exception('Theme not found.');
			}
		} catch (Exception $e) {
			$context->reply(B::formatError('No theme <kbd>{theme}</kbd> found.', theme: $themeName));
			return;
		}
		$this->applyTheme($theme);
		$context->reply(B::formatSuccess('Theme changed to <strong>{theme}</strong>.', theme: $themeName));
	}

	/** @return Collection<int,Theme> */
	public function getThemeList(): Collection {
		$paths = explode(':', $this->themePath);

		/** @var Collection<int,Theme> */
		$themes = new Collection();
		foreach ($paths as $path) {
			$fileList = $this->fs->listFiles(__DIR__ . '/' . $path);
			foreach ($fileList as $fileName) {
				if (!str_ends_with($fileName, '.json')) {
					continue;
				}
				$theme = $this->loadTheme(__DIR__ . "/{$path}/{$fileName}");
				if (isset($theme)) {
					$themes->push($theme);
				}
			}
		}

		/** @var Collection<int,Theme> $themes */
		$themes = $themes->sortBy('name')->values();
		return $themes;
	}

	/** Load a theme from a file and return the parsed theme or null */
	public function loadTheme(string $filename): ?Theme {
		try {
			$json = $this->fs->read($filename);
			$data = Safe::jsonDecode($json, Type\dict(Type\string(), Type\mixed()));
		} catch (Exception) {
			return null;
		}

		$data['name'] = basename($filename, '.json');
		return Hydrator::hydrate(Theme::class, $data);
	}

	/** Activate all colors of the given theme */
	public function applyTheme(Theme $theme): void {
		foreach ($theme->getColors() as $attr => $value) {
			if (!isset($value)) {
				continue;
			}
			$setting = "default_{$attr}";
			if (Safe::pregMatches('/^#([0-9a-f]{6})$/i', $value)) {
				$value = strtoupper($value);
				$value = "<font color='{$value}'>";
			}
			$this->settingManager->save($setting, $value);
		}
		$sysColor = $theme->routed_sys_color ?? null;
		if (isset($sysColor) && Safe::pregMatches('/^#([0-9a-f]{6})$/i', $sysColor)) {
			$this->setRoutedSysColor(substr(strtoupper($sysColor), 1));
		}
	}

	/** Get a rendered preview of a theme */
	/**
	 * A theme as one line: the link to apply it, its name and its description
	 *
	 * The link of the active theme is invisible, but keeps its width.
	 */
	private function renderTheme(Theme $theme): InlineContent {
		$active = $this->isThemeActive($theme);
		return B::format(
			'{apply} <strong>{name}</strong>: {description}',
			apply: $active
				? B::cmd("theme apply {$theme->name}", '[apply]', unavailable: true)
				: B::text('[', B::cmd("theme apply {$theme->name}", 'apply'), ']'),
			name: $theme->name,
			description: $theme->description,
		);
	}

	/** A small sample window in the colours of the theme, set off as a quote */
	private function getThemePreview(Theme $theme): ContainerBuilder {
		$window = $theme->window_color ?? '#FFFFFF';
		$highlight = static fn (string $text): InlineContent => isset($theme->highlight_color)
			? B::color($theme->highlight_color, $text)
			: B::strong($text);
		return B::quote(
			B::p(B::color($theme->header_color ?? $window, 'Page header')),
			B::p(B::color($theme->header2_color ?? $window, 'Section')),
			B::indent(B::p(B::color(
				$window,
				'Some text explaining ',
				$highlight('things'),
				' regarding lorem ipsum',
				B::br(),
				"or something else. It's ",
				$highlight('really'),
				' important.',
			))),
		);
	}

	private function setRoutedSysColor(string $color): bool {
		$colorDef = $this->msgHubCtrl->getHopColor('system', null, null);
		$update = isset($colorDef);
		if (!isset($colorDef)) {
			$colorDef = new RouteHopColor(hop: 'system');
		}
		$colorDef->text_color = $color;
		try {
			if ($update) {
				$success = $this->db->update($colorDef) > 0;
			} else {
				$success = $this->db->insert($colorDef) > 0;
			}
			$this->msgHub->loadTagColor();
		} catch (Exception) {
			$success = false;
		}
		return $success;
	}

	/** Check if the given theme is the same that's currently in use */
	private function isThemeActive(Theme $theme): bool {
		foreach ($theme->getColors() as $attr => $value) {
			if (!isset($value)) {
				continue;
			}
			if (Safe::pregMatches('/^#([0-9a-f]{6})$/i', $value)) {
				$value = "<font color='{$value}'>";
			}
			$currValue = $this->settingManager->getString("default_{$attr}");
			if ($currValue !== $value) {
				return false;
			}
		}
		return true;
	}
}
