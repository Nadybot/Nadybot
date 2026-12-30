<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan;

use Nadybot\Core\{CmdContext, CommandText, ParamClass\PCommandLine};
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\{Identifier, Name, Scalar};
use PHPStan\Analyser\Scope;
use PHPStan\Rules\{Rule, RuleErrorBuilder};
use PHPStan\Type\ObjectType;

/**
 * The message of a CmdContext must be the text of a command, not readable text
 *
 * It is escaped like the game client sends it. A `string` argument is already
 * readable, so running it as a command would lose its items. A command must
 * come from a `PCommandLine`, from `CommandText`, or be written in the code.
 *
 * @implements Rule<Node>
 */
final class CommandMessageRule implements Rule {
	/** "class::method" => reason */
	public const array METHODS = [
		'Nadybot\Core\CommandAlias::process' => 'the stored command, with the rest of the message',
		'Nadybot\Core\CommandManager::couldRunCommand' => 'only checks commands that the bot built',
		'Nadybot\Core\Modules\PROFILE\ProfileController::loadProfile' => 'uses the stored commands of aliases as they are',
		'Nadybot\Core\Modules\SYSTEM\SystemController::macroCommand' => 'parts of a PCommandLine',
		'Nadybot\Core\Nadybot::processPrivateMessage' => 'what the game client sent',
		'Nadybot\Core\Nadybot::processPrivateChannelMessage' => 'what the game client sent',
		'Nadybot\Core\Nadybot::processPublicChannelMessage' => 'what the game client sent',
		'Nadybot\Core\Testing::getContext' => 'the tests write commands like the game client',
		'Nadybot\Modules\AI_MODULE\AIController::executeCommand' => 'the model gets and writes escaped text with item links',
		'Nadybot\Modules\DEV_MODULE\HtmlDecodeController::htmldecodeCommand' => 'the purpose of this command for developers',
		'Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordSlashCommandController::handleSlashCommands' => 'adds the symbol to a message that is already escaped',
		'Nadybot\Modules\LOOT_MODULE\LootController::lootAuctionByIdCommand' => 'an item of the loot list, built with CommandText',
		'Nadybot\Modules\LOOT_MODULE\LootController::lootRaffleByIdCommand' => 'an item of the loot list, built with CommandText',
		'Nadybot\Modules\WEBSERVER_MODULE\ApiController::apiExecuteCommand' => 'the web UI is not converted yet',
		'Nadybot\Modules\WEBSERVER_MODULE\WebchatApiController::sendWebMessageEndpoint' => 'the web UI is not converted yet',
	];

	/** @param array<string,string> $methods */
	public function __construct(private array $methods=self::METHODS) {
	}

	public function getNodeType(): string {
		return Node::class;
	}

	/** {@inheritDoc} */
	public function processNode(Node $node, Scope $scope): array {
		$message = $this->message($node, $scope);
		$method = ($scope->getClassReflection()?->getName() ?? '') . '::' . ($scope->getFunctionName() ?? '');
		if ($message === null || isset($this->methods[$method]) || $this->isCommand($message, $scope)) {
			return [];
		}
		return [
			RuleErrorBuilder::message('The message of a CmdContext must come from a PCommandLine or from CommandText.')
				->identifier('nadybot.commandMessage')
				->tip('See .agents/skills/command-parameters.')
				->build(),
		];
	}

	/** What $node sets as message, if it does */
	private function message(Node $node, Scope $scope): ?Expr {
		$context = new ObjectType(CmdContext::class);
		if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
			$isMessage = $node->var instanceof Expr\PropertyFetch
				&& $node->var->name instanceof Identifier
				&& $node->var->name->name === 'message'
				&& $context->isSuperTypeOf($scope->getType($node->var->var))->yes();
			return $isMessage ? $node->expr : null;
		}
		if (!($node instanceof Expr\New_) || !($node->class instanceof Name) || $scope->resolveName($node->class) !== CmdContext::class) {
			return null;
		}
		foreach ($node->getArgs() as $position => $arg) {
			if ($arg->name?->name === 'message' || ($arg->name === null && $position === 3)) {
				return $arg->value;
			}
		}
		return null;
	}

	private function isCommand(Expr $expr, Scope $scope): bool {
		if ($expr instanceof Expr\Ternary) {
			return ($expr->if === null || $this->isCommand($expr->if, $scope)) && $this->isCommand($expr->else, $scope);
		}
		if ($expr instanceof Expr\BinaryOp\Concat) {
			return $this->isCommand($expr->left, $scope) && $this->isCommand($expr->right, $scope);
		}
		if ($expr instanceof Scalar\InterpolatedString) {
			foreach ($expr->parts as $part) {
				if ($part instanceof Expr && !$this->isCommand($part, $scope)) {
					return false;
				}
			}
			return true;
		}
		if ($expr instanceof Expr\PropertyFetch && !$scope->getType($expr)->isInteger()->yes()) {
			return $expr->name instanceof Identifier
				&& $expr->name->name === 'message'
				&& (new ObjectType(CmdContext::class))->isSuperTypeOf($scope->getType($expr->var))->yes();
		}
		if ($expr instanceof Expr\StaticCall) {
			return $expr->class instanceof Name
				&& $scope->resolveName($expr->class) === CommandText::class
				&& $expr->name instanceof Identifier
				&& in_array($expr->name->name, ['fromPlain', 'item', 'unescapeQuotes'], true);
		}
		if ($expr instanceof Expr\FuncCall) {
			if ($expr->name instanceof Name) {
				return $expr->name->toLowerString() === 'substr' && $this->isCommand($expr->getArgs()[0]->value, $scope);
			}
			return (new ObjectType(PCommandLine::class))->isSuperTypeOf($scope->getType($expr->name))->yes();
		}
		$type = $scope->getType($expr);
		return $type->isInteger()->yes() || count($type->getConstantStrings()) > 0;
	}
}
