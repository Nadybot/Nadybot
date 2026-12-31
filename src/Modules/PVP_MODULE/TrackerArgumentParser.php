<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Exception;
use Nadybot\Core\Safe;
use Nadylib\Type;
use ParserGenerator\Parser;

use ParserGenerator\SyntaxTreeNode\{Branch, Root};

class TrackerArgumentParser {
	protected Parser $parser;

	public function getParser(): Parser {
		if (!isset($this->parser)) {
			$this->parser = new Parser(
				$this->getExpressionDefinition(),
				['ignoreWhitespaces' => true]
			);
		}
		return $this->parser;
	}

	public function getExpressionDefinition(): string {
		return '
			start   :=> argumentList
			        :=> argumentList eventList.
			eventList :=> event
			          :=> event eventList.
			event :=> /[a-zA-Z-*]+/.
			argumentName :=> /[a-zA-Z_0-9-]+/.
			argumentList :=> argument
			             :=> argument argumentList.
			argument :=> key "=" value.
			key :=> argumentName.
			value:int => -inf..inf
			     :bool => ("true"|"false")
			     :string => string
			     :simpleString => /[a-zA-Z_0-9!-]+/.
		';
	}

	/** @throws TrackerArgumentParserException */
	public function parse(string $input): TrackerConfig {
		$parser = $this->getParser();

		/** @var Root|false */
		$expr = $parser->parse($input);
		if ($expr === false) {
			$error = $parser->getError();

			$posData = $this->parser::getLineAndCharacterFromOffset($input, $error['index']);

			/** @var string[] */
			$errorMsgs = $this->parser->generalizeErrors($error['expected']);
			$foundLength = 20;
			$found = substr($input, $error['index']);
			if (strlen($found) > $foundLength) {
				$found = substr($found, 0, $foundLength) . '...';
			}

			$char = substr($input, $posData['char']-1, 1);
			throw new TrackerArgumentParserException(B::text(
				B::kbd(
					substr($input, 0, $posData['char']-1),
					B::red(strlen($char) ? $char : '_'),
					substr($input, $posData['char']),
				),
				B::br(),
				'expected: ',
				B::join(array_map(static fn (string $expected): InlineContent => B::strong($expected), array_values($errorMsgs)), ' or '),
				($found !== '') ? B::text(', found: ', B::kbd("\"{$found}\"")) : null,
				'.',
			));
		}
		$config = new TrackerConfig();

		/** @var list<Branch> */
		$modifiers = $expr->findAll('argument');
		foreach ($modifiers as $modifier) {
			$config->arguments []= $this->parseArgument($modifier);
		}

		/** @var list<Branch> */
		$events = $expr->findAll('event');
		foreach ($events as $event) {
			$config->events []= $this->parseEvent($event);
		}
		return $config;
	}

	protected function parseArgument(Branch $argument): TrackerArgument {
		$value = $argument->findFirst('value');
		if (!isset($value)) {
			throw new Exception('Invalid tracker argument structure');
		}
		if ($value->getDetailType() === 'string') {
			$rValue = Safe::jsonDecode($value->toString(), Type\string());
		} else {
			$rValue = $value->toString();
		}
		$argumentName = $argument->findFirst('key')?->toString();
		if (!isset($argumentName)) {
			throw new Exception('Invalid tracker argument structure');
		}
		return new TrackerArgument(
			name: $argumentName,
			value: $rValue,
		);
	}

	protected function parseEvent(Branch $event): string {
		return $event->toString();
	}
}
