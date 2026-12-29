<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use DateTimeImmutable;
use Nadybot\Core\DBSchema\CmdCfg;
use Nadybot\Core\Modules\DISCORD\{
	DiscordChannel,
	DiscordChannelInvite,
	DiscordEmbed,
	DiscordEmbedField,
	DiscordEmbedFooter,
	DiscordScheduledEvent,
	DiscordUser,
	Guild,
};
use Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordRenderer;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(DiscordRenderer::class)]
class DiscordRendererTest extends TestCase {
	#[Test]
	public function aServerShowsItsChannelsByPositionAndCategory(): void {
		$guild = self::guild('1', 'Nady & Co', [
			new DiscordChannel(id: '14', type: DiscordChannel::GUILD_TEXT, position: 5, name: 'second', parent_id: '13'),
			new DiscordChannel(id: '15', type: DiscordChannel::GUILD_VOICE, position: 4, name: 'first', parent_id: '13'),
			new DiscordChannel(id: '13', type: DiscordChannel::GUILD_CATEGORY, position: 3, name: 'Org'),
			new DiscordChannel(id: '16', type: DiscordChannel::GUILD_CATEGORY, position: 6, name: 'Empty'),
			new DiscordChannel(id: '12', type: DiscordChannel::GUILD_VOICE, position: 2, name: 'talk'),
			new DiscordChannel(id: '11', type: DiscordChannel::GUILD_TEXT, position: 1, name: 'chat'),
		]);
		$xml = self::render(DiscordRenderer::guild($guild, canLeave: true, canJoin: false));
		$this->assertStringContainsString('Nady &amp; Co [<cmd label="kick bot">discord leave 1</cmd>]', $xml);
		$this->assertStringNotContainsString('request invite', $xml);
		$this->assertMatchesRegularExpression('/<strong># chat<\/strong>\s*<strong>&lt; talk<\/strong>/', $xml);
		$this->assertMatchesRegularExpression('/<section title="Org">\s*&lt; first\s*# second\s*<\/section>/', $xml);
		$this->assertMatchesRegularExpression('/<section title="Empty">\s*&lt;none&gt;\s*<\/section>/', $xml);
	}

	#[Test]
	public function theServerChoiceRequestsAnInviteThatExists(): void {
		$xml = self::render(DiscordRenderer::serverChoice([self::guild('7', 'Rainbow')])->asDocument());
		$this->assertStringContainsString('[<cmd label="request invite">discord join 7</cmd>] <strong>Rainbow</strong> (ID 7)', $xml);
	}

	#[Test]
	public function invitesAreListedPerServer(): void {
		$channel = new DiscordChannel(id: '1', type: DiscordChannel::GUILD_TEXT);
		$xml = self::render(DiscordRenderer::invites(
			guilds: [self::guild('1', 'One'), self::guild('2', 'Two'), self::guild('3', 'Three')],
			invites: [
				'1' => [
					new DiscordChannelInvite(
						code: 'abc',
						channel: $channel,
						inviter: self::user('99'),
						expires_at: new DateTimeImmutable('@1800000000'),
					),
					new DiscordChannelInvite(code: 'def', channel: $channel, inviter: self::user('5')),
				],
				'2' => [],
			],
			characters: ['abc' => 'Nady'],
			myId: '99',
		)->asDocument());
		$this->assertStringContainsString('title="Discord invites (2)"', $xml);
		$this->assertStringContainsString('<li>for <strong>Nady</strong> - expires <datetime value="2027-01-15T08:00:00Z"/></li>', $xml);
		$this->assertMatchesRegularExpression(
			'#<li>code <strong>def</strong> \[<url href="https://discord.gg/def">join</url>\] - created by user5</li>#',
			$xml
		);
		$this->assertMatchesRegularExpression('/<section title="Two">\s*&lt;none&gt;/', $xml);
		$this->assertMatchesRegularExpression('/<section title="Three">\s*&lt;no access&gt;/', $xml);
	}

	#[Test]
	public function anInviteShowsLinkAndCode(): void {
		$xml = self::render(DiscordRenderer::invite(new DiscordChannelInvite(
			code: 'abc',
			channel: new DiscordChannel(id: '1', type: DiscordChannel::GUILD_TEXT),
			guild: self::guild('1', 'Nady & Co'),
		))->asDocument());
		$this->assertStringContainsString('title="Join Nady &amp; Co"', $xml);
		$this->assertStringContainsString('<url href="https://discord.gg/abc">this link</url> to join Nady &amp; Co', $xml);
		$this->assertStringContainsString('invite code <strong>abc</strong>', $xml);
	}

	#[Test]
	public function anEventShowsOnlyWhatIsKnown(): void {
		$event = new DiscordScheduledEvent(
			id: '1',
			guild_id: '1',
			name: 'Raid',
			privacy_level: 2,
			status: 1,
			entity_type: DiscordScheduledEvent::TYPE_EXTERNAL,
			scheduled_start_time: new DateTimeImmutable('@1800000000'),
			scheduled_end_time: new DateTimeImmutable('@1800003600'),
			user_count: 1,
		);
		$xml = self::render(DiscordRenderer::event($event, B::p(B::i('Bring food')), 'Pandemonium', null));
		$this->assertStringContainsString('title="Raid (external)"', $xml);
		$this->assertStringContainsString('<i>Bring food</i>', $xml);
		$this->assertStringContainsString(
			'<dd><datetime value="2027-01-15T08:00:00Z"/> - <datetime value="2027-01-15T09:00:00Z"/></dd>',
			$xml
		);
		$this->assertStringContainsString('<dt>Where</dt><dd>Pandemonium</dd>', $xml);
		$this->assertStringContainsString('<dt>Attending</dt><dd>1 person</dd>', $xml);
		$this->assertStringNotContainsString('Created by', $xml);
	}

	#[Test]
	public function embedsWithATitleAreWindowsBelowTheText(): void {
		$embed = new DiscordEmbed(
			title: 'Patch notes',
			description: 'All new',
			url: 'https://example.com/?a=1&b=2',
			footer: new DiscordEmbedFooter('The team'),
			fields: [new DiscordEmbedField('Fixed', 'Bugs')],
		);
		$xml = self::message(B::document('Hello'), [$embed]);
		$this->assertMatchesRegularExpression('#Hello\n<popup[^>]*>Patch notes</popup>#', $xml);
		$this->assertStringContainsString('Details <url href="https://example.com/?a=1&amp;b=2">here</url>', $xml);
		$this->assertStringContainsString('All new', $xml);
		$this->assertMatchesRegularExpression('#<section title="Fixed">\s*Bugs\s*</section>#', $xml);
		$this->assertStringContainsString('<footer>The team</footer>', $xml);
		$this->assertMatchesRegularExpression('#^<aoxml[^>]*>\s*<popup|^<popup#', self::message(null, [$embed]));
	}

	#[Test]
	public function embedsWithoutATitleAreShownInTheMessage(): void {
		$xml = self::message(null, [new DiscordEmbed(description: 'All new')]);
		$this->assertStringContainsString('All new', $xml);
		$this->assertStringNotContainsString('<popup', $xml);
		$this->assertSame('', self::message(null, [new DiscordEmbed()]));
	}

	#[Test]
	public function aLinkRequestCanBeAcceptedAndRejected(): void {
		$xml = self::render(DiscordRenderer::linkRequest('Nady<3', 'ABC'));
		$this->assertStringContainsString('You have received a <popup', $xml);
		$this->assertStringContainsString('<strong>Nady&lt;3</strong>', $xml);
		$this->assertStringContainsString('<cmd label="Accept">extauth accept ABC</cmd>', $xml);
		$this->assertStringContainsString('<cmd label="Reject">extauth reject ABC</cmd>', $xml);
	}

	#[Test]
	public function slashCommandsCanBeAddedAndRemoved(): void {
		$xml = self::render(DiscordRenderer::slashCommands(['alts', 'online'])->asDocument());
		$this->assertStringContainsString('title="Registered Slash-commands (2)"', $xml);
		$this->assertStringContainsString('<li>alts [<cmd label="remove">discord slash rem alts</cmd>]</li>', $xml);

		$xml = self::render(DiscordRenderer::slashCommandChoice([
			self::command('RAID_MODULE', 'raid'),
			self::command('ALTS', 'nick'),
			self::command('ALTS', 'alts'),
		])->asDocument());
		$this->assertStringContainsString('title="Pick from available commands (3)"', $xml);
		$this->assertMatchesRegularExpression('/ALTS.*add alts.*add nick.*<pagebreak\/>.*RAID_MODULE.*add raid/s', $xml);
		$this->assertSame(1, substr_count($xml, '<pagebreak/>'));
		$this->assertStringContainsString('</cmd>] <strong>raid</strong>: About raid</li>', $xml);
	}

	private static function command(string $module, string $cmd): CmdCfg {
		return new CmdCfg(module: $module, cmdevent: 'cmd', file: '', cmd: $cmd, description: "About {$cmd}");
	}

	/** @param list<DiscordEmbed> $embeds */
	private static function message(?Document $text, array $embeds): string {
		$message = DiscordRenderer::message(
			text: $text,
			embeds: $embeds,
			format: static fn (string $text): Document => B::document($text),
			inline: static fn (string $text): InlineContent => B::text($text),
			plain: static fn (string $text): string => $text,
		);
		return isset($message) ? self::render($message) : '';
	}

	private static function user(string $id): DiscordUser {
		return new DiscordUser(id: $id, username: "user{$id}", discriminator: '0');
	}

	/** @param list<DiscordChannel> $channels */
	private static function guild(string $id, string $name, array $channels=[]): Guild {
		$guild = (new \ReflectionClass(Guild::class))->newInstanceWithoutConstructor();
		$guild->id = $id;
		$guild->name = $name;
		$guild->channels = $channels;
		return $guild;
	}

	private static function render(Content $content): string {
		return trim((new AoXmlSerializer())->export(
			B::document($content),
			new RenderContext(new ArrayPlaceholderProvider([]))
		));
	}
}
