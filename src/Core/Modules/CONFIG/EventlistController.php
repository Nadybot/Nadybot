<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	DBSchema\EventCfg,
	ModuleInstance,
	Types\AccessLevel,
	Types\Status,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'eventlist',
		accessLevel: AccessLevel::Guild,
		description: 'Shows a list of all events on the bot',
		defaultStatus: Status::Enabled
	)
]
class EventlistController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/** Show a list of all events on the bot. Give &lt;event type&gt; to show only events matching a string */
	#[NCA\HandlesCommand('eventlist')]
	public function eventlistCommand(CmdContext $context, ?string $eventType): void {
		$query = $this->db->table(EventCfg::getTable())
			->select('type', 'description', 'module', 'file', 'status')
			->orderBy('type')
			->orderBy('module');
		if (isset($eventType)) {
			$query->whereIlike('type', "%{$eventType}%");
		}

		$data = $query->asObj(EventCfg::class);
		$count = $data->count();

		if ($count === 0) {
			$context->reply(B::error(B::format('No events of type <kbd>{type}</kbd> found.', type: $eventType ?? '')));
			return;
		}

		/** @var array<string,list<\AO\Markup\InlineContent>> */
		$types = [];
		foreach ($data as $row) {
			$types[$row->type] ??= [];
			$types[$row->type] []= B::format(
				'{on} {off} {module} ({status}){description}',
				on: B::cmd("config event {$row->type} {$row->file} enable all", 'ON'),
				off: B::cmd("config event {$row->type} {$row->file} disable all", 'OFF'),
				module: $row->module,
				status: ($row->status === Status::Enabled) ? B::on('Enabled') : B::off('Disabled'),
				description: ($row->description !== '') ? " - {$row->description}" : null,
			);
		}
		$window = B::window("Event List ({$count})");
		foreach ($types as $type => $lines) {
			$window->add(B::section($type)->add(B::p(B::join($lines, separator: B::br()))));
		}

		$context->reply($window->asDocument());
	}
}
