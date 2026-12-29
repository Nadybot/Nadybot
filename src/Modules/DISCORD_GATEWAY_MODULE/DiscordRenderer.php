<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Closure;
use Nadybot\Core\DBSchema\CmdCfg;
use Nadybot\Core\Modules\DISCORD\{DiscordChannel, DiscordChannelInvite, DiscordEmbed, DiscordScheduledEvent, Guild};
use SensitiveParameter;

/**
 * What the bot shows about Discord: servers, invites, events, embeds and slash-commands
 *
 * Nothing in here talks to Discord. Texts with Discord's own formatting are
 * converted by the caller.
 */
final class DiscordRenderer {
	/** A Discord server with its channels, the ones in a category as a section of their own */
	public static function guild(Guild $guild, bool $canLeave, bool $canJoin): SectionBuilder {
		$channels = $guild->channels;
		usort(
			$channels,
			static fn (DiscordChannel $a, DiscordChannel $b): int => ($a->position ?? 0) <=> ($b->position ?? 0)
		);

		/** @var list<InlineContent> */
		$topLevel = [];

		/** @var list<DiscordChannel> */
		$categories = [];

		/** @var array<string,list<string>> */
		$children = [];
		foreach ($channels as $channel) {
			$parentId = $channel->parent_id;
			if ($parentId !== null) {
				$children[$parentId] []= self::channel($channel);
			} elseif ($channel->type === DiscordChannel::GUILD_CATEGORY) {
				$categories []= $channel;
			} else {
				$topLevel []= B::strong(self::channel($channel));
			}
		}
		$section = B::section(B::text(
			$guild->name,
			$canLeave ? B::text(' [', B::cmd("discord leave {$guild->id}", 'kick bot'), ']') : null,
			$canJoin ? B::text(' [', B::cmd("discord join {$guild->id}", 'request invite'), ']') : null,
		));
		if (count($topLevel)) {
			$section->add(B::p(B::join($topLevel, B::br())));
		}
		foreach ($categories as $category) {
			$names = $children[$category->id] ?? ['<none>'];
			$section->add(B::section(self::channel($category), B::p(B::join($names, B::br()))));
		}
		return $section;
	}

	/** The name of a channel, with a symbol for its type */
	public static function channel(DiscordChannel $channel): string {
		$prefix = match ($channel->type) {
			DiscordChannel::GUILD_TEXT => '# ',
			DiscordChannel::GUILD_VOICE, DiscordChannel::GUILD_STAGE_VOICE => '< ',
			default => '',
		};
		return $prefix . ($channel->name ?? 'UNKNOWN');
	}

	/**
	 * The Discord servers one can request an invite for
	 *
	 * @param iterable<Guild> $guilds
	 */
	public static function serverChoice(iterable $guilds): WindowBuilder {
		$list = B::ul();
		foreach ($guilds as $guild) {
			$list->add(B::li(B::text(
				'[',
				B::cmd("discord join {$guild->id}", 'request invite'),
				'] ',
				B::strong($guild->name),
				" (ID {$guild->id})",
			)));
		}
		return B::window('Choose which Discord server to join')
			->add(B::section('Available Discord servers', $list));
	}

	/**
	 * All invites of all servers
	 *
	 * @param iterable<Guild>                              $guilds
	 * @param array<array-key,array<DiscordChannelInvite>> $invites    The invites by the ID of the server;
	 *                                                                 no entry if the bot may not see them
	 * @param array<array-key,string>                      $characters The character an invite is for, by its code
	 * @param ?string                                      $myId       The Discord ID of the bot
	 */
	public static function invites(iterable $guilds, array $invites, array $characters, ?string $myId): WindowBuilder {
		$sections = [];
		$numInvites = 0;
		foreach ($guilds as $guild) {
			$guildInvites = $invites[$guild->id] ?? null;
			if (!isset($guildInvites) || !count($guildInvites)) {
				$sections []= B::section($guild->name, B::p(isset($guildInvites) ? '<none>' : '<no access>'));
				continue;
			}
			$list = B::ul();
			foreach ($guildInvites as $invite) {
				$numInvites++;
				$character = $characters[$invite->code] ?? null;
				$list->add(B::li(B::text(
					isset($character)
						? B::text('for ', B::strong($character))
						: B::text('code ', B::strong($invite->code), ' [', self::inviteLink($invite, 'join'), ']'),
					isset($invite->expires_at)
						? B::text(' - expires ', B::datetime($invite->expires_at))
						: null,
					(isset($invite->inviter) && $invite->inviter->id !== $myId)
						? ' - created by ' . $invite->inviter->getName()
						: null,
				)));
			}
			$sections []= B::section($guild->name, $list);
		}
		return B::window("Discord invites ({$numInvites})")->add(...$sections);
	}

	/** A personal invite */
	public static function invite(DiscordChannelInvite $invite): WindowBuilder {
		$guildName = $invite->guild->name ?? 'Discord server';
		return B::window("Join {$guildName}")->add(
			B::section('Join Discord', B::p(
				'Use ',
				self::inviteLink($invite, 'this link'),
				" to join {$guildName}, or use the invite code ",
				B::strong($invite->code),
			)),
			B::section('Be careful', B::p(
				'Linking your Discord user with an AO character effectively '.
				'gives the Discord user the same rights. Do not give away your '.
				'personal invite code!'
			)),
		);
	}

	/**
	 * A scheduled event of a Discord server
	 *
	 * @param ?Content $description The description of the event, null if it has none
	 * @param ?string  $place       Where it takes place, null if unknown
	 * @param ?string  $creator     Who created it, null if unknown
	 */
	public static function event(
		DiscordScheduledEvent $event,
		?Content $description,
		?string $place,
		?string $creator,
	): SectionBuilder {
		$name = $event->name;
		if ($event->entity_type === DiscordScheduledEvent::TYPE_EXTERNAL) {
			$name .= ' (external)';
		}
		return B::section(
			$name,
			$description,
			B::dl()
				->addField('When', B::text(
					B::datetime($event->scheduled_start_time),
					isset($event->scheduled_end_time)
						? B::text(' - ', B::datetime($event->scheduled_end_time))
						: null,
				))
				->addField('Where', $place)
				->addField('Created by', $creator)
				->addField(
					'Attending',
					isset($event->user_count) ? B::count($event->user_count, 'person', 'people') : null,
				),
		);
	}

	/**
	 * Put the embeds of a Discord message below its text
	 *
	 * An embed with a title is a link to a window.
	 *
	 * @param ?Document                      $text   The text of the message, null if there is none
	 * @param iterable<DiscordEmbed>         $embeds
	 * @param Closure(string): Document      $format Converts a text of Discord
	 * @param Closure(string): InlineContent $inline Converts a text of Discord to inline content
	 * @param Closure(string): string        $plain  Converts a text of Discord to plain text
	 *
	 * @return ?Document null if there is nothing to show
	 */
	public static function message(?Document $text, iterable $embeds, Closure $format, Closure $inline, Closure $plain): ?Document {
		foreach ($embeds as $embed) {
			$blocks = [];
			if (isset($embed->description) && $embed->description !== '') {
				$blocks []= $format($embed->description);
			}
			foreach ($embed->fields ?? [] as $field) {
				$blocks []= B::section($inline($field->name), $format($field->value));
			}
			if (isset($embed->footer) && $embed->footer->text !== '') {
				$blocks []= B::footer($inline($embed->footer->text));
			}
			if (!isset($embed->title) || $embed->title === '') {
				if (count($blocks)) {
					$text = B::document($text, ...$blocks);
				}
				continue;
			}
			$title = $plain($embed->title);
			$window = B::window($title);
			if (isset($embed->url) && $embed->url !== '') {
				$window->add(B::p('Details ', B::url($embed->url, 'here')));
			}
			$link = $window->add(...$blocks)->link($title);
			$text = isset($text) ? B::append($text, B::br(), $link) : B::document($link);
		}
		return $text;
	}

	/** The question on Anarchy Online whether to link the character with a Discord user */
	public static function linkRequest(string $discordName, #[SensitiveParameter] string $token): Content {
		$window = B::window("Request to link your account with {$discordName}")->add(
			B::p(
				'The Discord user ',
				B::strong($discordName),
				' has requested to be linked with your game account. If you confirm the link, '.
				'that discord user will be linked with this account, be able to run the same '.
				'commands and have the same rights as you.',
				B::br(),
				"If you haven't requested this link, then ",
				B::red('reject'),
				' it!',
			),
			B::p(
				'[',
				B::cmd("extauth accept {$token}", 'Accept'),
				'] [',
				B::cmd("extauth reject {$token}", 'Reject'),
				']',
			),
		);
		return B::p('You have received a ', $window->link(), '.');
	}

	/**
	 * The commands that are exposed as slash-commands
	 *
	 * @param list<string> $commands
	 */
	public static function slashCommands(array $commands): WindowBuilder {
		$list = B::ul();
		foreach ($commands as $command) {
			$list->add(B::li(B::text(
				$command,
				' [',
				B::cmd("discord slash rem {$command}", 'remove'),
				']',
			)));
		}
		return B::window('Registered Slash-commands (' . count($commands) . ')')
			->add(B::section('Currently registered Slash-commands', $list));
	}

	/**
	 * The commands that can be exposed as slash-commands, by module
	 *
	 * @param list<CmdCfg> $commands
	 */
	public static function slashCommandChoice(array $commands): WindowBuilder {
		usort(
			$commands,
			static fn (CmdCfg $a, CmdCfg $b): int => [$a->module, $a->cmd] <=> [$b->module, $b->cmd]
		);
		$window = B::window('Pick from available commands (' . count($commands) . ')');
		$modules = [];
		foreach ($commands as $command) {
			$modules[$command->module] ??= B::ul();
			$modules[$command->module]->add(B::li(B::text(
				'[',
				B::cmd("discord slash add {$command->cmd}", 'add'),
				'] ',
				B::strong($command->cmd),
				": {$command->description}",
			)));
		}
		$isFirst = true;
		foreach ($modules as $module => $list) {
			$window->add($isFirst ? null : B::pagebreak(), B::section($module, $list));
			$isFirst = false;
		}
		return $window;
	}

	private static function inviteLink(DiscordChannelInvite $invite, string $label): InlineContent {
		return B::url("https://discord.gg/{$invite->code}", $label);
	}
}
