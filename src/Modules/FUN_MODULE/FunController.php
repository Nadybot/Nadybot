<?php declare(strict_types=1);

namespace Nadybot\Modules\FUN_MODULE;

use AO\Markup\{Build as B, InlineContent};
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	ModuleInstance,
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

	public function getFunItem(string $type, string $sender, ?int $number=null): string {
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
			return 'There is no item with that id.';
		}
		return $this->renderPlaceholders($row->content, $sender);
	}

	public function renderPlaceholders(string $msg, string $sender): string {
		$dmg = rand(100, 999);
		$cred = rand(10_000, 9_999_999);
		$msg = str_replace('*name*', $sender, $msg);
		$msg = str_replace('*dmg*', (string)$dmg, $msg);
		$msg = str_replace('*creds*', (string)$cred, $msg);

		return $msg;
	}

	/**
	 * The stored content of a fun row as inline content
	 *
	 * Players write these rows themselves, so they can be plain text,
	 * BBML (the colour arts of the CSV files) or pasted game markup.
	 */
	public function inlineFunContent(string $content): InlineContent {
		if (str_starts_with($content, '<item')) {
			return $this->markup->inlineAoXml($content) ?? B::text(strip_tags($content));
		}
		return $this->markup->inlineBbml($content) ?? B::text(strip_tags($content));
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
	public function complimentTile(string $sender): string {
		$msg = '» ' . $this->getFunItem('compliment', $sender, null);
		return $msg;
	}
}
