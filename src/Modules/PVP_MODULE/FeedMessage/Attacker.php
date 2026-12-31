<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE\FeedMessage;

use AO\Markup\Build as B;
use Nadybot\Core\{StringableTrait, Types\Faction, Types\Profession};

class Attacker {
	use StringableTrait;

	/** @var array<string,null|string|int> */
	public const array EXAMPLE_TOKENS = [
		...AttackerOrg::EXAMPLE_TOKENS,

		'att-name' => 'Nady',
		'c-att-name' => '<strong>Nady</strong>',
		'att-level' => 220,
		'c-att-level' => '<strong>220</strong>',
		'att-ai-level' => 30,
		'c-att-ai-level' => '<green>30</green>',
		'att-prof' => 'Bureaucrat',
		'c-att-prof' => '<strong>Bureaucrat</strong>',
		'att-profession' => 'Bureaucrat',
		'c-att-profession' => '<strong>Bureaucrat</strong>',
		'att-org-rank' => 'Advisor',
		'c-att-org-rank' => '<strong>Advisor</strong>',
		'att-gender' => 'Female',
		'c-att-gender' => '<strong>Female</strong>',
		'att-breed' => 'Nano',
		'c-att-breed' => '<strong>Nano</strong>',
		'att-faction' => 'Clan',
		'c-att-faction' => '<clan>Clan</clan>',
	];

	public function __construct(
		public string $name,
		public ?int $character_id,
		public ?int $level,
		public ?int $ai_level,
		public ?Profession $profession,
		public ?string $org_rank,
		public ?string $gender,
		public ?string $breed,
		public ?Faction $faction,
		public ?AttackerOrg $org,
	) {
	}

	/** @return array<string,null|string|int|\AO\Markup\InlineContent> */
	public function getTokens(): array {
		$tokens = [
			'att-name' => $this->name,
			'c-att-name' => B::strong($this->name),
			'att-level' => $this->level,
			'c-att-level' => isset($this->level) ? B::strong($this->level) : null,
			'att-ai-level' => $this->ai_level,
			'c-att-ai-level' => isset($this->ai_level) ? B::green($this->ai_level) : null,
			'att-prof' => $this->profession?->value,
			'att-profession' => $this->profession?->value,
			'c-att-prof' => isset($this->profession) ? B::strong($this->profession->value) : null,
			'c-att-profession' => isset($this->profession) ? B::strong($this->profession->value) : null,
			'att-org-rank' => $this->org_rank,
			'c-att-org-rank' => isset($this->org_rank) ? B::strong($this->org_rank) : null,
			'att-gender' => $this->gender,
			'c-att-gender' => isset($this->gender) ? B::strong($this->gender) : null,
			'att-breed' => $this->breed,
			'c-att-breed' => isset($this->breed) ? B::strong($this->breed) : null,
			'att-faction' => $this->faction?->value,
			'c-att-faction' => $this->faction?->styled(),
		];
		if (isset($this->org)) {
			$tokens = array_merge($tokens, $this->org->getTokens());
		} else {
			$tokens['c-att-name'] = isset($this->faction)
				? $this->faction->styled($this->name)
				: B::style('unknown', $this->name);
		}
		return $tokens;
	}
}
