<?php declare(strict_types=1);

namespace Nadybot\Modules\GUILD_MODULE;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	CmdContext,
	DB,
	Events\OrgMsgChannelMsgEvent,
	ModuleInstance,
	ParamClass\PCharacter,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Modules\WEBSERVER_MODULE\ApiResponse;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/History'),
	NCA\DefineCommand(
		command: 'orghistory',
		accessLevel: AccessLevel::Guild,
		description: 'Shows the org history (invites and kicks and leaves) for a character',
	)
]
class OrgHistoryController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/** Show the last org actions (invite, kick, leave) */
	#[NCA\HandlesCommand('orghistory')]
	public function orgHistoryCommand(CmdContext $context, ?int $page): void {
		$page ??= 1;
		$pageSize = 40;

		$startingRecord = max(0, ($page - 1) * $pageSize);

		$data = $this->db->table(OrgHistory::getTable())
			->orderByDesc('time')
			->limit($pageSize)
			->offset($startingRecord)
			->asObj(OrgHistory::class);
		if ($data->count() === 0) {
			$context->reply(B::text('No org history has been recorded.'));
			return;
		}
		$list = B::ol($startingRecord + 1);
		foreach ($data as $row) {
			$list->addItem($this->formatOrgAction($row));
		}

		$context->reply(B::window('Org History')->add($list)->asDocument());
	}

	/** Show all actions (invite, kick, leave) performed on or by a character */
	#[NCA\HandlesCommand('orghistory')]
	public function orgHistoryPlayerCommand(CmdContext $context, PCharacter $char): void {
		$player = $char();
		$window = B::window("Org History for {$player}");

		foreach (['actee' => 'Actions on', 'actor' => 'Actions by'] as $column => $title) {
			$data = $this->db->table(OrgHistory::getTable())
				->whereIlike($column, $player)
				->orderByDesc('time')
				->asObj(OrgHistory::class);
			$list = B::ol();
			foreach ($data as $row) {
				$list->addItem($this->formatOrgAction($row));
			}
			$window->add(B::section("{$title} {$player} ({$data->count()})", $data->isEmpty() ? null : $list));
		}

		$context->reply($window->asDocument());
	}

	/** "Nady kicked Nadya. [Org] <date>" */
	public function formatOrgAction(OrgHistory $row): InlineContent {
		$time = isset($row->time) ? B::datetime($row->time) : 'Unknown time';
		return B::text(
			B::strong($row->actor),
			" {$row->action}",
			($row->action === 'left') ? null : B::text(' ', B::strong($row->actee)),
			". [{$row->organization}] ",
			$time,
		);
	}

	/** Capture Org Invite/Kick/Leave messages for orghistory */
	#[NCA\HandlesEvent]
	public function captureOrgMessagesEvent(OrgMsgChannelMsgEvent $eventObj): void {
		$message = $eventObj->message;
		if (
			count($arr = Safe::pregMatch('/^(?<actor>.+) just (?<action>left) your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(?<actor>.+) (?<action>kicked) (?<actee>.+) from your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(?<actor>.+) (?<action>invited) (?<actee>.+) to your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(?<actor>.+) (?<action>removed) inactive character (?<actee>.+) from your organization.$/', $message))
		) {
			$this->db->insert(new OrgHistory(
				actor: $arr['actor'] ?? '',
				actee: $arr['actee'] ?? '',
				action: $arr['action'] ?? '',
				organization: $this->db->getMyguild(),
				time: time(),
			));
		}
	}

	/** Query entries from the org history log */
	#[
		Http\Api('/org/history'),
		Http\GET,
		Http\QueryParam(name: 'limit', desc: 'No more than this amount of entries will be returned. Default is 50', type: 'integer'),
		Http\QueryParam(name: 'offset', desc: 'How many entries to skip before beginning to return entries', type: 'integer'),
		Http\QueryParam(name: 'actor', desc: 'Show only entries of this actor'),
		Http\QueryParam(name: 'actee', desc: 'Show only entries with this actee'),
		Http\QueryParam(name: 'action', desc: 'Show only entries with this action'),
		Http\QueryParam(name: 'before', desc: 'Show only entries from before the given timestamp', type: 'integer'),
		Http\QueryParam(name: 'after', desc: 'Show only entries from after the given timestamp', type: 'integer'),
		Http\AccessLevel(AccessLevel::Mod),
		Http\ApiTag('audit'),
		Http\ApiResult(code: 200, class: 'OrgHistory[]', desc: 'The org history log entries')
	]
	public function historyGetListEndpoint(Request $request): Response {
		$query = $this->db->table(OrgHistory::getTable())
			->orderByDesc('time')
			->orderByDesc('id');

		$limit = $request->getQueryParameter('limit')??'50';
		if (!ctype_digit($limit)) {
			return new Response(
				status: HttpStatus::UNPROCESSABLE_ENTITY,
				body: 'limit is not an integer value'
			);
		}
		$query->limit((int)$limit);

		$offset = $request->getQueryParameter('offset');
		if (isset($offset)) {
			if (!ctype_digit($offset)) {
				return new Response(
					status: HttpStatus::UNPROCESSABLE_ENTITY,
					body: 'offset is not an integer value'
				);
			}
			$query->offset((int)$offset);
		}

		$before = $request->getQueryParameter('before');
		if (isset($before)) {
			if (!ctype_digit($before)) {
				return new Response(
					status: HttpStatus::UNPROCESSABLE_ENTITY,
					body: 'before is not an integer value'
				);
			}
			$query->where('time', '<=', $before);
		}

		$after = $request->getQueryParameter('after');
		if (isset($after)) {
			if (!ctype_digit($after)) {
				return new Response(
					status: HttpStatus::UNPROCESSABLE_ENTITY,
					body: 'after is not an integer value'
				);
			}
			$query->where('time', '>=', $after);
		}

		$actor = $request->getQueryParameter('actor');
		if (isset($actor)) {
			$query->where('actor', Utils::normalizeCharacter($actor));
		}

		$actee = $request->getQueryParameter('actee');
		if (isset($actee)) {
			$query->where('actee', Utils::normalizeCharacter($actee));
		}

		$action = $request->getQueryParameter('action');
		if (isset($action)) {
			$query->where('action', strtolower($action));
		}

		return ApiResponse::create($query->asObjArr(OrgHistory::class));
	}
}
