<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use MathParser\Exceptions\{SyntaxErrorException, UnknownOperatorException};
use MathParser\Interpreting\Visitors\VisitorInterface;
use MathParser\Parsing\Nodes\{ConstantNode, ExpressionNode, FunctionNode, IntegerNode, Node, NumberNode, NumericNode, RationalNode, VariableNode};
use Nadybot\Core\Safe;

/**
 * Create AoXML markup for prettyprinting a mathematical expression
 *
 * Implementation of a Visitor, transforming an AST into a string. All names and
 * signs are escaped, so the result can safely be parsed as AoXML.
 */
class AOPrinter implements VisitorInterface {
	public function __construct(
		private FormulaController $fc
	) {
	}

	/**
	 * Generate AO HTML output code for an ExpressionNode
	 *
	 * Create a string giving ASCII output representing an ExpressionNode `(x op y)`
	 * where `op` is one of `+`, `-`, `*`, `/` or `^`
	 *
	 * @param ExpressionNode $node AST to be typeset
	 */
	public function visitExpressionNode(ExpressionNode $node): string {
		$operator = $node->getOperator();
		$left = $node->getLeft();
		$right = $node->getRight();

		switch ($operator) {
			case '+':
				if (!isset($left) || !isset($right)) {
					throw new SyntaxErrorException();
				}
				$leftValue = $left->accept($this);
				$rightValue = $this->parenthesize($right, $node);
				return "{$leftValue} + {$rightValue}";

			case '-':
				if (isset($right, $left)) {
					// Binary minus

					$leftValue = $left->accept($this);
					$rightValue = $this->parenthesize($right, $node);
					return "{$leftValue} - {$rightValue}";
				} elseif (isset($left)) {
					// Unary minus
					$leftValue = $this->parenthesize($left, $node);
					return "-{$leftValue}";
				}
				throw new SyntaxErrorException();


			case '/':
				if (!isset($left) || !isset($right)) {
					throw new SyntaxErrorException();
				}
				$leftValue = $this->parenthesize($left, $node, '', false);
				$rightValue = $this->parenthesize($right, $node, '', true);
				if ($leftValue === '1' && $rightValue === '2') {
					return '½';
				}
				if ($leftValue === '1' && $rightValue === '4') {
					return '¼';
				}
				if ($leftValue === '3' && $rightValue === '4') {
					return '¾';
				}
				if ($leftValue === '1' && $rightValue === '8') {
					return '⅛';
				}
				if ($leftValue === '3' && $rightValue === '8') {
					return '⅜';
				}
				if ($leftValue === '5' && $rightValue === '8') {
					return '⅝';
				}
				if ($leftValue === '7' && $rightValue === '8') {
					return '⅞';
				}
				return "{$leftValue} " . self::escape($this->fc->divisionSign) . " {$rightValue}";

			case '*':
				if (!isset($left) || !isset($right)) {
					throw new SyntaxErrorException();
				}
				$leftValue = $this->parenthesize($left, $node, '', false);
				$rightValue = $this->parenthesize($right, $node, '', true);
				if (!$this->fc->simplifyFormula || $right instanceof NumericNode) {
					return "{$leftValue} " . self::escape($this->fc->multiplicationSign) . " {$rightValue}";
				}
				return "{$leftValue}{$rightValue}";

			case '^':
				if (!isset($left) || !isset($right)) {
					throw new SyntaxErrorException();
				}
				$leftValue = $this->parenthesize($left, $node, '', true);
				$rightValue = $this->parenthesize($right, $node, '', false);
				if ($rightValue === '<cyan>2</cyan>') {
					return "{$leftValue}<cyan>²</cyan>";
				} elseif ($rightValue === '<cyan>3</cyan>') {
					return "{$leftValue}<cyan>³</cyan>";
				}
				return "{$leftValue}{$operator}{$rightValue}";

			default:
				throw new UnknownOperatorException($operator);
		}
	}

	public function visitNumberNode(NumberNode $node): string {
		$val = $node->getValue();

		return "<cyan>{$val}</cyan>";
	}

	public function visitIntegerNode(IntegerNode $node): string {
		$val = $node->getValue();

		return "<cyan>{$val}</cyan>";
	}

	public function visitRationalNode(RationalNode $node): string {
		$p = $node->getNumerator();
		$q = $node->getDenominator();
		if ($q === 1.0) {
			return "<cyan>{$p}</cyan>";
		}

		if ($p === 1.0 && $q === 2.0) {
			return '<cyan>½</cyan>';
		}
		if ($p === 1.0 && $q === 4.0) {
			return '<cyan>¼</cyan>';
		}
		if ($p === 3.0 && $q === 4.0) {
			return '<cyan>¾</cyan>';
		}
		if ($p === 1.0 && $q === 8.0) {
			return '<cyan>⅛</cyan>';
		}
		if ($p === 3.0 && $q === 8.0) {
			return '<cyan>⅜</cyan>';
		}
		if ($p === 5.0 && $q === 8.0) {
			return '<cyan>⅝</cyan>';
		}
		if ($p === 7.0 && $q === 8.0) {
			return '<cyan>⅞</cyan>';
		}
		return "<cyan>{$p}/{$q}</cyan>";
	}

	public function visitVariableNode(VariableNode $node): string {
		return '<cyan>' . self::escape($node->getName()) . '</cyan>';
	}

	public function visitFunctionNode(FunctionNode $node): string {
		$functionName = $node->getName();

		if ($functionName === '!' || $functionName === '!!') {
			return $this->visitFactorialNode($node);
		}

		$operand = $node->getOperand()?->accept($this);
		if (!isset($operand)) {
			throw new SyntaxErrorException();
		}
		switch ($functionName) {
			case 'sqrt':
				$functionName = '√';
		}

		return '<cyan>' . self::escape($functionName) . "</cyan>({$operand})";
	}

	public function visitConstantNode(ConstantNode $node): string {
		$name = $node->getName();
		switch ($name) {
			case 'pi':
				$name = 'π';
				break;
			case 'INF':
				$name = '∞';
				break;
		}
		return '<cyan>' . self::escape($name) . '</cyan>';
	}

	public function parenthesize(Node $node, ExpressionNode $cutoff, string $prepend='', bool $conservative=false): string {
		/** @var string */
		$text = $node->accept($this);

		if ($node instanceof ExpressionNode) {
			// Second term is a unary minus
			if ($node->getOperator() === '-' && $node->getRight() === null) {
				return "({$text})";
			}

			if ($cutoff->getOperator() === '-' && $node->lowerPrecedenceThan($cutoff)) {
				return "({$text})";
			}

			if ($conservative) {
				// Add parentheses more liberally for / and ^ operators,
				// so that e.g. x/(y*z) is printed correctly
				if ($cutoff->getOperator() === '/' && $node->lowerPrecedenceThan($cutoff)) {
					return "({$text})";
				}
				if ($cutoff->getOperator() === '^' && $node->getOperator() === '^') {
					return "({$text})";
				}
			}

			if ($node->strictlyLowerPrecedenceThan($cutoff)) {
				return "({$text})";
			}
		}

		if (($node instanceof NumberNode || $node instanceof IntegerNode || $node instanceof RationalNode) && $node->getValue() < 0) {
			return "({$text})";
		}

		// Treat rational numbers as divisions on printing
		if ($node instanceof RationalNode && $node->getDenominator() !== 1.0) {
			$fakeNode = new ExpressionNode($node->getNumerator(), '/', $node->getDenominator());

			if ($fakeNode->lowerPrecedenceThan($cutoff)) {
				$containsFractions = count(Safe::pregMatch('/[¼½¼¾⅛⅜⅝⅞]/', $text)) === 1;
				return $containsFractions ? $text : "({$text})";
			}
		}

		return "{$prepend}{$text}";
	}

	private function visitFactorialNode(FunctionNode $node): string {
		$functionName = $node->getName();
		$op = $node->getOperand();
		if (!isset($op)) {
			throw new SyntaxErrorException();
		}
		$operand = (string)$op->accept($this);

		// Add parentheses most of the time.
		if ($op instanceof NumberNode || $op instanceof IntegerNode || $op instanceof RationalNode) {
			if ($op->getValue() < 0) {
				$operand = "({$operand})";
			}
		} elseif ($op instanceof VariableNode || $op instanceof ConstantNode) {
			// Do nothing
		} else {
			$operand = "({$operand})";
		}

		return $operand . self::escape($functionName);
	}

	/** Escape text, so it is neither parsed as AoXML nor as a format slot */
	private static function escape(string $text): string {
		return str_replace('{', '{{', htmlspecialchars($text, \ENT_NOQUOTES | \ENT_XML1));
	}
}
