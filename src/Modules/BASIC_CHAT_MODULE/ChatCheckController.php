<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
};
use Nadybot\Modules\ONLINE_MODULE\Online;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'check',
		accessLevel: AccessLevel::Guest,
		description: 'Checks who of the raidgroup is in the area',
	)
]
class ChatCheckController extends ModuleInstance {
	public const string CHANNEL_TYPE = 'priv';
	#[NCA\Inject]
	private DB $db;

	/** Checks who in the private channel is in the area */
	#[NCA\HandlesCommand('check')]
	public function checkAllCommand(CmdContext $context): void {
		$data = $this->db->table(Online::getTable())
			->where('added_by', $this->db->getBotname())
			->where('channel_type', self::CHANNEL_TYPE)
			->select('name')
			->pluckStrings('name');
		$content = '';
		if ($data->count() === 0) {
			$context->reply(B::text("There's no one to check online."));
			return;
		}
		foreach ($data as $name) {
			$content .= " \\n /assist {$name}";
		}

		$window = B::window('Check Players In Vicinity')
			->add(B::p(B::client("/text Assisting All: {$content}", 'Check Players')));
		$context->reply($window->asDocument());
	}
}
