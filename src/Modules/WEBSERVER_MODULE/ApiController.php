<?php declare(strict_types=1);

namespace Nadybot\Modules\WEBSERVER_MODULE;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Markup\Build as B;
use Closure;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Http,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	CommandHandler,
	CommandManager,
	CommandText,
	DB,
	ModuleInstance,
	Modules\SYSTEM\SystemController,
	Nadybot,
	Registry,
	Safe,
	SubcommandManager,
	Types\AccessLevel,
};
use Nadybot\Modules\WEBSOCKET_MODULE\WebsocketController;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use Revolt\EventLoop;
use Throwable;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'apiauth',
		accessLevel: AccessLevel::Mod,
		description: 'Create public/private key pairs for auth against the API',
	),
]
class ApiController extends ModuleInstance {
	/** Enable REST API */
	#[NCA\Setting\Boolean]
	public bool $api = true;

	/** @var array<string,array<string,ApiHandler>> */
	protected array $routes = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private WebserverController $webserverController;

	#[NCA\Inject]
	private SystemController $systemController;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private WebsocketController $websocketController;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandManager->registerSource('api');

		$this->scanApiAttributes();
	}

	/** See a list of all currently issued tokens */
	#[NCA\HandlesCommand('apiauth')]
	public function apiauthListCommand(
		CmdContext $context,
		#[Str('list')] ?string $action
	): void {
		$keys = $this->db->table(ApiKey::getTable())
			->orderBy('created')
			->asObj(ApiKey::class);
		if ($keys->isEmpty()) {
			$context->reply(B::text('There are currently no active API tokens'));
			return;
		}

		$window = B::window("All active API tokens ({$keys->count()})");
		foreach ($keys->groupByString('character') as $character => $charKeys) {
			$list = B::ul();
			foreach ($charKeys as $key) {
				$list->addItem(B::format(
					'<strong>{token}</strong> - sequence {sequence} [{reset}], created {created} [{remove}]',
					token: $key->token,
					sequence: $key->last_sequence_nr,
					reset: B::cmd("apiauth reset {$key->token}", 'reset'),
					created: B::datetime($key->created),
					remove: B::cmd("apiauth rem {$key->token}", 'remove'),
				));
			}
			$window->add(B::pagebreak(), B::section($character, $list));
		}
		$context->reply($window->asDocument());
	}

	/** Create a new token for yourself */
	#[NCA\HandlesCommand('apiauth')]
	#[NCA\Help\Epilogue(
		'The <url href="https://github.com/Nadybot/Nadybot/wiki/REST-API#signed-requests">full API documentation</url> '.
		'in on the Nadybot WIKI.'
	)]
	public function apiauthCreateCommand(
		CmdContext $context,
		#[Str('create', 'new')] string $action
	): void {
		// @phpstan-ignore-next-line
		$key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		if ($key === false) {
			$context->reply(B::error("Your PHP installation doesn't support the required cryptographic algorithms."));
			return;
		}

		/** @var array{bits:int,key:string,type:int}|false */
		$keyDetails = openssl_pkey_get_details($key);
		if ($keyDetails === false) {
			$context->reply(B::error('There was an error creating the public/private key pair'));
			return;
		}
		$pubKeyPem = $keyDetails['key'];
		$privKeyPem = '';
		// @phpstan-ignore-next-line
		if (openssl_pkey_export($key, $privKeyPem) === false) {
			$context->reply(B::error(
				'There was an error extracting the private key from the generated '.
				'public/private key pair'
			));
			return;
		}
		$apiKey = new ApiKey(
			pubkey: $pubKeyPem,
			character: $context->char->name,
			token: '',
		);
		do {
			$success = false;
			$apiKey->token = bin2hex(random_bytes(4));
			try {
				$success = $this->db->insert($apiKey) >= 1;
			} catch (Throwable $e) {
				// Ignore and retry
			}
		} while (!$success);

		$window = B::window('Your API key and token')->add(
			B::section('Your private key', B::p(B::join(explode("\n", trim($privKeyPem)), B::br()))),
			B::section('Your API token', B::p($apiKey->token)),
			B::section(
				'What to do with this?',
				B::p(
					'Store both of these safely, they cannot be retrieved later.',
					B::br(),
					'See ',
					B::url('https://github.com/Nadybot/Nadybot/wiki/REST-API#signed-requests', 'the Nadybot WIKI'),
					' for a documentation on how to use them.',
				),
			),
		);
		$context->reply($window->asDocument());
	}

	/** Delete one of your tokens */
	#[NCA\HandlesCommand('apiauth')]
	public function apiauthDeleteCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[\SensitiveParameter] string $token
	): void {
		$key = $this->db->table(ApiKey::getTable())
			->where('token', $token)
			->firstObj(ApiKey::class);
		if (!isset($key)) {
			$context->reply(B::formatError('The API token <kbd>{token}</kbd> was not found.', token: $token));
			return;
		}
		$alDiff = $this->accessManager->compareCharacterAccessLevels($context->char->name, $key->character);
		if ($alDiff !== 1 && $context->char->name !== $key->character) {
			$context->reply(B::error(
				"Your access level must be higher than the token owner's ".
				'in order to delete their token.'
			));
			return;
		}
		$this->db->table(ApiKey::getTable())->delete($key->id);
		$context->reply(B::formatSuccess('API token <kbd>{token}</kbd> deleted.', token: $token));
	}

	/** Reset the last used sequence for one of your tokens */
	#[NCA\HandlesCommand('apiauth')]
	public function apiauthResetCommand(
		CmdContext $context,
		#[Str('reset')] string $action,
		#[\SensitiveParameter] string $token
	): void {
		$key = $this->db->table(ApiKey::getTable())
			->where('token', $token)
			->firstObj(ApiKey::class);
		if (!isset($key)) {
			$context->reply(B::formatError('The API token <kbd>{token}</kbd> was not found.', token: $token));
			return;
		}
		$alDiff = $this->accessManager->compareCharacterAccessLevels($context->char->name, $key->character);
		if ($alDiff !== 1 && $context->char->name !== $key->character) {
			$context->reply(B::error(
				"Your access level must be higher than the token owner's ".
				'in order to delete their token.'
			));
			return;
		}
		$key->last_sequence_nr = 0;
		$this->db->update($key);
		$context->reply(B::formatSuccess('API token <kbd>{token}</kbd> reset.', token: $token));
	}

	/** Scan all Instances for #[HttpGet] or #[HttpPost] attributes and register them */
	public function scanApiAttributes(): void {
		$instances = Registry::getAllInstances();
		foreach ($instances as $instance) {
			$reflection = new ReflectionClass($instance);
			foreach ($reflection->getMethods() as $method) {
				$apiAttrs = $method->getAttributes(Http\Api::class);
				if (!count($apiAttrs)) {
					continue;
				}
				$routes = [];
				foreach ($apiAttrs as $apiAttr) {
					$apiObj = $apiAttr->newInstance();
					if (isset($apiObj->path)) {
						$routes []= $apiObj->path;
					}
				}
				$accessLevelFrom = null;
				$accessLevel = null;
				$alFromAttribs = $method->getAttributes(Http\AccessLevelFrom::class);
				$alAttribs = $method->getAttributes(Http\AccessLevel::class);
				if (count($alFromAttribs)) {
					$alFromObj = $alFromAttribs[0]->newInstance();
					$accessLevelFrom = $alFromObj->value;
				} elseif (count($alAttribs)) {
					$alObj = $alAttribs[0]->newInstance();
					$accessLevel = $alObj->value;
				}
				$verbAttrs = $method->getAttributes(Http\VERB::class, ReflectionAttribute::IS_INSTANCEOF);
				if (!count($verbAttrs)) {
					continue;
				}
				$methods = [];
				foreach ($verbAttrs as $verbAttr) {
					$methods []= strtolower(class_basename($verbAttr->getName()));
				}

				/** @var Closure(Request, mixed...):Response */
				$closure = $method->getClosure($instance);
				$this->addApiRoute($routes, $methods, $closure, $accessLevelFrom, $accessLevel, $method);
			}
		}
	}

	/**
	 * Add a HTTP route handler for a path
	 *
	 * @param iterable<string>                   $paths
	 * @param list<string>                       $methods
	 * @param Closure(Request,mixed...):Response $callback
	 */
	public function addApiRoute(iterable $paths, array $methods, Closure $callback, ?string $alf, ?AccessLevel $al, ReflectionMethod $refMet): void {
		foreach ($paths as $path) {
			$route = $this->webserverController->routeToRegExp($path);
			$this->logger->info('Adding route to {path}', ['path' => $path]);
			$handler = new ApiHandler(
				path: $path,
				route: $route,
				allowedMethods: $methods,
				reflectionMethod: $refMet,
				handler: $callback,
				accessLevel: $al,
				accessLevelFrom: $alf,
			);
			foreach ($methods as $method) {
				$this->routes[$route][$method] = $handler;
			}
			// Longer routes must be handled first, because they are more specific
			uksort(
				$this->routes,
				static function (string $a, string $b): int {
					$numSlashes = substr_count($b, '/') <=> substr_count($a, '/');
					if ($numSlashes !== 0) {
						return $numSlashes;
					}
					$numCounts = substr_count(basename($a), '+?)') <=> substr_count(basename($b), '+?)');
					if ($numCounts !== 0) {
						return $numCounts;
					}
					return strlen($b) <=> strlen($a);
				}
			);
		}
	}

	public function getHandlerForRequest(Request $request, string $prefix='/api'): ?ApiHandler {
		$method = strtolower($request->getMethod());
		$path = substr($request->getUri()->getPath(), strlen($prefix));
		foreach ($this->routes as $mask => $data) {
			if (!count($parts = Safe::pregMatch("|{$mask}|", $path))) {
				continue;
			}
			if (!isset($data[$method])) {
				return new ApiHandler(
					allowedMethods: array_keys($data),
					accessLevelFrom: 'all',
					accessLevel: AccessLevel::All,
					path: $path,
					route: '',
					reflectionMethod: new ReflectionMethod($this, __FUNCTION__),
					handler: null,
				);
			}
			$handler = clone $data[$method];
			if (!isset($handler->handler)) {
				$handler->allowedMethods = array_keys($data);
				return $handler;
			}
			array_shift($parts);
			$ref = new ReflectionFunction($handler->handler);
			$params = $ref->getParameters();
			// Convert any parameter to int if requested by the endpoint
			for ($i = 1; $i < count($params); $i++) {
				// @mago-expect analysis:impossible-condition
				if (!$params[$i]->hasType()) {
					continue;
				}
				$type = $params[$i]->getType();
				if ($type instanceof ReflectionNamedType) {
					if ($type->getName() === 'int') {
						$parts[$i-1] = (int)$parts[$i-1];
					}
				}
			}

			$handler->args = array_values($parts);
			return $handler;
		}
		return null;
	}

	#[
		Http\HttpGet('/api/%s'),
		Http\HttpPost('/api/%s'),
		Http\HttpPut('/api/%s'),
		Http\HttpDelete('/api/%s'),
		Http\HttpPatch('/api/%s'),
	]
	public function apiRequest(Request $request, string $path): ?Response {
		if (!$this->api) {
			return null;
		}
		$this->logger->info('Receiving {method} API-call to {path}. Body is {body}', [
			'method' => $request->getMethod(),
			'path' => $path,
			'body' => $request->hasAttribute(WebserverController::BODY)
				? $request->getAttribute(WebserverController::BODY)
				: null,
		]);
		$handler = $this->getHandlerForRequest($request);
		if ($handler === null) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		if (!isset($handler->handler)) {
			return new Response(
				status: HttpStatus::METHOD_NOT_ALLOWED,
				headers: ['Allow' => strtoupper(implode(', ', $handler->allowedMethods))]
			);
		}
		$authorized = true;

		/** @var ?string */
		$user = $request->getAttribute(WebserverController::USER);
		if (isset($handler->accessLevel)) {
			$authorized = $this->accessManager->checkAccess($user??'_', $handler->accessLevel);
		} elseif (isset($handler->accessLevelFrom)) {
			$authorized = $this->checkHasAccess($user, $request, $handler);
		}
		if (!$authorized) {
			return new Response(status: HttpStatus::FORBIDDEN);
		}
		if ($this->checkBodyFormat($request, $handler) === false) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}
		try {
			$response = $handler->exec($request);
		} catch (Throwable $e) {
			$this->logger->error('{error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$response = null;
		}

		if (!isset($response)) {
			return new Response(status: HttpStatus::INTERNAL_SERVER_ERROR);
		}
		if ($response->getStatus() >= 400) {
			return $response;
		}
		$bodyLength = $response->getHeader('content-length');
		$status = $response->getStatus();
		if ($status >= 200 && $status < 300 && isset($bodyLength) && $bodyLength > 0) {
			$response->setHeader('Content-Type', 'application/json');
		} elseif ($status === HttpStatus::OK && $request->getMethod() === 'POST') {
			$response->setBody('');
			$response->setStatus(HttpStatus::CREATED);
		} elseif ($status === HttpStatus::OK && in_array($request->getMethod(), ['PUT', 'PATCH', 'DELETE'], true)) {
			$response->setStatus(HttpStatus::NO_CONTENT);
		}
		return $response;
	}

	/**
	 * Execute a command, result is sent via websocket
	 *
	 * @param string $uuid The UUID of the websocket connection where to send the reply to
	 */
	#[
		Http\Api('/execute/%s'),
		Http\POST,
		Http\AccessLevel(AccessLevel::Member),
		Http\RequestBody(class: 'string', desc: 'The command to execute as typed in', required: true),
		Http\ApiResult(code: 204, desc: 'operation applied successfully'),
		Http\ApiResult(code: 404, desc: 'Invalid UUID provided'),
		Http\ApiResult(code: 422, desc: 'Unparsable data received')
	]
	public function apiExecuteCommand(Request $request, string $uuid): Response {
		$msg = $request->getAttribute(WebserverController::BODY);
		if (!is_string($msg)) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		/** @var ?string */
		$user = $request->getAttribute(WebserverController::USER);
		if (substr($msg, 0, 1) === $this->systemController->symbol) {
			$msg = substr($msg, 1);
		}
		if ($this->websocketController->clientExists($uuid) === false) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		if (isset($user)) {
			$set = $this->commandManager->getPermsetMapForSource('api');
			$handler = new EventCommandReply($uuid);
			Registry::injectDependencies($handler);
			$context = new CmdContext(
				charName: $user,
				source: 'api',
				isDM: true,
				permissionSet: isset($set)
					? $set->permission_set
					: $this->commandManager->getPermissionSets()->firstOrFail()->name,
				sendto: $handler,
				message: CommandText::fromPlainWithItems($msg),
			);
			EventLoop::queue(function () use ($context): void {
				$uid = $this->chatBot->getUid($context->char->name);
				$context->char->id = $uid;
				$this->commandManager->checkAndHandleCmd($context);
			});
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	protected function getCommandHandler(ApiHandler $handler): ?CommandHandler {
		if (!isset($handler->accessLevelFrom)) {
			return null;
		}
		$set = $this->commandManager->getPermsetMapForSource('api');
		if (!isset($set)) {
			return null;
		}
		// Check if a subcommands for this exists
		$mainCommand = explode(' ', $handler->accessLevelFrom)[0];
		if (isset($this->subcommandManager->subcommands[$mainCommand])) {
			foreach ($this->subcommandManager->subcommands[$mainCommand] as $row) {
				$perms = $row->permissions[$set->permission_set] ?? null;
				if (!isset($perms) || $row->cmd !== $handler->accessLevelFrom) {
					continue;
				}
				$files = explode(',', $row->file);
				return new CommandHandler($perms->access_level, ...$files);
			}
		}
		return $this->commandManager->commands[$set->permission_set][$handler->accessLevelFrom] ?? null;
	}

	protected function checkHasAccess(?string $user, Request $request, ApiHandler $apiHandler): bool {
		$cmdHandler = $this->getCommandHandler($apiHandler);
		if ($cmdHandler === null || !isset($user)) {
			return false;
		}
		return $this->accessManager->checkAccess($user, $cmdHandler->access_level);
	}

	protected function checkBodyFormat(Request $request, ApiHandler $apiHandler): bool {
		if (in_array($request->getMethod(), ['GET', 'HEAD', 'DELETE'], true)) {
			return true;
		}
		$rqBodyAttrs = $apiHandler->reflectionMethod->getAttributes(Http\RequestBody::class);
		if (!count($rqBodyAttrs)) {
			return true;
		}

		$body = $request->getAttribute(WebserverController::BODY);

		$reqBody = $rqBodyAttrs[0]->newInstance();
		if ($body === null) {
			return $reqBody->required === false;
		}
		if (JsonImporter::matchesType($reqBody->class, $body)) {
			return true;
		}
		return is_array($body);
	}
}
