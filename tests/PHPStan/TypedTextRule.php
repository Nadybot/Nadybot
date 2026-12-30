<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan;

use AO\Markup\Import\BbmlImporter;
use Nadybot\Core\{CommandText, Markup, Markup\StoredText, Safe};
use PhpParser\Node;
use PhpParser\Node\Expr\{CallLike, FuncCall, MethodCall, New_, NullsafeMethodCall, StaticCall};
use PhpParser\Node\{Identifier, Name};
use PHPStan\Analyser\Scope;
use PHPStan\Node\{FunctionCallableNode, InstantiationCallableNode, MethodCallableNode, StaticMethodCallableNode};
use PHPStan\Rules\{Rule, RuleErrorBuilder};
use PHPStan\Type\ObjectType;

/**
 * Text that players typed must never be read as markup
 *
 * A `string` argument of a command is readable text: `<red>` in it is what the
 * player typed. Reading it as markup would make a tag, or even a link that runs
 * a command, out of it. PHPStan cannot follow a text through the code, so
 * everything that reads markup or decodes entities is only allowed in the
 * places listed here, each for a reason. In a command, use an `InlineContent`
 * or `PCommand` parameter instead of adding it to the list, see the skill
 * `command-parameters`.
 *
 * @implements Rule<Node>
 */
final class TypedTextRule implements Rule {
	/** Classes that read markup by design: namespaces and class names, as regular expression => reason */
	public const array CLASSES = [
		'/^Nadybot\\\\Core\\\\(Markup|CommandText)$/' => 'the importers themselves',
		'/^Nadybot\\\\Core\\\\Markup\\\\/' => 'the importers themselves',
		'/\\\\Migrations\\\\/' => 'reads what older versions stored',
		'/Exporter$/' => 'reads the BBML of an export file',
		'/\\\\Sync[A-Za-z]+Event$/' => 'reads the BBML that other bots sync',
		'/\\\\RelayProtocol\\\\/' => 'reads the BBML that other bots relay',
	];

	/** Single methods, "class::method" => reason */
	public const array METHODS = [
		'Nadybot\Core\HelpManager::readHelpFile' => 'help files',
		'Nadybot\Core\Modules\BAN\BanController::processBanSyncEvent' => 'BBML that other bots sync',
		'Nadybot\Core\Modules\BAN\BanController::import' => 'BBML of an export file',
		'Nadybot\Core\Modules\CONFIG\ConfigApiController::apiConfigSettingsGetEndpoint' => 'descriptions of settings',
		'Nadybot\Core\Modules\CONFIG\ConfigController::getModuleDescriptionDocument' => 'README files',
		'Nadybot\Core\Modules\CONFIG\SettingsController::saveCommand' => 'templates of an administrator are markup',
		'Nadybot\Core\Modules\HELP\HelpController::helpListCommand' => 'descriptions of help files',
		'Nadybot\Core\Modules\SYSTEM\UpdateNotificationController::handleEventFeedMessage' => 'messages of the developers',
		'Nadybot\Core\Nadybot::processPrivateMessage' => 'routes chat messages, commands do not use the result',
		'Nadybot\Core\Nadybot::processPrivateChannelMessage' => 'routes chat messages, commands do not use the result',
		'Nadybot\Core\Nadybot::processPublicChannelMessage' => 'routes chat messages, commands do not use the result',
		'Nadybot\Core\ParamClass\PItem::__construct' => 'takes an item link apart',
		'Nadybot\Core\Routing\FilterConverter::convertLink' => 'converts filters of older versions',
		'Nadybot\Core\SettingHandlers\SettingHandler::inlineBbml' => 'colours and old templates in settings',
		'Nadybot\Modules\AI_MODULE\AIController::formatReply' => 'the replies of commands',
		'Nadybot\Modules\DEV_MODULE\HtmlDecodeController::htmldecodeCommand' => 'the purpose of this command for developers',
		'Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordGatewayController::importDiscordText' => 'messages from Discord, escaped and converted before',
		'Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordGatewayController::importLines' => 'messages from Discord, escaped and converted before',
		'Nadybot\Modules\EVENTS_MODULE\EventsController::import' => 'BBML of an export file',
		'Nadybot\Modules\FUN_MODULE\FunController::splitCondition' => 'a condition in stored AoXML',
		'Nadybot\Modules\GUIDE_MODULE\AOUController::processLines' => 'guides of AO-Universe',
		'Nadybot\Modules\GUIDE_MODULE\AOUController::collectText' => 'guides of AO-Universe',
		'Nadybot\Modules\GUIDE_MODULE\GuideController::guidesListCommand' => 'guide files',
		'Nadybot\Modules\GUIDE_MODULE\GuideController::guideReply' => 'guide files',
		'Nadybot\Modules\HIGHNET_MODULE\HighnetController::handleMessage' => 'routes messages of Highnet',
		'Nadybot\Modules\HIGHNET_MODULE\HighnetController::continueHandleIncoming' => 'routes messages of Highnet',
		'Nadybot\Modules\NEWS_MODULE\NewsController::apiNewsCreateEndpoint' => 'the web UI sends BBML',
		'Nadybot\Modules\NEWS_MODULE\NewsController::apiNewsModifyEndpoint' => 'the web UI sends BBML',
		'Nadybot\Modules\NOTES_MODULE\LinksController::url' => 'used by a migration',
		'Nadybot\Modules\NOTES_MODULE\LinksController::import' => 'BBML of an export file',
		'Nadybot\Modules\PRIVATE_CHANNEL_MODULE\CustomCmdController::loadFile' => 'files of an administrator',
		'Nadybot\Modules\TRADEBOT_MODULE\TradebotController::processIncomingTradebotMessage' => 'messages of tradebots',
		'Nadybot\Modules\TRADEBOT_MODULE\TradebotController::processIncomingTradeMessage' => 'messages of tradebots',
		'Nadybot\Modules\WORLDBOSS_MODULE\GauntletTradeController::gautradeCommand' => 'a file of the bot',
	];

	private const array FUNCTIONS = ['html_entity_decode', 'htmlspecialchars_decode'];

	/** @var array<class-string,list<string>> */
	private const array READERS = [
		Markup::class => ['importBbml', 'importExternal', 'importRelayed', 'inlineBbml'],
		StoredText::class => ['fromBbml', 'fromAomlWithTags'],
		CommandText::class => ['toTemplate'],
		BbmlImporter::class => ['__construct', 'import'],
	];

	/**
	 * @param array<string,string> $classes
	 * @param array<string,string> $methods
	 */
	public function __construct(
		private array $classes=self::CLASSES,
		private array $methods=self::METHODS,
	) {
	}

	public function getNodeType(): string {
		return Node::class;
	}

	/** {@inheritDoc} */
	public function processNode(Node $node, Scope $scope): array {
		$node = match (true) {
			$node instanceof FunctionCallableNode,
			$node instanceof MethodCallableNode,
			$node instanceof StaticMethodCallableNode,
			$node instanceof InstantiationCallableNode => $node->getOriginalNode(),
			default => $node,
		};
		if (!($node instanceof CallLike)) {
			return [];
		}
		$reader = $this->reader($node, $scope);
		if ($reader === null || $this->isAllowed($scope)) {
			return [];
		}
		return [
			RuleErrorBuilder::message("{$reader}() reads text as markup or decodes it, which is not allowed here.")
				->identifier('nadybot.typedText')
				->tip('Use an InlineContent or PCommand parameter for what players typed, see .agents/skills/command-parameters.')
				->build(),
		];
	}

	private function reader(CallLike $node, Scope $scope): ?string {
		if ($node instanceof FuncCall) {
			$name = $node->name instanceof Name ? $node->name->toLowerString() : null;
			return in_array($name, self::FUNCTIONS, true) ? $name : null;
		}
		if ($node instanceof New_) {
			$isImporter = $node->class instanceof Name && $scope->resolveName($node->class) === BbmlImporter::class;
			return $isImporter ? 'new BbmlImporter' : null;
		}
		if (!($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall)
			|| !($node->name instanceof Identifier)) {
			return null;
		}
		if ($node instanceof StaticCall) {
			$type = $node->class instanceof Name ? $scope->resolveTypeByName($node->class) : $scope->getType($node->class);
		} else {
			$type = $scope->getType($node->var);
		}
		foreach (self::READERS as $class => $methods) {
			foreach ($methods as $method) {
				if (strcasecmp($method, $node->name->name) === 0 && (new ObjectType($class))->isSuperTypeOf($type)->yes()) {
					return substr($class, (int)strrpos($class, '\\') + 1) . "::{$method}";
				}
			}
		}
		return null;
	}

	private function isAllowed(Scope $scope): bool {
		$class = $scope->getClassReflection()?->getName() ?? '';
		foreach (array_keys($this->classes) as $pattern) {
			if (Safe::pregMatches($pattern, $class)) {
				return true;
			}
		}
		return isset($this->methods["{$class}::" . ($scope->getFunctionName() ?? '')]);
	}
}
