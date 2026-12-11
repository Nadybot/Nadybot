<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Filigree;

/**
 * The metal of a Filigree Ring, with its items and the factors of the
 * AO-Universe guide "Jewelry Creation"
 */
enum FiligreeMetal: string {
	/** @return array{int,int} low and high ID of the liquid metal */
	public function liquid(): array {
		return match ($this) {
			self::Silver => [150_913, 150_915],
			self::Gold => [151_371, 151_372],
			self::Platinum => [151_362, 151_361],
		};
	}

	/** @return array{int,int} low and high ID of the Filigree Wire */
	public function wire(): array {
		return match ($this) {
			self::Silver => [150_933, 150_932],
			self::Gold => [151_378, 151_368],
			self::Platinum => [151_359, 151_360],
		};
	}

	/** @return array{int,int} low and high ID of the Filigree Ring without a gem */
	public function ring(): array {
		return match ($this) {
			self::Silver => [151_367, 151_377],
			self::Gold => [151_376, 151_375],
			self::Platinum => [151_374, 151_373],
		};
	}

	/** Mechanical Engineering × QL of the liquid metal to draw the wire */
	public function wireMe(): float {
		return match ($this) {
			self::Silver => 4.5,
			self::Gold => 4.8,
			self::Platinum => 5.5,
		};
	}

	/** Mechanical Engineering × QL of the wire to make the ring */
	public function ringMe(): float {
		return match ($this) {
			self::Silver => 4.1,
			self::Gold => 4.8,
			self::Platinum => 5.5,
		};
	}

	/** Agility × QL of the wire to make the ring */
	public function ringAgi(): float {
		return match ($this) {
			self::Silver => 1.5,
			self::Gold => 1.65,
			self::Platinum => 1.8,
		};
	}

	/** Mechanical Engineering × QL of the ring to set the gem */
	public function setMe(): float {
		return match ($this) {
			self::Silver => 4.65,
			self::Gold => 4.72,
			self::Platinum => 5.5,
		};
	}

	/** Agility × QL of the ring to set the gem */
	public function setAgi(): float {
		return match ($this) {
			self::Silver => 1.72,
			self::Gold => 1.77,
			self::Platinum => 1.93,
		};
	}

	/** The share of the ring's QL the gem needs at least */
	public function gemShare(): float {
		return match ($this) {
			self::Silver, self::Gold => 0.8,
			self::Platinum => 0.85,
		};
	}

	case Silver = 'Silver';
	case Gold = 'Gold';
	case Platinum = 'Platinum';
}
