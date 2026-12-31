<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan\Data;

use Nadybot\Core\{CmdContext, CommandText, ParamClass\PCommandLine};

class CommandMessage {
	public function forbidden(CmdContext $context, string $typed, PCommandLine $command): void {
		$context->message = $typed;
		$context->message = "raffle add {$typed}";
		$context->message = 'wish add ' . (string)$command;
		$context->message .= $typed;
		new CmdContext(charName: 'Nady', message: $typed);
	}

	public function allowed(CmdContext $context, string $typed, PCommandLine $command, int $num): void {
		$context->message = $command();
		$context->message = 'help';
		$context->message = "raffle add {$num}x " . CommandText::fromPlain($typed);
		$context->message = $num > 1 ? $command() : substr($context->message, 1);
		new CmdContext(charName: 'Nady', message: CommandText::fromPlain($typed));
		new CmdContext(charName: 'Nady');
	}

	public function listed(CmdContext $context, string $typed): void {
		$context->message = $typed;
	}
}
