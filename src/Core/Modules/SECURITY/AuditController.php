<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SECURITY;

use function Safe\strtotime;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	CmdContext,
	Collection,
	DB,
	DBSchema\Audit,
	ModuleInstance,
	QueryBuilder,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Modules\WEBSERVER_MODULE\{
	ApiResponse,
};
use Safe\DateTimeImmutable;
use Safe\Exceptions\DatetimeException;

#[
	NCA\HasTests,
	NCA\Instance,
	NCA\DefineCommand(
		command: 'audit',
		accessLevel: AccessLevel::Admin,
		description: 'View security audit logs',
	),
]
class AuditController extends ModuleInstance {
	/** Log all security-relevant data */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::Superadmin)]
	public bool $auditEnabled = false;

	#[NCA\Inject]
	private DB $db;

	/**
	 * See the most recent audit entries in the database, optionally filtered
	 *
	 * The filter key can be any of 'action', 'actor', 'actee', 'before' or 'after'
	 */
	#[NCA\HandlesCommand('audit')]
	#[NCA\Help\Prologue('If you have enabled audit logging, you can query the data with this command.')]
	#[NCA\Help\Epilogue(
		"To navigate around the results, use <highlight>limit<end> and <highlight>offset<end>\n".
		"<tab><highlight><symbol>audit limit=200<end>\n".
		'<tab><highlight><symbol>audit limit=200 offset=1000<end>'
	)]
	#[NCA\Help\Example('<symbol>audit actor=Nady after=after=2020-08-20 before=before=2020-08-27')]
	#[NCA\Help\Example('<symbol>audit actor=Nady action=set-rank')]
	#[NCA\Help\Example('<symbol>audit actor=Nady action=set-rank after=last week')]
	#[NCA\Help\Example('<symbol>audit action=action=invite,join,leave after=2021-08-01 20:17:55 CEST')]
	public function auditListCommand(CmdContext $context, ?string $filter): void {
		if (!$this->auditEnabled) {
			$context->reply(B::format(
				'Security auditing is currently disabled. In order to enable it, use {command}.',
				command: B::cmd('settings save audit_enabled 1'),
			));
			return;
		}
		$query = $this->db->table(Audit::getTable())
			->orderByDesc('time')
			->orderByDesc('id');

		/** @var array<string,mixed> */
		$params = [];
		$error = $this->parseParams($query, $filter??'', $params);

		/** @var array<string,mixed> $params */
		if (isset($error)) {
			$context->reply($error);
			return;
		}
		$data = $query->asObj(Audit::class);
		if ($data->isEmpty()) {
			$context->reply(B::format('No audit data found.'));
			return;
		}

		$links = $this->getPrevNextLinks($data, $params);
		if ($data->count() > $params['limit']) {
			$data->pop();
		}
		$entries = B::ul();
		foreach ($data as $audit) {
			$entries->addItem(B::format(
				'{time} <strong>{actor}</strong>{actee} <strong>{action}</strong> {value}',
				// Audits need the seconds and the time zone, so this is not B::datetime()
				time: $audit->time->format('Y-m-d H:i:s e'),
				actor: $audit->actor,
				actee: isset($audit->actee) ? " -> {$audit->actee}" : null,
				action: $audit->action->value,
				value: $audit->value,
			));
		}
		$window = B::window("Audit entries ({$data->count()})")
			->add(B::section('Matching entries')->add($entries));
		$navigation = array_values(array_filter([$links->prev, $links->next]));
		if (count($navigation)) {
			$window->add(B::p(B::join(
				array_map(static fn (InlineContent $link): InlineContent => B::text('[', $link, ']'), $navigation),
				separator: ' ',
			)));
		}
		$context->reply($window->asDocument());
	}

	/** Query entries from the audit log */
	#[
		Http\Api('/audit'),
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
		Http\ApiResult(code: 200, class: 'Audit[]', desc: 'The audit log entries')
	]
	public function auditGetListEndpoint(Request $request): Response {
		$query = $this->db->table(Audit::getTable())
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

		return ApiResponse::create($query->asObjArr(Audit::class));
	}

	/**
	 * @param array<mixed> $params
	 *
	 * @return null|InlineContent An error message, or `null` if all parameters are valid
	 */
	protected function parseParams(QueryBuilder $query, string $args, array &$params): ?InlineContent {
		$keys = [
			'limit', 'offset', 'before', 'after', 'actor', 'actee', 'action',
		];
		$args = Safe::pregReplace("/,?\s+(" . implode('|', $keys) . ")\s*=?\s*/s", '&$1=', $args);
		parse_str($args, $params);
		$params['limit'] ??= '50';
		$limit = $params['limit'];
		if (!is_string($limit) || !ctype_digit($limit)) {
			return B::error(B::format('<kbd>limit</kbd> must be a number.'));
		}
		$query->limit((int)$limit + 1);

		$params['offset'] ??= '0';
		$offset = $params['offset'];
		if (!is_string($offset) || !ctype_digit($offset)) {
			return B::error(B::format('<kbd>offset</kbd> must be a number.'));
		}
		$query->offset((int)$offset);

		$before = $params['before']??null;
		if (isset($before) && is_string($before)) {
			try {
				$before = strtotime($before);
			} catch (DatetimeException) {
				return B::error(B::format('<kbd>before</kbd> must be a date and/or time.'));
			}
			$params['before'] = (new DateTimeImmutable())->setTimestamp($before)->format("Y-m-d\TH:i:s e");
			$query->where('time', '<=', $before);
		}

		$after = $params['after']??null;
		if (isset($after) && is_string($after)) {
			try {
				$after = strtotime($after);
			} catch (DatetimeException) {
				return B::error(B::format('<kbd>after</kbd> must be a date and/or time.'));
			}
			$params['after'] = (new DateTimeImmutable())->setTimestamp($after)->format("Y-m-d\TH:i:s e");
			$query->where('time', '>=', $after);
		}

		$actor = $params['actor']??null;
		if (isset($actor) && is_string($actor)) {
			$query->where('actor', Utils::normalizeCharacter($actor));
		}

		$actee = $params['actee']??null;
		if (isset($actee) && is_string($actee)) {
			$query->where('actee', Utils::normalizeCharacter($actee));
		}

		$action = $params['action']??null;
		if (isset($action) && is_string($action)) {
			$query->whereIn('action', Safe::pregSplit("/\s*,\s*/", strtolower($action)));
		}

		return null;
	}

	/**
	 * @param Collection<int,Audit> $data
	 * @param array<string,mixed>   $params
	 */
	protected function getPrevNextLinks(Collection $data, array $params): PrevNext {
		$result = new PrevNext();
		if ($params['offset'] > 0) {
			$prevParams = $params;
			$prevParams['offset'] = max(0, (int)$prevParams['offset'] - (int)$prevParams['limit']);
			$cmdArgs = implode(' ', array_map(
				static fn (string $k, int|string $v): string => "{$k}={$v}",
				array_keys($prevParams),
				array_values($prevParams)
			));
			$result->prev = B::cmd("audit {$cmdArgs}", '< prev');
		}
		if ($data->count() > (int)$params['limit']) {
			$nextParams = $params;
			assert(isset($nextParams['offset']));
			assert(is_int($nextParams['offset']));
			$nextParams['offset'] += (int)$nextParams['limit'];
			$cmdArgs = implode(' ', array_map(
				static fn (string $k, int|string $v): string => "{$k}={$v}",
				array_keys($nextParams),
				array_values($nextParams)
			));
			$result->next = B::cmd("audit {$cmdArgs}", 'next >');
		}
		return $result;
	}

	protected function addRangeLimits(Request $request, QueryBuilder $query): ?Response {
		$max = $request->getQueryParameter('max');
		if (!isset($max)) {
			return null;
		}
		if (!ctype_digit($max)) {
			return new Response(
				status: HttpStatus::UNPROCESSABLE_ENTITY,
				body: 'max is not an integer value'
			);
		}
		$query->where('id', '<=', $max);
		return null;
	}
}
