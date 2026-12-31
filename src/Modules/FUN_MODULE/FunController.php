<?php declare(strict_types=1);

namespace Nadybot\Modules\FUN_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'beer',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random beer message',
	),
	NCA\DefineCommand(
		command: 'brain',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random pinky and the brain quote',
		alias: 'pinky'
	),
	NCA\DefineCommand(
		command: 'chuck',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random Chuck Norris joke',
	),
	NCA\DefineCommand(
		command: 'cybor',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random cybor message',
	),
	NCA\DefineCommand(
		command: 'dwight',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random Dwight quote',
	),
	NCA\DefineCommand(
		command: 'fc',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random FC quote',
	),
	NCA\DefineCommand(
		command: 'homer',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random homer quote',
	),
	NCA\DefineCommand(
		command: 'pirates',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random Pirates of the Caribbean quote',
	),
	NCA\DefineCommand(
		command: 'compliment',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random compliment',
	),
	NCA\DefineCommand(
		command: 'fact',
		accessLevel: AccessLevel::Guest,
		description: 'Shows a random fact',
	)
]
class FunController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/beer.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/brain.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/chuck.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/cybor.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/dwight.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/fc.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/homer.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/pirates.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/compliment.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/fact.csv');
	}

	public function getFunItem(string $type, string $sender, ?int $number=null): InlineContent {
		$data = $this->db->table(Fun::getTable())
			->whereIn('type', explode(',', $type))
			->asObj(Fun::class);
		if ($number === null) {
			try {
				$row = $data->pickRandom();
			} catch (InvalidArgumentException) {
				$row = null;
			}
		} else {
			$row = $data[$number] ?? null;
		}

		if ($row === null) {
			return B::text('There is no item with that id.');
		}
		return $this->renderPlaceholders($row->content, $sender);
	}

	/**
	 * Fill the placeholders of a fun text
	 *
	 * @param string $msg    The stored text, as AoXML
	 * @param string $sender The character the text is for
	 */
	public function renderPlaceholders(string $msg, string $sender): InlineContent {
		$dmg = rand(100, 999);
		$cred = rand(10_000, 9_999_999);
		$msg = str_replace('*name*', $sender, $msg);
		$msg = str_replace('*dmg*', (string)$dmg, $msg);
		$msg = str_replace('*creds*', (string)$cred, $msg);

		return $this->inlineFunContent($msg);
	}

	/** The stored content of a fun row, which is AoXML, as inline content */
	public function inlineFunContent(string $content): InlineContent {
		return StoredText::display($this->markup, $content);
	}

	/**
	 * Split a text like "prof=doc What's up?" into its condition and the rest
	 *
	 * @param string $content The stored content of a fun row, as AoXML
	 *
	 * @return array{?array{string,string,string},string} Field, operator, and value of the
	 *                                                    condition, or null if there is none,
	 *                                                    and the text without the condition
	 */
	public static function splitCondition(string $content): array {
		$matches = Safe::pregMatch('/^(<pre>\s*)?([^\s<>=!&]+)(!=|=|&lt;|&gt;)([^\s<]*) (.*)$/s', $content);
		if (count($matches) !== 6) {
			return [null, $content];
		}
		return [
			[$matches[2], html_entity_decode($matches[3]), html_entity_decode($matches[4])],
			$matches[1] . $matches[5],
		];
	}

	/** Show a random funny line/quote/compliment, or a specific one given with &lt;num&gt; */
	#[
		NCA\HandlesCommand('beer'),
		NCA\HandlesCommand('brain'),
		NCA\HandlesCommand('chuck'),
		NCA\HandlesCommand('cybor'),
		NCA\HandlesCommand('dwight'),
		NCA\HandlesCommand('fc'),
		NCA\HandlesCommand('homer'),
		NCA\HandlesCommand('pirates'),
		NCA\HandlesCommand('compliment'),
		NCA\HandlesCommand('fact')
	]
	public function funCommand(CmdContext $context, ?int $num): void {
		$msg = $this->getFunItem(
			explode(' ', $context->message)[0],
			$context->char->name,
			$num
		);
		$context->reply($msg);
	}

	#[
		NCA\NewsTile(
			name: 'fun-compliment',
			description: 'Gives a random motivational compliment',
			example: '» You inspire be to do good things.'
		)
	]
	public function complimentTile(string $sender): Content {
		return B::text('» ', $this->getFunItem('compliment', $sender, null));
	}
}
