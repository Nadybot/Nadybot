<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Build as B;
use DateTimeZone;
use ErrorException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	Filesystem,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'timezone',
		accessLevel: AccessLevel::Superadmin,
		description: 'Set the timezone',
		alias: 'timezones'
	)
]
class TimezoneController extends ModuleInstance {
	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Filesystem $fs;

	/** Get a list of all time zone areas */
	#[NCA\HandlesCommand('timezone')]
	public function timezoneCommand(CmdContext $context): void {
		$timezoneAreas = $this->getTimezoneAreas();

		$list = B::ul();
		foreach (array_keys($timezoneAreas) as $area) {
			$list->add(B::li(B::cmd("timezone {$area}", $area)));
		}
		$context->reply(
			B::window('Timezone Areas')
				->add(B::section('Available timezones areas', $list))
				->asDocument()
		);
	}

	/** See a list of time zones for an area */
	#[NCA\HandlesCommand('timezone')]
	public function timezoneAreaCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $area
	): void {
		$timezoneAreas = $this->getTimezoneAreas();
		$code = $timezoneAreas[$area] ?? null;
		if (!isset($code) || $code === 0) {
			$context->reply(B::formatError('<kbd>{area}</kbd> is not a valid area.', area: $area));
			return;
		}

		/** @var list<string> */
		$timezones = DateTimeZone::listIdentifiers($code);
		$count = count($timezones);

		$list = B::ul();
		foreach ($timezones as $timezone) {
			$list->add(B::li(B::cmd("timezone set {$timezone}", $timezone)));
		}
		$context->reply(
			B::window("Timezones for {$area} ({$count})")
				->add(B::section("Timezones in {$area}", $list))
				->asDocument()
		);
	}

	/**
	 * Set the time zone for the bot
	 *
	 * This setting <u>permanently affects the entire bot</u>.
	 * All dates and timestamps will from then on be displayed in the given time zone.
	 */
	#[NCA\HandlesCommand('timezone')]
	public function timezoneSetCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('set')] string $action,
		#[NCA\Parameter\WordStr] string $timezone
	): void {
		try {
			Safe::exceptionWrapper(date_default_timezone_set(...), $timezone);
		} catch (ErrorException) {
			$context->reply(B::formatError('<kbd>{timezone}</kbd> is not a valid timezone.', timezone: $timezone));
			return;
		}
		$this->config->general->timezone = $timezone;
		$this->config->save($this->fs);
		$context->reply(B::formatSuccess('Timezone has been set to <strong>{timezone}</strong>.', timezone: $timezone));
	}

	/** @return array<string,int> */
	public function getTimezoneAreas(): array {
		return [
			'Africa'     => DateTimeZone::AFRICA,
			'America'    => DateTimeZone::AMERICA,
			'Antarctica' => DateTimeZone::ANTARCTICA,
			'Arctic'     => DateTimeZone::ARCTIC,
			'Asia'       => DateTimeZone::ASIA,
			'Atlantic'   => DateTimeZone::ATLANTIC,
			'Australia'  => DateTimeZone::AUSTRALIA,
			'Europe'     => DateTimeZone::EUROPE,
			'Indian'     => DateTimeZone::INDIAN,
			'Pacific'    => DateTimeZone::PACIFIC,
			'UTC'        => DateTimeZone::UTC,
		];
	}
}
