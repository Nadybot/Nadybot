<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
};
use Safe\DateTimeImmutable;

/**
 * A stopwatch controller with start, stop and lap
 *
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'stopwatch',
		accessLevel: AccessLevel::Guest,
		description: 'stop time difference(s)',
		alias: 'sw'
	)
]
class StopwatchController extends ModuleInstance {
	/** @var array<string,Stopwatch> */
	public array $stopwatches = [];

	/** Start a new stopwatch for yourself */
	#[NCA\HandlesCommand('stopwatch')]
	public function startStopwatchCommand(
		CmdContext $context,
		#[Str('start')] string $action
	): void {
		if (array_key_exists($context->char->name, $this->stopwatches)) {
			$context->reply(B::formatError(
				'You already have a stopwatch running. Use <strong>{command}</strong> to stop it.',
				command: B::text(B::symbol(), 'stopwatch stop'),
			));
			return;
		}
		$this->stopwatches[$context->char->name] = new Stopwatch();
		$context->reply(B::success('Stopwatch started.'));
	}

	/** Stop your stopwatch and show the time elapsed and the laps */
	#[NCA\HandlesCommand('stopwatch')]
	public function stopStopwatchCommand(
		CmdContext $context,
		#[Str('stop')] string $action
	): void {
		if (!array_key_exists($context->char->name, $this->stopwatches)) {
			$context->reply(B::error("You don't have a stopwatch running."));
			return;
		}
		$stopwatch = $this->stopwatches[$context->char->name];
		$stopwatch->end = new DateTimeImmutable();
		unset($this->stopwatches[$context->char->name]);
		$context->reply(B::document(B::p('Your stopwatch times:'), $stopwatch->render()));
	}

	/** Add a lap with an optional name to your stopwatch */
	#[NCA\HandlesCommand('stopwatch')]
	public function stopwatchLapCommand(
		CmdContext $context,
		#[Str('lap')] string $action,
		?string $lapName
	): void {
		if (!array_key_exists($context->char->name, $this->stopwatches)) {
			$context->reply(B::error("You don't have a stopwatch running."));
			return;
		}
		$lapName ??= '';
		$this->stopwatches[$context->char->name]->laps []= new StopwatchLap(trim($lapName));
		$context->reply(
			strlen($lapName)
				? B::formatSuccess('Lap <strong>{name}</strong> added.', name: $lapName)
				: B::success('Lap added.')
		);
	}

	/** View the current times on your stopwatch without stopping it */
	#[NCA\HandlesCommand('stopwatch')]
	public function showStopwatchCommand(
		CmdContext $context,
		#[Str('view', 'show')] string $action
	): void {
		if (!array_key_exists($context->char->name, $this->stopwatches)) {
			$context->reply(B::error("You don't have a stopwatch running."));
			return;
		}
		$stopwatch = $this->stopwatches[$context->char->name];
		$context->reply(B::document(B::p('Your stopwatch times:'), $stopwatch->render()));
	}
}
