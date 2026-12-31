<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PREFERENCES;

use function Safe\preg_match;
use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Utils;
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	DB,
	ModuleInstance,
	Modules\ALTS\AltAddEvent,
	Modules\ALTS\AltNewMainEvent,
	Modules\ALTS\AltValidateEvent,
	Modules\ALTS\AltsController,
	SettingManager,
	Types\AccessLevel,
};
use Nadybot\Core\DBSchema\Preferences as DBSchemaPreferences;
use Nadybot\Modules\WEBSERVER_MODULE\{
	ApiResponse,
	WebserverController,
};
use Psr\Log\LoggerInterface;

/**
 * Values that each character or player stores for themselves
 *
 * A registered preference that is not per character belongs to the player:
 * it is stored for their main and shared by all their alts. A preference
 * that is not registered is per character.
 *
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations
]
class Preferences extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private SettingManager $settingManager;

	/** @var array<string,PreferenceDefinition> */
	private array $definitions = [];

	/**
	 * Register a preference
	 *
	 * Registering the same preference twice is allowed if both definitions are the same.
	 *
	 * @throws InvalidArgumentException if the name is not kebab-case, or the
	 *                                  preference is already registered differently
	 */
	public function register(PreferenceDefinition $definition): void {
		if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $definition->name) !== 1) {
			throw new InvalidArgumentException(
				"The name of the preference '{$definition->name}' is not kebab-case."
			);
		}
		$known = $this->definitions[$definition->name] ?? null;
		if (isset($known) && !$known->equals($definition)) {
			throw new InvalidArgumentException(
				"The preference '{$definition->name}' is already registered differently."
			);
		}
		$this->definitions[$definition->name] = $definition;
	}

	/** The definition of a registered preference, or null if it is not registered */
	public function definition(string $name): ?PreferenceDefinition {
		$name = strtolower($name);
		return $this->definitions[$name] ?? null;
	}

	/**
	 * The value of a preference: the one stored for the character or player,
	 * else the value of its setting, else null
	 */
	public function get(string $sender, string $name): ?string {
		$name = strtolower($name);
		$value = $this->getStored($sender, $name);
		if (isset($value)) {
			return $value;
		}
		$setting = $this->definition($name)?->setting;
		return isset($setting) ? $this->settingManager->getString($setting) : null;
	}

	/** The value stored for the character or player, without the bot's default */
	public function getStored(string $sender, string $name): ?string {
		$name = strtolower($name);
		return $this->db->table(DBSchemaPreferences::getTable())
			->where('sender', $this->owner($sender, $name))
			->where('name', $name)
			->select('value')
			->pluckStrings('value')
			->first();
	}

	public function save(string $sender, string $name, string $value): void {
		$name = strtolower($name);
		$this->db->upsert(new DBSchemaPreferences(
			sender: $this->owner($sender, $name),
			name: $name,
			value: $value
		));
	}

	public function delete(string $sender, string $name): bool {
		$name = strtolower($name);
		return $this->db->table(DBSchemaPreferences::getTable())
			->where('sender', $this->owner($sender, $name))
			->where('name', $name)
			->delete() !== 0;
	}

	/**
	 * Move the values of the player's preferences from $from to $to
	 *
	 * A value is only moved if $to has no value of that preference;
	 * the value of $from is deleted in every case.
	 */
	public function moveToMain(string $from, string $to): void {
		$from = Utils::normalizeCharacter($from);
		$to = Utils::normalizeCharacter($to);
		if ($from === $to) {
			return;
		}
		$names = array_keys(array_filter(
			$this->definitions,
			static fn (PreferenceDefinition $definition): bool => !$definition->perCharacter
		));
		if ($names === []) {
			return;
		}
		$table = DBSchemaPreferences::getTable();
		$present = $this->db->table($table)
			->where('sender', $to)
			->whereIn('name', $names)
			->pluckStrings('name')
			->toArray();
		$moving = $this->db->table($table)
			->where('sender', $from)
			->whereIn('name', $names)
			->pluckStrings('name')
			->toArray();
		foreach ($moving as $name) {
			$query = $this->db->table($table)->where('sender', $from)->where('name', $name);
			if (in_array($name, $present, true)) {
				$query->delete();
				continue;
			}
			$query->update(['sender' => $to]);
			$this->logger->notice('Moved the preference {name} from {from} to {to}.', [
				'name' => $name,
				'from' => $from,
				'to' => $to,
			]);
		}
	}

	/** Move the player's preferences of a new alt to its main */
	#[NCA\HandlesEvent]
	public function moveOnAltAdd(AltAddEvent $event): void {
		if ($event->validated === true) {
			$this->moveToMain($event->alt, $event->main);
		}
	}

	/** Move the player's preferences of an alt to its main once it is validated */
	#[NCA\HandlesEvent]
	public function moveOnAltValidate(AltValidateEvent $event): void {
		$this->moveToMain($event->alt, $event->main);
	}

	/** Move the player's preferences of the old main to the new main */
	#[NCA\HandlesEvent]
	public function moveOnNewMain(AltNewMainEvent $event): void {
		$this->moveToMain($event->alt, $event->main);
	}

	/**
	 * Get the value of a setting
	 *
	 * @param string $key The name of the setting
	 */
	#[
		Http\Api('/setting/%s'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'string', desc: 'The stored value'),
		Http\ApiResult(code: 204, desc: 'No value stored')
	]
	public function apiSettingGetEndpoint(Request $request, string $key): Response {
		$user = (string)($request->getAttribute(WebserverController::USER) ?? '_');
		$result = $this->getStored($user, $key);
		if ($result === null) {
			return new Response(status: HttpStatus::NO_CONTENT);
		}
		return ApiResponse::create($result);
	}

	/**
	 * Create a new setting
	 *
	 * @param string $key The name of the setting
	 */
	#[
		Http\Api('/setting/%s'),
		Http\POST,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 201, desc: 'The new setting was stored successfully'),
		Http\ApiResult(code: 409, desc: 'There is already a setting stored'),
		Http\ApiResult(code: 415, desc: 'You tried to pass more than just a simple string'),
		Http\RequestBody(class: 'string', desc: 'The data you want to store', required: true)
	]
	public function apiSettingPostEndpoint(Request $request, string $key): Response {
		$user = (string)($request->getAttribute(WebserverController::USER) ?? '_');
		$result = $this->getStored($user, $key);
		if ($result !== null) {
			return new Response(
				status: HttpStatus::CONFLICT,
				headers: ['Content-type' => 'text/plain'],
				body: 'The given setting already exists'
			);
		}
		$body = $request->getAttribute(WebserverController::BODY);
		if (!is_string($body)) {
			return new Response(
				status: HttpStatus::UNSUPPORTED_MEDIA_TYPE,
				headers: ['Content-type' => 'text/plain'],
				body: 'Only plain strings supported'
			);
		}
		$this->save($user, $key, $body);
		return new Response(status: HttpStatus::CREATED);
	}

	/**
	 * Store a setting
	 *
	 * @param string $key The name of the setting
	 */
	#[
		Http\Api('/setting/%s'),
		Http\PUT,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 204, desc: 'The new setting was stored successfully'),
		Http\ApiResult(code: 415, desc: 'You tried to pass more than just a simple string'),
		Http\RequestBody(class: 'string', desc: 'The data you want to store', required: true)
	]
	public function apiSettingPutEndpoint(Request $request, string $key): Response {
		$body = $request->getAttribute(WebserverController::BODY);
		if (!is_string($body)) {
			return new Response(
				status: HttpStatus::UNSUPPORTED_MEDIA_TYPE,
				headers: ['Content-type' => 'text/plain'],
				body: 'Only plain strings supported'
			);
		}
		$user = (string)($request->getAttribute(WebserverController::USER) ?? '_');
		$this->save($user, $key, $body);
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Delete a setting
	 *
	 * @param string $key The name of the setting
	 */
	#[
		Http\Api('/setting/%s'),
		Http\DELETE,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 204, desc: 'The new setting was deleted successfully'),
		Http\ApiResult(code: 409, desc: 'No setting found for that key')
	]
	public function apiSettingDeleteEndpoint(Request $request, string $key): Response {
		$user = (string)($request->getAttribute(WebserverController::USER) ?? '_');
		$result = $this->delete($user, $key);
		if (!$result) {
			return new Response(
				status: HttpStatus::CONFLICT,
				headers: ['Content-type' => 'text/plain'],
				body: "The given setting doesn't exist"
			);
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/** Who a value is stored for: the character, or the main of the player */
	private function owner(string $sender, string $name): string {
		$sender = Utils::normalizeCharacter($sender);
		$definition = $this->definition($name);
		if (!isset($definition) || $definition->perCharacter) {
			return $sender;
		}
		return $this->altsController->getMainOf($sender);
	}
}
