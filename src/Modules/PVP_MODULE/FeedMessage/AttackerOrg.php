<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE\FeedMessage;

use Nadybot\Core\{StringableTrait, Types\Faction};

class AttackerOrg {
	use StringableTrait;

	/** @var array<string,null|string|int> */
	public const array EXAMPLE_TOKENS = [
		'att-org-name' => 'Team Rainbow',
		'c-att-org-name' => '<clan>Team Rainbow</clan>',
		'att-org' => 'Team Rainbow',
		'c-att-org' => '<clan>Team Rainbow</clan>',
		'att-org-faction' => 'Clan',
		'c-att-org-faction' => '<clan>Clan</clan>',
	];

	public function __construct(
		public string $name,
		public Faction $faction,
		public ?int $id,
	) {
	}

	/** @return array<string,null|string|int|\AO\Markup\InlineContent> */
	public function getTokens(): array {
		return [
			'att-org-name' => $this->name,
			'c-att-org-name' => $this->faction->styled($this->name),
			'att-org' => $this->name,
			'c-att-org' => $this->faction->styled($this->name),
			'att-org-faction' => $this->faction->value,
			'c-att-org-faction' => $this->faction->styled(),
		];
	}
}
