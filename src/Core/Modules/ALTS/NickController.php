<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\ALTS;

use AO\Markup\Build as B;
use Illuminate\Database\QueryException;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter as Param,
	CmdContext,
	DB,
	DBSchema\Nickname,
	Exceptions\UserException,
	ModuleInstance,
	Types\AccessLevel,
	Types\TemplateFormat,
};

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'nick',
		accessLevel: AccessLevel::Member,
		description: 'Nickname handling',
	),
]
class NickController extends ModuleInstance {
	/** How to display nicknames */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{nick}',
			'[{nick}]',
			'*{nick}',
			'<i>{nick}</i>',
			'<violet><i>{nick}</i></violet>',
			'{main} ({nick})',
			'{main} (<i>{nick}</i>)',
			'{main} (<violet>{nick}</violet>)',
		],
		exampleValues: [
			'nick' => 'Nickname',
			'main' => 'Mainname',
		],
		help: 'nick_format.aoxml',
	)]
	public string $nickFormat = '<i>{nick}</i>';

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private DB $db;

	/** @var array<string,string> */
	private array $nickNames = [];

	#[NCA\Setup]
	public function setup(): void {
		$this->cacheNicknames();
	}

	/** Sync nickname-cache */
	#[NCA\Timer(interval: '1hr')]
	public function reCacheNicknames(): void {
		$this->cacheNicknames();
	}

	/** Reload the nickname-cache from the database */
	public function cacheNicknames(): void {
		/** @psalm-suppress MixedPropertyTypeCoercion */
		$this->nickNames = $this->db->table(Nickname::getTable())
			->asObj(Nickname::class)
			/**
			 * @param array<string,string> $result
			 *
			 * @return array<string,string>
			 */
			->reduce(static function (array $result, Nickname $data): array {
				$result[$data->main] = $data->nick;
				return $result;
			}, []);
	}

	/** Get the nickname of $char's main or null if none set */
	public function getNickname(string $char): ?string {
		$main = $this->altsController->getMainOf($char);
		return $this->nickNames[$main] ?? null;
	}

	/**
	 * Set $nick to be the nickname of $char's main
	 *
	 * @throws QueryException on error
	 */
	public function setNickname(string $char, string $nick): bool {
		if (strlen($nick) > 25) {
			throw new UserException('Your nickname is not allowed to be longer than 25 characters.');
		}
		if (str_contains($nick, '<')) {
			throw new UserException('Your Nickname must not contain any HTML-tags.');
		}
		$main = $this->altsController->getMainOf($char);
		if ($this->db->table(Nickname::getTable())->whereIlike('nick', $nick)->exists()) {
			throw new UserException(B::format('The nickname <kbd>{nick}</kbd> is already in use.', nick: $nick));
		}
		$changeSuccess = $this->db->table(Nickname::getTable())
			->where('main', $main)
			->updateOrInsert(
				['main' => $main],
				['main' => $main, 'nick' => $nick]
			);
		if ($changeSuccess) {
			$this->nickNames[$main] = $nick;
		}
		return $changeSuccess;
	}

	/**
	 * Clear the nickname of $char's main
	 *
	 * @return bool true if removed, false if there was none
	 */
	public function clearNickname(string $char): bool {
		$main = $this->altsController->getMainOf($char);
		$nickDeleted = $this->db->table(Nickname::getTable())
			->where('main', $main)
			->delete() > 0;
		unset($this->nickNames[$main]);
		return $nickDeleted;
	}

	/** Move nickname to new main */
	#[NCA\HandlesEvent]
	public function moveNickname(AltNewMainEvent $event): void {
		$this->db->table(Nickname::getTable())
			->where('main', $event->alt)
			->update(['main' => $event->main]);
		$this->cacheNicknames();
	}

	/** Show your current nickname */
	#[NCA\HandlesCommand('nick')]
	public function nickCommand(CmdContext $context): void {
		$nickname = $this->getNickname($context->char->name);
		if (!isset($nickname)) {
			$context->reply(B::text("You haven't set a nickname yet."));
			return;
		}
		$context->reply(B::format('Your nickname is <strong>{nick}</strong>.', nick: $nickname));
	}

	/**
	 * Set your nickname
	 * Make sure to start with a capital letter if you prefer this
	 */
	#[NCA\Help\Prologue(
		"Your nickname is shown instead of your main character's name on several\n".
		"places of the bot:\n".
		"whois, alts, online-list, logon/logoff-message, join/leave-message\n\n".
		"In order to be able to distinguish between a real character name and a nickname,\n".
		'you can force a style on nicknames in the '.
		"<cmd command=\"settings change nick_format\">settings</cmd>.\n".
		"Keep in mind that nicknames can (and very likely will) collide with already\n".
		'existing names, but nicknames themselves are unique on a bot.'
	)]
	#[NCA\HandlesCommand('nick')]
	public function setNickCommand(
		CmdContext $context,
		#[Param\Str('set')] string $action,
		string $nick
	): void {
		if (!strlen($nick)) {
			$context->reply(B::format('Use {command} to delete your nickname.', command: B::syntax('nick erase')));
			return;
		}
		$oldNickname = $this->getNickname($context->char->name);
		if (isset($oldNickname) && strcasecmp($oldNickname, $nick) === 0) {
			$context->reply(B::error('Nickname unchanged.'));
			return;
		}
		if (!$this->setNickname($context->char->name, $nick)) {
			$context->reply(B::formatError('Unknown error changing your nickname to <kbd>{nick}</kbd>.', nick: $nick));
			return;
		}
		if (isset($oldNickname)) {
			$context->reply(B::formatSuccess('Your nickname was changed to <strong>{nick}</strong>.', nick: $nick));
			return;
		}
		$context->reply(B::formatSuccess('Your nickname was set to <strong>{nick}</strong>.', nick: $nick));
	}

	/** Clear your nickname */
	#[NCA\HandlesCommand('nick')]
	public function clearNickCommand(
		CmdContext $context,
		#[Param\Remove] string $action,
	): void {
		if (!$this->clearNickname($context->char->name)) {
			$context->reply(B::error("You don't have a nickname set."));
			return;
		}
		$context->reply(B::success('Nickname cleared.'));
	}
}
