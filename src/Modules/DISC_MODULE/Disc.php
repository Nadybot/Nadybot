<?php declare(strict_types=1);

namespace Nadybot\Modules\DISC_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\{DBTable, Types\AOItem, Types\ItemLinkTrait};

/** An Instruction Disc and the Nano Crystal it turns into */
#[Table(name: 'discs', shared: Shared::Yes)]
class Disc extends DBTable implements AOItem {
	use ItemLinkTrait;

	/**
	 * @param ?string $school        The school of the nano, which says the Symbol Library and the Crystal Reflection Pattern to build it with: Combat, Medical, Protection, PSI or Space
	 * @param ?int    $compiled_id   The Compiled Algorithm the disc gives with the Symbol Library; null for a
	 *                               disc built in the alternative process, with a Prepared Program Crystal of no school
	 * @param ?int    $programmed_id The Programmed Photon Particle Emitter the Compiled Algorithm gives; null like $compiled_id
	 */
	public function __construct(
		#[PK] public int $disc_id,
		public int $crystal_id,
		public int $crystal_ql,
		public int $disc_ql,
		public string $disc_name,
		public string $crystal_name,
		public ?string $comment=null,
		public ?string $school=null,
		public ?int $compiled_id=null,
		public ?int $programmed_id=null,
	) {
	}

	public function getLowID(): int {
		return $this->disc_id;
	}

	public function getHighID(): int {
		return $this->disc_id;
	}

	public function getLowQL(): int {
		return $this->disc_ql;
	}

	public function getHighQL(): int {
		return $this->disc_ql;
	}

	public function getName(): string {
		return $this->disc_name;
	}

	public function getLink(?int $ql=null, ?string $text=null): string {
		$ql ??= $this->getQL();
		$text ??= $this->getName();
		return "<a href='itemref://{$this->getLowID()}/{$this->getHighID()}/{$ql}'>{$text}</a>";
	}

	public function crystalLink(): InlineContent {
		return B::item($this->crystal_id, $this->crystal_id, $this->crystal_ql, $this->crystal_name);
	}

	public function atQL(int $ql): static {
		$new = clone $this;
		$new->disc_ql = $ql;
		return $new;
	}

	public function getQL(): int {
		return $this->disc_ql;
	}

	public function setQL(int $ql): self {
		$this->disc_ql = $ql;
		return $this;
	}
}
