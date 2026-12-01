<?php declare(strict_types=1);

namespace Nadybot\Modules\GSP_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request, Response};
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\{PopupBuilder, TableBuilder};
use DateTimeZone;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	EventManager,
	Events\LogonEvent,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	MyOrg,
	Nadybot,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\MessageEmitter,
};
use Nadybot\Core\Attributes\ExposeToAI;
use Safe\DateTimeImmutable;
use Throwable;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'radio',
		accessLevel: AccessLevel::Guest,
		description: 'List what is currently playing on GridStream',
		alias: 'gsp'
	),
]
class GSPController extends ModuleInstance implements MessageEmitter {
	public const string GSP_URL = 'https://gsp.torontocast.stream/streaminfo/';

	/** Show on logon if there is a running GSP show */
	#[NCA\Setting\Boolean]
	public bool $gspShowLogon = true;

	/** 1 if a GSP show is currently running, otherwise 0 */
	protected int $showRunning = 0;

	/** The name of the currently running show or empty if none */
	protected string $showName = '';

	/** Location of the currently running show or empty if none */
	protected string $showLocation = '';
	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Inject]
	private Markup $markup;

	public function getChannelName(): string {
		return Source::SYSTEM . '(gsp)';
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->messageHub->registerMessageEmitter($this);
	}

	/** Check if a GSP show is running */
	#[NCA\Timer(interval: '1min')]
	public function announceIfShowRunning(): void {
		try {
			$client = $this->builder->build();

			$response = $client->request(new Request(self::GSP_URL));
			$body = $response->getBody()->buffer();
			$this->checkAndAnnounceIfShowStarted($response, $body);
		} catch (Throwable) {
		}
	}

	/** Create a message about the currently running GSP show */
	public function getNotificationMessage(): Content {
		return B::format(
			'GSP is now running <strong>{name}</strong>.'."\n".
			'Location: <strong>{location}</strong>.',
			name: $this->showName,
			location: $this->showLocation,
		);
	}

	/** Announce if a new show has just started */
	public function checkAndAnnounceIfShowStarted(Response $response, string $body): void {
		if ($response->getStatus() !== 200 || $body === '') {
			return;
		}
		try {
			$show = Hydrator::hydrateString(Show::class, $body);
		} catch (\Throwable) {
			return;
		}
		if (!$this->isAllShowInformationPresent($show)) {
			return;
		}
		if (!$show->live || !strlen($show->name) || !strlen($show->info)) {
			$show->live = 0;
		}
		if (!$this->hasShowInformationChanged($show)) {
			return;
		}

		$this->showRunning = $show->live;
		$this->showName = $show->name;
		$this->showLocation = $show->info;
		if (!$show->live) {
			$event = new GSPShowEndEvent(show: $show);
			$this->eventManager->dispatch($event);
			return;
		}
		$event = new GSPShowStartEvent(show: $show);
		$this->eventManager->dispatch($event);
		$r = new RoutableMessage(B::document(
			B::hr(),
			$this->getNotificationMessage(),
			B::hr(),
		));
		$r->prependPath(new Source(Source::SYSTEM, 'gsp'));
		$this->messageHub->handle($r);
	}

	/** Announce running shows on logon */
	#[NCA\HandlesEvent]
	public function gspShowLogonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (
			!$this->chatBot->isReady()
			|| !$this->myOrg->isMember($sender)
			|| !$this->gspShowLogon
			|| !$this->showRunning
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$msg = $this->getNotificationMessage();
		$this->chatBot->sendMassTell($msg, $sender);
	}

	/** Show what GridStream Productions is currently playing */
	#[NCA\HandlesCommand('radio')]
	public function radioCommand(CmdContext $context): void {
		$client = $this->builder->build();

		$response = $client->request(new Request(self::GSP_URL));
		$body = $response->getBody()->buffer();
		$msg = $this->renderPlaylist($response, $body);
		$context->reply($msg);
	}

	/**
	 * Convert GSP milliseconds into a human readable time like 6:53
	 *
	 * @param int $milliSecs The duration in milliseconds
	 *
	 * @return string The time in a format 6:53 or 0:05
	 */
	public function msToTime(int $milliSecs): string {
		if ($milliSecs < 3_600_000) {
			return Safe::pregReplace('/^0/', '', gmdate('i:s', (int)round($milliSecs/1_000)));
		}
		return gmdate('G:i:s', (int)round($milliSecs/1_000));
	}

	/** Render how players can tune into GSP */
	public function renderTuneIn(Show $show): ?PopupBuilder {
		if (!count($show->stream)) {
			return null;
		}

		/** @var list<int|string|InlineContent> */
		$streams = [];
		foreach ($show->stream as $stream) {
			if (count($streams)) {
				$streams []= "\n";
			}
			$streams []= B::text($stream->id.': ', B::client('/start '.$stream->url, 'tune in'));
		}
		return B::window('Choose your stream quality')
			->add(B::section('Available qualities')->add(B::text(...$streams)))
			->link('tune in');
	}

	/** Get a line describing what GSP is currently playing */
	public function getCurrentlyPlaying(Show $show, Song $song): Content {
		if (isset($song->duration) && $song->duration > 0) {
			$duration = $song->duration;
			$startTime = DateTimeImmutable::createFromFormat('Y-m-d*H:i:sT', $song->date)->setTimezone(new DateTimeZone('UTC'));
			$time = DateTimeImmutable::createFromFormat('Y-m-d*H:i:sT', $show->date)->setTimezone(new DateTimeZone('UTC'));
			$diff = $time->diff($startTime, true);
			$durationText = B::text(' [', $diff->format('%i:%S'), '/', $this->msToTime($duration), ']');
		} else {
			$durationText = null;
		}
		return B::format(
			'Currently playing on {show}: <strong>{artist}</strong> - <strong>{title}</strong>{duration}',
			show: ($show->live === 1 && $show->name) ? B::yellow($show->name) : 'GSP',
			artist: $song->artist,
			title: $song->title,
			duration: $durationText,
		);
	}

	/** Create a message with information about what's currently playing on GSP */
	public function renderPlaylist(Response $response, string $body): Content {
		if ($body === '' || $response->getStatus() !== 200) {
			return B::error(B::format('GSP seems to have problems with their service. Please try again later.'));
		}
		try {
			$show = Hydrator::hydrateString(Show::class, $body);
		} catch (\Throwable) {
			return B::error(B::format('GSP seems to have problems with their service. Please try again later.'));
		}
		if (!count($show->history)) {
			return B::format('GSP is currently not playing any music.');
		}
		$song = array_shift($show->history);
		$currentlyPlaying = $this->getCurrentlyPlaying($show, $song);

		$songTable = $this->getPlaylistInfos($show->history);
		$showInfos = $this->getShowInfos($show);
		$lastSongsWindow = B::window('Last played songs (all times in UTC)');
		if (isset($showInfos)) {
			$lastSongsWindow->add($showInfos);
		}
		$lastSongsWindow->add($songTable);

		/** @var list<string|InlineContent> */
		$message = [$currentlyPlaying, ' - ', $lastSongsWindow->link('last songs')];
		$tuneIn = $this->renderTuneIn($show);
		if (isset($tuneIn)) {
			$message []= ' - ';
			$message []= $tuneIn;
		}
		return B::document(...$message);
	}

	#[
		NCA\NewsTile(
			name: 'gsp-show',
			description: 'Show the currently running GSP show and location - if any',
			example: "<header2>GSP<end>\n".
				"<tab>GSP is now running <highlight>Shigy's odd end<end>. Location: <highlight>Borealis at the whompahs<end>."
		)
	]
	public function gspShowTile(string $sender): ?string {
		if (!$this->showRunning) {
			return null;
		}
		return '<header2>GSP<end>' . "\n" . '<tab>' . $this->markup->bbml($this->getNotificationMessage())[0];
	}

	#[
		NCA\NewsTile(
			name: 'gsp',
			description: "Show what's currently playing on GSP.\n".
				"If there's a show, it also shows which one and its location.",
			example: "<header2>GSP<end>\n".
				"<tab>Currently playing on <yellow>The Odd End /w DJ Shigy<end>: <highlight>Molly Hatchet<end> - <highlight>Whiskey Man<end> [2:50/3:41]\n".
				"<tab>Current show: <highlight>The Odd End /w DJ Shigy<end>\n".
				'<tab>Location: <highlight>Borealis west of the wompahs (AO)<end>'
		)
	]
	public function gspTile(string $sender): ?string {
		try {
			$client = $this->builder->build();

			$response = $client->request(new Request(self::GSP_URL));
			$body = $response->getBody()->buffer();
			$msg = $this->renderForGspTile($response, $body);
		} catch (Throwable) {
			return null;
		}
		$tile = $this->markup->bbml($msg)[0];
		return '<header2>GSP<end>' . "\n" . '<tab>' . str_replace("\n", "\n<tab>", $tile);
	}

	public function renderForGspTile(Response $response, string $body): Content {
		if ($body === '') {
			throw new Exception('No content received');
		}
		if ($response->getStatus() !== 200) {
			throw new Exception('Received a ' . $response->getStatus() . '.');
		}
		try {
			$show = Hydrator::hydrateString(Show::class, $body);
		} catch (\Throwable) {
			return B::error(B::format('GSP seems to have problems with their service. Please try again later.'));
		}
		if (!count($show->history)) {
			return B::error(B::format('GSP is currently not playing any music.'));
		}
		$song = array_shift($show->history);
		$currentlyPlaying = $this->getCurrentlyPlaying($show, $song);
		$showInfos = $this->getShowInfos($show);
		return isset($showInfos)
			? B::document($currentlyPlaying, "\n", $showInfos)
			: B::document($currentlyPlaying);
	}

	/**
	 * Get what's currently playing on GridStreamProductions (GSP), the Anarchy Online radio
	 *
	 * @return string|Show Either an error message, or detail information about the current show
	 */
	#[ExposeToAI('get_gsp_show')]
	public function getShow(): string|Show {
		$client = $this->builder->build();

		$response = $client->request(new Request(self::GSP_URL));
		if ($response->getStatus() !== 200) {
			return 'GSP seems to have problems with their service. Please try again later.';
		}
		$body = $response->getBody()->buffer();
		if ($body === '') {
			return 'GSP seems to have problems with their service. Please try again later.';
		}
		try {
			$show = Hydrator::hydrateString(Show::class, $body);
		} catch (\Throwable $e) {
			return 'GSP seems to have problems with their service. Please try again later.';
		}
		if (!count($show->history)) {
			return 'GSP is currently not playing any music.';
		}

		return $show;
	}

	/** Test if all needed data for the current show is present and valid */
	protected function isAllShowInformationPresent(Show $show): bool {
		return isset($show->live, $show->name, $show->info);
	}

	/** Check if the GSP changed to live, changed name or location */
	protected function hasShowInformationChanged(Show $show): bool {
		$informationChanged = $show->live !== $this->showRunning
			|| $show->name !== $this->showName
			|| $show->info !== $this->showLocation;
		return $informationChanged;
	}

	/**
	 * Get a table of the songs played before the current one
	 *
	 * @param iterable<Song> $history The history (playlist) as an array of songs
	 */
	protected function getPlaylistInfos(iterable $history): TableBuilder {
		$table = B::table()->addHeaderRow('Time', 'Song');
		foreach ($history as $song) {
			$time = DateTimeImmutable::createFromFormat(
				'Y-m-d*H:i:sT',
				$song->date,
				new DateTimeZone('UTC')
			);

			/** @var list<string|InlineContent> */
			$songInfo = [B::strong($song->artist), ' - ', $song->title];
			$duration = $song->duration;
			if (isset($duration) && $duration > 0) {
				$songInfo = [
					...$songInfo,
					' [',
					$this->msToTime($duration),
					']',
				];
			}
			$table->addRow($time->format('H:i:s'), B::text(...$songInfo));
		}
		return $table;
	}

	/** Get information about the currently running GSP show */
	protected function getShowInfos(Show $show): ?InlineContent {
		if ($show->live !== 1 || !strlen($show->name)) {
			return null;
		}

		/** @var list<string|InlineContent> */
		$showInfo = ['Current show: ', B::strong($show->name)];
		if (strlen($show->info)) {
			$showInfo []= "\n";
			$showInfo []= 'Location: ';
			$showInfo []= B::strong($show->info);
		}
		return B::text(...$showInfo);
	}
}
