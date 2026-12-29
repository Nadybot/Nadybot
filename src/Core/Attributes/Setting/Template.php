<?php declare(strict_types=1);

namespace Nadybot\Core\Attributes\Setting;

use AO\Markup\{Build as B, InlineContent};
use Attribute;
use Nadybot\Core\{
	Attributes\DefineSetting,
	Markup,
	Modules\ALTS\NickController,
	Registry,
	SettingHandlers\ColorSettingHandler,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
	Types\TemplateFormat,
};
use Nadybot\Modules\ONLINE_MODULE\OnlineController;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Template extends DefineSetting {
	/**
	 * {@inheritDoc}
	 *
	 * @param null|int|float|string|bool|list<mixed>             $defaultValue
	 * @param array<string|int,int|string>                       $options           An optional list of values that the setting can be, semi-colon delimited.
	 *                                                                              Alternatively, use an associative array [label => value], where label is optional.
	 * @param ?array<string,null|string|int|float|InlineContent> $exampleValues     Example values of the placeholders, to show
	 *                                                                              how the template looks. Attributes cannot hold
	 *                                                                              content, so for an AoXml template a string here
	 *                                                                              is AoXml (unlike the placeholders at runtime,
	 *                                                                              where a string is text)
	 * @param TemplateFormat                                     $format            The markup the template is written in
	 * @param array<int,int|float|string|bool|list<mixed>>       $dimensionDefaults Defaults that differ on some servers, by dimension
	 */
	public function __construct(
		string $type='template',
		?string $name=null,
		null|int|float|string|bool|array $defaultValue=null,
		SettingMode $mode=SettingMode::Edit,
		array $options=[],
		AccessLevel $accessLevel=AccessLevel::Mod,
		?string $help=null,
		?bool $confidential=false,
		public ?array $exampleValues=null,
		public TemplateFormat $format=TemplateFormat::AoXml,
		array $dimensionDefaults=[],
	) {
		parent::__construct(
			type: $type,
			name: $name,
			defaultValue: $defaultValue,
			mode: $mode,
			options: $options,
			accessLevel: $accessLevel,
			help: $help,
			confidential: $confidential,
			dimensionDefaults: $dimensionDefaults,
		);
		$this->type = 'template';
		if (isset($this->exampleValues)) {
			return;
		}
		$this->exampleValues = [
			'name' => 'Nady',
			'c-name' => B::strong('Nady'),
			'first-name' => '',
			'last-name' => '',
			'level' => 220,
			'c-level' => B::strong(220),
			'ai-level' => 30,
			'c-ai-level' => B::green(30),
			'prof' => 'Bureaucrat',
			'c-prof' => B::strong('Bureaucrat'),
			'profession' => 'Bureaucrat',
			'c-profession' => B::strong('Bureaucrat'),
			'org' => 'Team Rainbow',
			'c-org' => B::style('clan', 'Team Rainbow'),
			'org-rank' => 'Advisor',
			'breed' => 'Nano',
			'faction' => 'Clan',
			'c-faction' => B::style('clan', 'Clan'),
			'gender' => 'Female',
			'channel-name' => 'the private channel',
			'whois' => B::format(
				'<strong>"Nady"</strong> (<strong>220</strong>/<green>30</green>, Female Nano <strong>Bureaucrat</strong>, '.
				'<clan>Clan</clan>, Veteran of <clan>Team Rainbow</clan>)'
			),
			'short-prof' => 'Crat',
			'c-short-prof' => B::strong('Crat'),
			'main' => 'Nadyita',
			'c-main' => B::strong('Nadyita'),
			'nick' => null,
			'c-nick' => null,
			'alt-of' => B::format('Alt of <strong>Nadyita</strong>'),
			'alt-list' => B::window("Nadyita's Alts (18)")->add('The list of alts')->link(),
			'logon-msg' => 'My logon-message',
			'logoff-msg' => 'My logoff-message',
			'access-level' => 'admin',
			'admin-level' => 'Administrator',
			'c-admin-level' => B::red('Administrator'),
		];

		$settingManager = Registry::getInstance(SettingManager::class);
		if ($settingManager->getBool('guild_channel_status') === false) {
			$this->exampleValues['channel-name'] = B::myname();
		}

		$nickController = Registry::getInstance(NickController::class);
		$markup = Registry::getInstance(Markup::class);

		$this->exampleValues['nick'] = 'Nickname';
		$this->exampleValues['c-nick'] = $markup->renderTemplate(
			$nickController->nickFormat,
			TemplateFormat::AoXml,
			[
				'nick' => $this->exampleValues['nick'],
				'main' => $this->exampleValues['main'],
			]
		);

		$alName = ucfirst(AccessLevel::Admin->displayName());
		$this->exampleValues['admin-level'] = $alName;

		$onlineController = Registry::getInstance(OnlineController::class);
		$this->exampleValues['c-admin-level'] = B::color(ColorSettingHandler::hexOf($onlineController->rankColorAdmin) ?? '#FF0000', $alName);
	}
}
