<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Exception;
use MathParser\Exceptions\UnknownVariableException;
use MathParser\Interpreting\Evaluator;
use MathParser\Parsing\Nodes\Node;
use MathParser\Parsing\Parser;
use MathParser\StdMathParser;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	DB,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};
use Throwable;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Formula'),
	NCA\DefineCommand(
		command: 'calc',
		accessLevel: AccessLevel::Guest,
		description: 'Calculator',
	),
	NCA\DefineCommand(
		command: FormulaController::FORMULA_MODIFY,
		accessLevel: AccessLevel::Member,
		description: 'Create and delete formulas',
	),
	NCA\DefineCommand(
		command: FormulaController::FORMULA,
		accessLevel: AccessLevel::Guest,
		description: 'List and execute formulas',
	)
]
class FormulaController extends ModuleInstance {
	public const string FORMULA_MODIFY = 'formula modify';
	public const string FORMULA = 'formula';

	/** How to show multiplications in calculations */
	#[NCA\Setting\Text(
		options: ['*', '×', '•']
	)]
	public string $multiplicationSign = '×';

	/** How to show divisions in calculations */
	#[NCA\Setting\Text(
		options: ['/', ':', '÷']
	)]
	public string $divisionSign = '/';

	/** Simplify math formulas */
	#[NCA\Setting\Boolean]
	public bool $simplifyFormula = true;

	#[NCA\Inject]
	private DB $db;

	/** Use a calculator */
	#[NCA\Help\Prologue(
		'Nadybot has a complete math parser capable of parsing anything from '.
		'a simple equation like 1+1 up to evaluating well-known constants like '.
		"pi, or e.\n".
		"It also implements some functions to make things easier:\n".
		'sin(), cos(), and the likes, log10()/lg(), log()/ln(), abs(), sqrt(), '.
		"round(), ceil(), floor(), and sgn().\n".
		'Check the Wiki for a complete description.'
	)]
	#[NCA\HandlesCommand('calc')]
	#[NCA\Help\Example('<symbol>calc 1+1')]
	#[NCA\Help\Example('<symbol>calc 2^16')]
	#[NCA\Help\Example('<symbol>calc 4/3*pi*17^3')]
	public function calcCommand(CmdContext $context, string $formula): void {
		$parser = new StdMathParser();
		$parser->parser = new Parser(new AONodeFactory());
		$parser->setSimplifying(true);
		$tree = $parser->parse($formula);
		try {
			$evaluator = new Evaluator([]);

			/** @mago-ignore analysis:invalid-type-cast */
			$result = (float)$tree->accept($evaluator);
			$prettyPrint = $this->prettyPrint($tree);
		} catch (UnknownVariableException) {
			$context->reply(B::error(B::format(
				'Variables are not supported. Use <strong><symbol/>formula</strong> for variables.'
			)));
			return;
		} catch (Exception $e) {
			$context->reply(B::error(B::format(
				'Cannot compute: {error}',
				error: $e->getMessage(),
			)));
			return;
		}
		$context->reply(B::format(
			'{formula} = {result}',
			formula: $prettyPrint,
			result: $this->formatResult($result),
		));
	}

	/** Store a new formula */
	#[NCA\HandlesCommand(self::FORMULA_MODIFY)]
	#[NCA\Help\Example('<symbol>formula add binomic x^2 + 2xy + y^2')]
	public function formulaAddCommand(
		CmdContext $context,
		#[Str('add')] string $subCommand,
		#[WordStr] string $name,
		string $formula
	): void {
		if (strlen($name) > 20) {
			$context->reply(B::error(B::format('The maximum length of a formula\'s length is 20 characters.')));
			return;
		}
		if ($this->db->table(Formula::getTable())->where('name', $name)->exists()) {
			$context->reply(B::error(B::format(
				'A formula with the name <strong>{name}</strong> already exists.',
				name: $name,
			)));
			return;
		}
		$parser = new StdMathParser();
		$parser->parser = new Parser(new AONodeFactory());
		$parser->setSimplifying(true);
		try {
			$tree = $parser->parse($formula);
		} catch (Exception $e) {
			$context->reply($e->getMessage());
			return;
		}
		try {
			$prettyPrint = $this->prettyPrint($tree);
		} catch (Throwable) {
			$prettyPrint = B::text($formula);
		}
		$this->db->insert(new Formula(
			name: $name,
			formula: $formula
		));
		$context->reply(B::document(
			B::success(B::format(
				'New formula {formula} added as <strong>{name}</strong>.'."\n".
				'Use <strong><symbol/>formula solve {name}</strong> to solve it.',
				formula: $prettyPrint,
				name: $name,
			)),
		));
	}

	/** Solve a stored formula */
	#[NCA\HandlesCommand(self::FORMULA)]
	#[NCA\Help\Example('<symbol>formula solve binomic x=2 y=10')]
	public function formulaRunCommand(
		CmdContext $context,
		#[Str('solve', 'use', 'run', 'exec')] string $subCommand,
		#[WordStr] string $formulaName,
		#[Str('for')] ?string $for='for',
		#[Regexp("\w+=\w+", example: '&lt;variable&gt;=&lt;value&gt;')] ?string ...$variables
	): void {
		$name = $formulaName;
		$formula = $this->db->table(Formula::getTable())
			->where('name', $name)
			->firstObj(Formula::class);
		if (!isset($formula)) {
			$context->reply(B::error(B::format('No formula <kbd>{name}</kbd> found.', name: $name)));
			return;
		}
		$variableList = Safe::removeNull(array_values($variables));
		$variables = [];

		/** @var list<InlineContent> */
		$paramList = [];
		foreach ($variableList as $variablePair) {
			[$key, $value] = explode('=', $variablePair);
			$variables[$key] = $value;
			$paramList []= B::text(B::cyan($key), '=', B::strong($value));
		}
		$parser = new StdMathParser();
		$parser->parser = new Parser(new AONodeFactory());
		$parser->setSimplifying(true);
		try {
			$tree = $parser->parse($formula->formula);
			$evaluator = new Evaluator($variables);

			/** @mago-ignore analysis:invalid-type-cast */
			$result = (float)$tree->accept($evaluator);
			$prettyPrint = $this->prettyPrint($tree);
		} catch (UnknownVariableException $e) {
			$context->reply(B::error(B::format(
				'Missing variable <strong>{variable}</strong>. '.
				'Please specify with <strong><symbol/>{message} {variable}={usage}</strong>.',
				variable: $e->getVariable(),
				message: $context->message,
				usage: '<value>',
			)));
			return;
		} catch (Exception $e) {
			$context->reply(B::error(B::format(
				'Cannot compute: {error}',
				error: $e->getMessage(),
			)));
			return;
		}
		$solution = B::format(
			'{formula} = {result}',
			formula: $prettyPrint,
			result: $this->formatResult($result),
		);
		if (count($paramList) > 0) {
			$context->reply(B::document(
				$solution,
				"\n",
				B::format(
					'For {parameters}.',
					parameters: B::join($paramList, separator: ', ', last: ' and '),
				),
			));
			return;
		}
		$context->reply($solution);
	}

	/** Remove a stored new formula */
	#[NCA\HandlesCommand(self::FORMULA_MODIFY)]
	#[NCA\Help\Example('<symbol>formula rem binomic')]
	public function formulaDelCommand(
		CmdContext $context,
		#[Remove] string $subAction,
		#[WordStr] string $name,
	): void {
		$numDeleted = $this->db->table(Formula::getTable())
			->where('name', $name)
			->delete();
		if ($numDeleted === 0) {
			$context->reply(B::error(B::format(
				'No formula <kbd>{name}</kbd> found.',
				name: $name,
			)));
			return;
		}
		$context->reply(B::success(B::format(
			'Formula <strong>{name}</strong> deleted.',
			name: $name,
		)));
	}

	/** List all stored formulas */
	#[NCA\HandlesCommand(self::FORMULA)]
	public function formulaListCommand(
		CmdContext $context,
		#[Str('list')] ?string $subCommand=null
	): void {
		$formulas = $this->db->table(Formula::getTable())
			->asObj(Formula::class)
			->map($this->renderFormula(...));
		if ($formulas->isEmpty()) {
			$context->reply(B::format('No formulas found.'));
			return;
		}
		$window = B::window('Formulas (' . $formulas->count() . ')')
			->add(B::h2('Stored Formulas'), ...$formulas->toList())
			->add(B::footer(B::format(
				'To solve a formula, use <strong><symbol/>formula solve {name}</strong>.',
				name: '<name>',
			)));
		$context->reply($window->asDocument());
	}

	/** Render a formula pretty (if possible) */
	private function renderFormula(Formula $formula): InlineContent {
		$parser = new StdMathParser();
		$parser->parser = new Parser(new AONodeFactory());
		$parser->setSimplifying(true);
		try {
			$pretty = $this->prettyPrint($parser->parse($formula->formula));
		} catch (Throwable) {
			$pretty = B::text($formula->formula);
		}
		return B::text(
			B::format('<strong>{name}</strong>: ', name: $formula->name),
			$pretty,
		);
	}

	/** Render a parsed formula as markup */
	private function prettyPrint(Node $tree): InlineContent {
		$printer = new AOPrinter($this);
		return B::format((string)$tree->accept($printer));
	}

	/** Render a result highlighted, but with its thousands separators not */
	private function formatResult(float $result): InlineContent {
		if ($result === \INF) {
			return B::strong('∞');
		}
		$result = Safe::pregReplace("/\.?0+$/", '', number_format(round($result, 4), 4));
		return B::join(
			array_map(static fn (string $part): InlineContent => B::strong($part), explode(',', $result)),
			separator: ',',
		);
	}
}
