<?php declare(strict_types=1);

namespace Nadybot\Modules\SKILLS_MODULE;

use AO\Markup\{Build as B, Document};
use AO\Markup\Builder\SectionBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	ParamClass\PItem,
	Types\AccessLevel,
	Util,
};
use Nadybot\Modules\ITEMS_MODULE\{
	AODBEntry,
	ItemSearchResult,
	ItemsController,
};

/**
 * @author Tyrence (RK2)
 * @author Nadyita
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Weapons'),
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'aggdef',
		accessLevel: AccessLevel::Guest,
		description: 'Agg/Def: Calculates weapon inits for your Agg/Def bar',
	),
	NCA\DefineCommand(
		command: 'aimshot',
		accessLevel: AccessLevel::Guest,
		description: 'Aim Shot: Calculates Aimed Shot',
		alias: ['as', 'aimedshot'],
	),
	NCA\DefineCommand(
		command: 'nanoinit',
		accessLevel: AccessLevel::Guest,
		description: 'Nanoinit: Calculates Nano Init',
	),
	NCA\DefineCommand(
		command: 'fullauto',
		accessLevel: AccessLevel::Guest,
		description: 'Fullauto: Calculates Full Auto recharge',
	),
	NCA\DefineCommand(
		command: 'burst',
		accessLevel: AccessLevel::Guest,
		description: 'Burst: Calculates Burst',
	),
	NCA\DefineCommand(
		command: 'fling',
		accessLevel: AccessLevel::Guest,
		description: 'Fling: Calculates Fling',
	),
	NCA\DefineCommand(
		command: 'mafist',
		accessLevel: AccessLevel::Guest,
		description: 'MA Fist: Calculates your fist speed',
	),
	NCA\DefineCommand(
		command: 'dimach',
		accessLevel: AccessLevel::Guest,
		description: 'Dimach: Calculates dimach facts',
	),
	NCA\DefineCommand(
		command: 'brawl',
		accessLevel: AccessLevel::Guest,
		description: 'Brawl: Calculates brawl facts',
	),
	NCA\DefineCommand(
		command: 'fastattack',
		accessLevel: AccessLevel::Guest,
		description: 'Fastattack: Calculates Fast Attack recharge',
	),
	NCA\DefineCommand(
		command: 'weapon',
		accessLevel: AccessLevel::Guest,
		description: 'Shows weapon info (skill cap specials recycle and aggdef positions)',
		alias: ['specials', 'inits'],
	)
]
class SkillsController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	/** Find out where to set your aggdef slider to be 1/1 */
	#[NCA\HandlesCommand('aggdef')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack time of <strong>1.2</strong> seconds and a recharge time of <strong>1.5</strong> seconds.\n".
		"Your melee/ranged init is <strong>1200</strong>:\n".
		'<cmd show="tell">aggdef 1.2 1.5 1200</cmd></indent>'
	)]
	public function aggdefCommand(CmdContext $context, float $attackTime, float $rechargeTime, int $initValue): void {
		$context->reply($this->getAggDefOutput($attackTime, $rechargeTime, $initValue));
	}

	public function getAggDefOutput(float $AttTim, float $RechT, int $InitS): Document {
		if ($InitS < 1_200) {
			$AttCalc	= round(((($AttTim - ($InitS / 600)) - 1)/0.02) + 87.5, 2);
			$RechCalc	= round(((($RechT - ($InitS / 300)) - 1)/0.02) + 87.5, 2);
		} else {
			$InitSk = $InitS - 1_200;
			$AttCalc = round(((($AttTim - (1_200/600) - ($InitSk / 600 / 3)) - 1)/0.02) + 87.5, 2);
			$RechCalc = round(((($RechT - (1_200/300) - ($InitSk / 300 / 3)) - 1)/0.02) + 87.5, 2);
		}

		if ($AttCalc < $RechCalc) {
			$InitResult = $RechCalc;
		} else {
			$InitResult = $AttCalc;
		}
		if ($InitResult < 0) {
			$InitResult = 0;
		} elseif ($InitResult > 100) {
			$InitResult = 100;
		}

		$initsFullAgg = $this->getInitsNeededFullAgg($AttTim, $RechT);
		$initsNeutral = $this->getInitsNeededNeutral($AttTim, $RechT);
		$initsFullDef = $this->getInitsNeededFullDef($AttTim, $RechT);

		$percent = (int)round($InitResult, 0);
		$cells = (int)round($InitResult * 8 / 100, 0);
		$sliderValue = (int)round($InitResult * 2 - 100, 0);

		return B::window('Agg/Def Results')->add(
			B::dl()
				->add(
					B::dt('Attack')->add(B::dd($AttTim, unit: 'second(s)')),
					B::dt('Recharge')->add(B::dd($RechT, unit: 'second(s)')),
					B::dt('Init Skill')->add(B::dd($InitS)),
				),
			B::p(
				'You must set your AGG bar at ',
				B::strong("{$percent}% ({$cells})"),
				' to wield your weapon at ',
				B::strong('1/1'),
				'.',
				B::br(),
				'(',
				B::skill(51, 'Agg/def-Slider'),
				' should read ',
				B::strong($sliderValue),
				').'
			),
			B::section('Init needed for max speed at')->add(
				B::dl()
					->add(
						B::dt('Full Agg (100%)')->add(B::dd($initsFullAgg, unit: 'inits')),
						B::dt('Neutral (87.5%)')->add(B::dd($initsNeutral, unit: 'inits')),
						B::dt('Full Def (0%)')->add(B::dd($initsFullDef, unit: 'inits')),
					),
			),
			B::slider(
				pos: $InitResult,
				left: "{$initsFullDef} DEF",
				right: "AGG {$initsFullAgg}",
				marker: "You: {$InitS}",
			),
			B::p(
				'Note that at the neutral position (87.5%), your attack and recharge '.
				'time will match that of the weapon you are using.'
			),
			B::footer(B::text(
				'Based upon a RINGBOT module made by NoGoal(RK2)',
				B::br(),
				'Modified for Budabot by Healnjoo and Nadyita',
			)),
		)->asDocument();
	}

	public function getInitsForPercent(float $percent, float $attackTime, float $rechargeTime): int {
		$initAttack   = ($attackTime   - ($percent - 87.5) / 50 - 1) * 600;
		$initRecharge = ($rechargeTime - ($percent - 87.5) / 50 - 1) * 300;

		if ($initAttack > 1_200) {
			$initAttack = ($attackTime - ($percent - 37.5) / 50 - 2) * 1_800 + 1_200;
		}
		if ($initRecharge > 1_200) {
			$initRecharge = ($rechargeTime - ($percent - 37.5) / 50 - 4) * 900 + 1_200;
		}
		return (int)round(max(max($initAttack, $initRecharge), 0), 0);
	}

	public function getInitsNeededFullAgg(float $attackTime, float $rechargeTime): int {
		return $this->getInitsForPercent(100, $attackTime, $rechargeTime);
	}

	public function getInitsNeededNeutral(float $attackTime, float $rechargeTime): int {
		return $this->getInitsForPercent(87.5, $attackTime, $rechargeTime);
	}

	public function getInitsNeededFullDef(float $attackTime, float $rechargeTime): int {
		return $this->getInitsForPercent(0, $attackTime, $rechargeTime);
	}

	/** Calculate your aimed shot recharge */
	#[NCA\HandlesCommand('aimshot')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack time of <strong>1.2</strong> seconds and a recharge time of <strong>1.5</strong> seconds.\n".
		"You have <strong>1200</strong> Aimed Shot skill:\n".
		'<cmd show="tell">aimshot 1.2 1.5 1200</cmd></indent>'
	)]
	public function aimshotCommand(CmdContext $context, float $attackTime, float $rechargeTime, int $aimedShot): void {
		$stats = SARechargeInfo::fromAimedShot($aimedShot, $attackTime, $rechargeTime);

		$ASMultiplier	= (int)round($aimedShot / 95, 0);

		$context->reply(
			B::window('Aimed Shot Results')->add(
				B::dl()
					->add(
						B::dt('Attack')->add(B::dd($attackTime, unit: 'second(s)')),
						B::dt('Recharge')->add(B::dd($rechargeTime, unit: 'second(s)')),
						B::dt('Aimed Shot')->add(B::dd($aimedShot)),
						B::dt('Aimed Shot Multiplier')->add(B::dd("1-{$ASMultiplier}x")),
						B::dt('Aimed Shot Recharge')->add(
							B::dd($stats->currentRechargeTime, unit: 'seconds')
						),
					),
				B::p(
					'With your weapon, your Aimed Shot recharge will cap at ',
					B::strong($stats->hardCapTime),
					's.',
					B::br(),
					'You need ',
					B::strong($stats->skillToCap),
					' Aimed Shot skill to cap your recharge.'
				),
			)->asDocument()
		);
	}

	/** Calculate your brawl recharge and damage */
	#[NCA\HandlesCommand('brawl')]
	public function brawlCommand(CmdContext $context, int $brawlSkill): void {
		$skillList  = [1, 1_000, 1_001, 2_000, 2_001, 3_000];
		$minList	= [1,  100,  101,  170,  171,  235];
		$maxList	= [2,  500,  501,  850,  851, 1_145];
		$critList	= [3,  500,  501,  600,  601,  725];

		if ($brawlSkill < 1_001) {
			$i = 0;
		} elseif ($brawlSkill < 2_001) {
			$i = 2;
		} else {
			$i = 4;
		}

		$minDamage  = Util::interpolate($skillList[$i], $skillList[($i+1)], $minList[$i], $minList[($i+1)], $brawlSkill);
		$maxDamage  = Util::interpolate($skillList[$i], $skillList[($i+1)], $maxList[$i], $maxList[($i+1)], $brawlSkill);
		$critBonus = Util::interpolate($skillList[$i], $skillList[($i+1)], $critList[$i], $critList[($i+1)], $brawlSkill);
		$stunChance = '20%';
		$stunNote = null;
		if ($brawlSkill < 1_000) {
			$stunChance = '10%';
			$stunNote = '(will become 20% above 1000 brawl skill)';
		}
		$stunDuration = '4s';
		$durationNote = null;
		if ($brawlSkill < 2_001) {
			$stunDuration = '3s';
			$durationNote = '(will become 4s above 2001 brawl skill)';
		}

		$context->reply(
			B::window('Brawl Results')->add(
				B::dl()
					->add(
						B::dt('Brawl Skill')->add(B::dd($brawlSkill)),
						B::dt('Brawl recharge')->add(B::dd(15, unit: 'seconds (constant)')),
						B::dt('Damage')->add(
							B::dd(B::text($minDamage, '-', $maxDamage), note: "({$critBonus})")
						),
						B::dt('Stun chance')->add(
							isset($stunNote) ? B::dd($stunChance, note: $stunNote) : B::dd($stunChance)
						),
						B::dt('Stun duration')->add(
							isset($durationNote) ? B::dd($stunDuration, note: $durationNote) : B::dd($stunDuration)
						),
					),
				B::footer('by Imoutochan, RK1'),
			)->asDocument()
		);
	}

	/** Calculate your burst recharge */
	#[NCA\HandlesCommand('burst')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack time of <strong>1.2</strong> seconds and a recharge time of <strong>1.5</strong> seconds.\n".
		"Your weapon has a Burst Delay of <strong>1600</strong>.\n".
		"You have <strong>900</strong> Burst skill.\n".
		'<cmd>burst 1.2 1.5 1600 900</cmd></indent>'.
		'<i>Your Burst Delay value (1600) can be found by using the '.
		'<cmd label="specials">help specials</cmd> command or on '.
		'<url href="http://www.auno.org">auno.org</url> as Burst Cycle.</i>'
	)]
	public function burstCommand(CmdContext $context, float $attackTime, float $rechargeTime, int $burstDelay, int $burstSkill): void {
		$stats = SARechargeInfo::fromBurst($burstSkill, $attackTime, $rechargeTime, $burstDelay);

		$context->reply(
			B::window('Burst Results')->add(
				B::dl()
					->add(
						B::dt('Attack')->add(B::dd($attackTime, unit: 'second(s)')),
						B::dt('Recharge')->add(B::dd($rechargeTime, unit: 'second(s)')),
						B::dt('Burst Delay')->add(B::dd($burstDelay)),
						B::dt('Burst Skill')->add(B::dd($burstSkill)),
						B::dt('Your burst recharge')->add(
							B::dd($stats->currentRechargeTime, unit: 's')
						),
					),
				B::p(
					'You need ',
					B::strong($stats->skillToCap),
					' burst skill to cap your recharge at the minimum of ',
					B::strong($stats->hardCapTime),
					's.'
				),
			)->asDocument()
		);
	}

	/** Calculate your dimach recharge and damage */
	#[NCA\HandlesCommand('dimach')]
	public function dimachCommand(CmdContext $context, int $dimachSkill): void {
		$skillList	        = [1, 1_000, 1_001, 2_000, 2_001, 3_000];
		$generalDamageList	= [1, 2_000, 2_001, 2_500, 2_501, 2_850];
		$maRechargeList  	= [1_800, 1_800, 1_188,  600,  600,  300];
		$maDamageList	    = [1, 2_000, 2_001, 2_340, 2_341, 2_550];
		$shadeRechargeList  = [300,  300,  300,  300,  240,  200];
		$shadeDamageList	= [1,  920,  921, 1_872, 1_873, 2_750];
		$shadeHPDrainList	= [70,   70,   70,   75,   75,   80];
		$keeperHealList     = [1, 3_000, 3_001, 10_500, 10_501, 15_000];

		if ($dimachSkill < 1_001) {
			$i = 0;
		} elseif ($dimachSkill < 2_001) {
			$i = 2;
		} else {
			$i = 4;
		}

		$maDamage = Util::interpolate($skillList[$i], $skillList[($i+1)], $maDamageList[$i], $maDamageList[($i+1)], $dimachSkill);
		$maDimachRecharge = Util::interpolate($skillList[$i], $skillList[($i+1)], $maRechargeList[$i], $maRechargeList[($i+1)], $dimachSkill);
		$keeperHeal = Util::interpolate($skillList[$i], $skillList[($i+1)], $keeperHealList[$i], $keeperHealList[($i+1)], $dimachSkill);
		$shadeDamage = Util::interpolate($skillList[$i], $skillList[($i+1)], $shadeDamageList[$i], $shadeDamageList[($i+1)], $dimachSkill);
		$shadeHPDrainPercent = Util::interpolate($skillList[$i], $skillList[($i+1)], $shadeHPDrainList[$i], $shadeHPDrainList[($i+1)], $dimachSkill);
		$shadeDimacheRecharge = Util::interpolate($skillList[$i], $skillList[($i+1)], $shadeRechargeList[$i], $shadeRechargeList[($i+1)], $dimachSkill);
		$damageOthers = Util::interpolate($skillList[$i], $skillList[($i+1)], $generalDamageList[$i], $generalDamageList[($i+1)], $dimachSkill);

		$context->reply($this->getDimachResult(
			$dimachSkill,
			$maDamage,
			$maDimachRecharge,
			$keeperHeal,
			$shadeDamage,
			$shadeHPDrainPercent,
			$shadeDimacheRecharge,
			$damageOthers,
		));
	}

	public function getDimachResult(
		int $dimachSkill,
		int $maDamage,
		int $maRecharge,
		int $keeperHeal,
		int $shadeDamage,
		int $shadeHPDrainPercent,
		int $shadeRecharge,
		int $damageOthers,
	): Document {
		return B::window('Dimach Results')->add(
			B::dl(B::dt('Dimach Skill')->add(B::dd($dimachSkill))),
			B::section('Martial Artist')->add(
				B::dl()
					->add(
						B::dt('Damage')->add(B::dd($maDamage, note: '(1)')),
						B::dt('Recharge')->add(B::dd(B::duration($maRecharge))),
					),
			),
			B::section('Keeper')->add(
				B::dl()
					->add(
						B::dt('Self heal')->add(B::dd($keeperHeal, unit: 'HP')),
						B::dt('Recharge')->add(B::dd('5 mins', unit: '(constant)')),
					),
			),
			B::section('Shade')->add(
				B::dl()
					->add(
						B::dt('Damage')->add(B::dd($shadeDamage, note: '(1)')),
						B::dt('HP drain')->add(B::dd($shadeHPDrainPercent, unit: '%')),
						B::dt('Recharge')->add(B::dd(B::duration($shadeRecharge))),
					),
			),
			B::section('All other professions')->add(
				B::dl()
					->add(
						B::dt('Damage')->add(B::dd($damageOthers, note: '(1)')),
						B::dt('Recharge')->add(B::dd('30 mins', unit: '(constant)')),
					),
			),
			B::footer('by Imoutochan, RK1'),
		)->asDocument();
	}

	/** Calculate your fast attack recharge */
	#[NCA\HandlesCommand('fastattack')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack time of <strong>1.2</strong> seconds.\n".
		"You have <strong>900</strong> Fast Attack skill:\n".
		'<cmd show="tell">fastattack 1.2 900</cmd></indent>'
	)]
	public function fastAttackCommand(CmdContext $context, float $attackTime, int $fastAttack): void {
		$stats = SARechargeInfo::fromFastAttack($fastAttack, $attackTime);

		$context->reply(
			B::window('Fast Attack Results')->add(
				B::dl()
					->add(
						B::dt('Attack')->add(B::dd($attackTime, unit: 's')),
						B::dt('Fast Attack')->add(B::dd($fastAttack)),
						B::dt('Your Recharge')->add(
							B::dd($stats->currentRechargeTime, unit: 's')
						),
					),
				B::p(
					'You need ',
					B::strong($stats->skillToCap),
					' Fast Attack Skill to cap your fast attack at ',
					B::strong($stats->hardCapTime),
					's.',
					B::br(),
					'Every 100 points in Fast Attack skill less than this ',
					'will increase the recharge by 1s.'
				),
			)->asDocument()
		);
	}

	/** Calculate your fling shot recharge */
	#[NCA\HandlesCommand('fling')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack of <strong>1.2</strong> seconds.\n".
		"You have <strong>900</strong> Fling skill.\n".
		'<cmd show="tell">fling 1.2 900</cmd></indent>'
	)]
	public function flingShotCommand(CmdContext $context, float $attackTime, int $flingShot): void {
		$stats = SARechargeInfo::fromFlingShot($flingShot, $attackTime);

		$context->reply(
			B::window('Fling Results')->add(
				B::dl()
					->add(
						B::dt('Attack')->add(B::dd($attackTime, unit: 's')),
						B::dt('Fling Shot')->add(B::dd($flingShot)),
						B::dt('Your Recharge')->add(
							B::dd($stats->currentRechargeTime, unit: 's')
						),
					),
				B::p(
					'You need ',
					B::strong($stats->skillToCap),
					' Fling Shot skill to cap your fling at ',
					B::strong($stats->hardCapTime),
					's.'
				),
			)->asDocument()
		);
	}

	/** Calculate your full auto recharge */
	#[NCA\HandlesCommand('fullauto')]
	#[NCA\Help\Epilogue(
		'If you are lazy, just use'.
		'<indent><syntax>weapon <param>drop weapon into chat</param></syntax></indent>'.
		'Example:'.
		'<indent>'.
		"Your weapon has an attack and recharge time of <strong>1</strong> second\n".
		"and a Full Auto recharge value of <strong>5000</strong>.\n".
		"You have <strong>1200</strong> Full Auto skill:\n".
		'<cmd>fullauto 1 1 5000 1200</cmd></indent>'.
		'<i>Your Full Auto recharge value (5000) can be found by using the '.
		'<cmd label="weapon">help weapon</cmd> command or on '.
		'<url href="http://www.auno.org">auno.org</url> as FullAuto Cycle.</i>'
	)]
	public function fullAutoCommand(CmdContext $context, float $attackTime, float $rechargeTime, int $faRecharge, int $faSkill): void {
		$stats = SARechargeInfo::fromFullAuto($faSkill, $attackTime, $rechargeTime, $faRecharge);

		$maxBullets = 5 + (int)floor($faSkill / 100);

		$context->reply(
			B::window('Full Auto Results')->add(
				B::dl()
					->add(
						B::dt('Weapon Attack')->add(B::dd($attackTime, unit: 's')),
						B::dt('Weapon Recharge')->add(B::dd($rechargeTime, unit: 's')),
						B::dt('Full Auto Recharge value')->add(B::dd($faRecharge)),
						B::dt('FA Skill')->add(B::dd($faSkill)),
						B::dt('Your Full Auto recharge')->add(
							B::dd($stats->currentRechargeTime, unit: 's')
						),
					),
				B::p(
					'Your Full Auto can fire a maximum of ',
					B::strong($maxBullets),
					' bullets.',
					B::br(),
					'Full Auto recharge always caps at ',
					B::strong($stats->hardCapTime),
					's.',
					B::br(),
					'You will need at least ',
					B::strong($stats->skillToCap),
					' Full Auto skill to cap your recharge.'
				),
				B::p(
					'From ',
					B::strong('0 to 10.0K'),
					' damage, the bullet damage is unchanged.',
					B::br(),
					'From ',
					B::strong('10K to 11.5K'),
					' damage, each bullet damage is halved.',
					B::br(),
					'From ',
					B::strong('11K to 15.0K'),
					' damage, each bullet damage is halved again.',
					B::br(),
					B::strong('15K'),
					' is the damage cap.'
				),
			)->asDocument()
		);
	}

	/** Calculate the damage of your fist attacks */
	#[NCA\HandlesCommand('mafist')]
	public function maFistCommand(CmdContext $context, int $maSkill): void {
		// MA templates
		$skillList =     [1,    200,   1_000,   1_001,   2_000,   2_001,   3_000];

		$maMinList =     [4,     45,    125,    130,    220,    225,    450];
		$maMaxList =     [8,     75,    400,    405,    830,    831,   1_300];
		$maCritList =    [3,     50,    500,    501,    560,    561,    800];
		$maFistSpeed =   [1.15,    1.2,   1.25,   1.30,   1.35,   1.45,   1.50];
		$maAOID =        [211_352, 211_353, 211_354, 211_357, 211_358, 211_363, 211_364];

		$shadeMinList =  [3,     25,     55,     56,    130, 131,    280];
		$shadeMaxList =  [5,     60,    258,    259,    682, 683,    890];
		$shadeCritList = [3,     50,    250,    251,    275, 276,    300];
		$shadeAOID =     [211_349, 211_350, 211_351, 211_359, 211_360, 211_365, 211_366];

		$otherMinList =  [3,     25,     65,     66,    140,    204,    300];
		$otherMaxList =  [5,     60,    280,    281,    715,    831,    990];
		$otherCritList = [3,     50,    500,    501,    605,    605,    630];
		$otherAOID =     [43_712, 144_745,  43_713, 211_355, 211_356, 211_361, 211_362];

		if ($maSkill < 200) {
			$i = 0;
		} elseif ($maSkill < 1_001) {
			$i = 1;
		} elseif ($maSkill < 2_001) {
			$i = 3;
		} else {
			$i = 5;
		}

		$aoidQL = ((int)ceil($maSkill / 2) - 1) % 500 + 1;

		$fistQL = min(1_500, (int)round($maSkill / 2, 0));
		$speed = $this->fistSpeedForQL($fistQL);

		$trimmedMaSkill = min(3_000, $maSkill);

		// @mago-expect analysis:possibly-invalid-operand
		$maSpeed = round((($trimmedMaSkill - $skillList[$i]) * ($maFistSpeed[($i + 1)] - $maFistSpeed[$i])) / ($skillList[($i + 1)] - $skillList[$i]) + $maFistSpeed[$i], 2);

		$range = [$skillList[$i], $skillList[($i + 1)], $trimmedMaSkill];

		$window = B::window('Martial Arts Results')
			->add(
				B::dl(B::dt('MA Skill')->add(B::dd($maSkill))),
				$this->fistSection('Martial Artist', $i, $aoidQL, $range, $maMinList, $maMaxList, $maCritList, $maAOID, $maSpeed),
				$this->fistSection('Shade', $i, $aoidQL, $range, $shadeMinList, $shadeMaxList, $shadeCritList, $shadeAOID, $speed),
				$this->fistSection('All other professions', $i, $aoidQL, $range, $otherMinList, $otherMaxList, $otherCritList, $otherAOID, $speed),
			);
		$context->reply($window->asDocument());
	}

	/** The speed of a fist of the given quality level */
	public function fistSpeedForQL(int $fistQL): float {
		if ($fistQL <= 200) {
			$speed = 1.25;
		} elseif ($fistQL <= 500) {
			$speed = 1.25 + (0.2 * (($fistQL - 200) / 300));
		} elseif ($fistQL <= 1_000) {
			$speed = 1.45 + (0.2 * (($fistQL - 500) / 500));
		} else {
			$speed = 1.65 + (0.2 * (($fistQL - 1_000) / 500));
		}
		return round($speed, 2);
	}

	/** Calculate the effective casting time of a nano */
	#[
		NCA\HandlesCommand('nanoinit'),
		NCA\Help\Example(
			command: 'nanoinit 3.72 400',
			description: 'Casting Volcanic Eruption with 400 nano init'
		)
	]
	public function nanoInitCommand(CmdContext $context, float $castingTime, int $initSkill): void {
		$castingTimeReduction = $this->calcAttackTimeReduction($initSkill);
		$effectiveCastingTime = $castingTime - $castingTimeReduction;

		$barSetting = $this->calcBarSetting($effectiveCastingTime);
		if ($barSetting < 0) {
			$barSetting = 0;
		}
		if ($barSetting > 100) {
			$barSetting = 100;
		}

		$fullAggInits = $this->calcInits($castingTime - 1);
		$neutralInits = $this->calcInits($castingTime);
		$fulldefInits = $this->calcInits($castingTime + 1);

		$percent = (int)round($barSetting, 0);
		$cells = number_format(round($barSetting * 8 / 100, 2), 2);
		$sliderValue = (int)round($barSetting * 2 - 100, 0);

		$context->reply(
			B::window('Nano Init Results')->add(
				B::dl()
					->add(
						B::dt('Attack')->add(B::dd($castingTime, unit: 'second(s)')),
						B::dt('Init Skill')->add(B::dd($initSkill)),
						B::dt('Def/Agg')->add(B::dd($percent . '%')),
					),
				B::p(
					'You must set your AGG bar at ',
					B::strong("{$percent}% ({$cells})"),
					' to instacast your nano.',
					B::br(),
					'(',
					B::skill(51, 'Agg/def-Slider'),
					' should read ',
					B::strong($sliderValue),
					').'
				),
				B::section('Init needed to instacast at')->add(
					B::dl()
						->add(
							B::dt('Full Agg (100%)')->add(B::dd($fullAggInits, unit: 'inits')),
							B::dt('Neutral (87.5%)')->add(B::dd($neutralInits, unit: 'inits')),
							B::dt('Full Def (0%)')->add(B::dd($fulldefInits, unit: 'inits')),
						),
				),
				B::slider(
					pos: $barSetting,
					left: "{$fulldefInits} DEF",
					right: "AGG {$fullAggInits}",
					marker: "You: {$initSkill}",
				),
				B::section('Current casting times')->add(
					B::dl()
						->add(
							B::dt('Full Agg (100%)')->add(
								B::dd(number_format(round(max(0, $effectiveCastingTime - 1), 1), 1), unit: 's')
							),
							B::dt('Neutral (87.5%)')->add(
								B::dd(number_format(round(max(0, $effectiveCastingTime), 1), 1), unit: 's')
							),
							B::dt('Full Def (0%)')->add(
								B::dd(number_format(round(max(0, $effectiveCastingTime + 1), 1), 1), unit: 's')
							),
						),
				),
			)->asDocument()
		);
	}

	/**
	 * See weapon info, including how much skills you need to cap your weapon specials
	 * and attack speed at different aggdef positions
	 */
	#[NCA\HandlesCommand('weapon')]
	#[NCA\Help\Example("weapon <a href='itemref://30190/30190/300'>Perfected Diamondine Kick Pistol</a>")]
	public function weaponCommandWithDrop(CmdContext $context, PItem $item): void {
		$this->weaponCommand($context, $item->highID, $item->ql);
	}

	/**
	 * See weapon info, including how much skills you need to cap your weapon specials
	 * and attack speed at different aggdef positions
	 */
	#[NCA\HandlesCommand('weapon')]
	#[NCA\Help\Example('weapon 245605 140')]
	public function weaponCommand(CmdContext $context, int $highid, int $ql): void {
		// this is a hack since Worn Soft Pepper Pistol has its high and low ids reversed in-game
		// there may be others
		$row = $this->itemsController->getByIDs($highid)
			->where('lowql', '<=', $ql)
			->where('highql', '>=', $ql)
			->uasort(static function (AODBEntry $i1, AODBEntry $i2) use ($highid): int {
				return ($i1->highid === $highid) ? 1 : 2;
			})->first();

		if ($row === null) {
			$context->reply(B::formatError('Item does not exist in the items database.'));
			return;
		}

		$lowAttributes = $this->db->table(WeaponAttribute::getTable())
			->where('id', $row->lowid)
			->firstObj(WeaponAttribute::class);

		$highAttributes = $this->db->table(WeaponAttribute::getTable())
			->where('id', $row->highid)
			->firstObj(WeaponAttribute::class);

		if ($lowAttributes === null || $highAttributes === null) {
			$context->reply(B::formatError('Could not find any weapon info for this item.'));
			return;
		}

		$context->reply($this->getWeaponInfo(
			$row,
			$lowAttributes,
			$highAttributes,
			$ql,
		));
	}

	/** Render the weapon info window for the given weapon at $ql */
	public function getWeaponInfo(
		AODBEntry $row,
		WeaponAttribute $lowAttributes,
		WeaponAttribute $highAttributes,
		int $ql,
	): Document {
		$attackTime = Util::interpolate($row->lowql, $row->highql, $lowAttributes->attack_time, $highAttributes->attack_time, $ql);
		$rechargeTime = Util::interpolate($row->lowql, $row->highql, $lowAttributes->recharge_time, $highAttributes->recharge_time, $ql);
		$rechargeTime /= 100;
		$attackTime /= 100;

		$window = B::window("Weapon Info for {$row->name}")->add(
			B::section('Stats')->add(
				B::dl()
					->add(
						B::dt('Item')->add(
							B::dd(B::item($row->lowid, $row->highid, $ql, $row->getNameAtQL($ql)))
						),
						B::dt('Attack')->add(B::dd(number_format($attackTime, 2), unit: 's')),
						B::dt('Recharge')->add(B::dd(number_format($rechargeTime, 2), unit: 's')),
					),
			),
			B::section('Agg/Def')->add(...$this->getInitDisplay($attackTime, $rechargeTime)),
		);

		$found = false;
		if (isset($highAttributes->full_auto, $lowAttributes->full_auto)) {
			$fullAutoRecharge = Util::interpolate($row->lowql, $row->highql, $lowAttributes->full_auto, $highAttributes->full_auto, $ql);
			$stats = SARechargeInfo::fromFullAuto(0, $attackTime, $rechargeTime, $fullAutoRecharge);
			$window->add(
				B::section('Full Auto')->add(
					B::p(
						'You need ',
						B::strong($stats->skillToCap),
						' Full Auto skill to cap your recharge at ',
						B::strong($stats->hardCapTime),
						's.'
					)
				)
			);
			$found = true;
		}
		if (isset($highAttributes->burst, $lowAttributes->burst)) {
			$burstRecharge = Util::interpolate($row->lowql, $row->highql, $lowAttributes->burst, $highAttributes->burst, $ql);
			$stats = SARechargeInfo::fromBurst(0, $attackTime, $rechargeTime, $burstRecharge);
			$window->add(
				B::section('Burst')->add(
					B::p(
						'You need ',
						B::strong($stats->skillToCap),
						' Burst skill to cap your recharge at ',
						B::strong($stats->hardCapTime),
						's.'
					)
				)
			);
			$found = true;
		}
		if ($highAttributes->fling_shot) {
			$stats = SARechargeInfo::fromFlingShot(0, $attackTime);
			$window->add(
				B::section('Fling Shot')->add(
					B::p(
						'You need ',
						B::strong($stats->skillToCap),
						' Fling Shot skill to cap your recharge at ',
						B::strong($stats->hardCapTime),
						's.'
					)
				)
			);
			$found = true;
		}
		if ($highAttributes->fast_attack) {
			$stats = SARechargeInfo::fromFastAttack(0, $attackTime);
			$window->add(
				B::section('Fast Attack')->add(
					B::p(
						'You need ',
						B::strong($stats->skillToCap),
						' Fast Attack skill to cap your recharge at ',
						B::strong($stats->hardCapTime),
						's.'
					)
				)
			);
			$found = true;
		}
		if ($highAttributes->aimed_shot) {
			$stats = SARechargeInfo::fromAimedShot(0, $attackTime, $rechargeTime);
			$window->add(
				B::section('Aimed Shot')->add(
					B::p(
						'You need ',
						B::strong($stats->skillToCap),
						' Aimed Shot skill to cap your recharge at ',
						B::strong($stats->hardCapTime),
						's.'
					)
				)
			);
			$found = true;
		}
		if ($highAttributes->brawl) {
			$window->add(
				B::section('Brawl')->add(
					B::p(
						'This weapon supports 1 brawl attack every ',
						B::strong('15s'),
						' (constant).'
					)
				)
			);
			$found = true;
		}
		if ($highAttributes->sneak_attack) {
			$window->add(
				B::section('Sneak Attack')->add(
					B::p(
						'This weapon supports sneak attacks.',
						B::br(),
						'The recharge depends solely on your Sneak Attack Skill:',
						B::br(),
						'40 - (Sneak Attack skill) / 150'
					)
				)
			);
			$found = true;
		}

		if (!$found) {
			$window->add(
				B::p('There are no specials on this weapon that could be calculated.')
			);
		}

		$window->add(
			B::footer(B::text(
				'Rewritten by Nadyita (RK5)',
				B::br(),
				'Specials recharge fixes by Conci (RK5), Keex-1 (RK5), Keltias (RK5), ',
				'TinkeringIdiot, Tradias (RK5)',
			))
		);
		return $window->asDocument();
	}

	/**
	 * See weapon info, including how much skills you need to cap your weapon specials
	 * and attack speed at different aggdef positions
	 */
	#[NCA\HandlesCommand('weapon')]
	#[NCA\Help\Example('weapon perf diamondine')]
	#[NCA\Help\Example('weapon 144 nippy')]
	public function weaponSearchCommand(
		CmdContext $context,
		?int $ql,
		#[NCA\Parameter\NonNumberStr] string $search
	): void {
		$data = $this->itemsController->findItemsFromLocal($search, $ql);

		/** @var array<int,bool> */
		$kept = [];
		$data = array_values(
			array_filter(
				$data,
				function (ItemSearchResult $item) use ($ql, &$kept): bool {
					if (isset($ql) && ($ql < $item->lowql || $ql > $item->highql)) {
						return false;
					}
					if (isset($kept[$item->lowid])) {
						return false;
					}
					if (!$this->db->table(WeaponAttribute::getTable())
							->where('id', $item->lowid)
							->orWhere('id', $item->highid)
							->exists()
					) {
						return false;
					}
					$kept[$item->lowid] = true;
					return true;
				}
			)
		);
		if (count($data) === 0) {
			if ($ql !== null) {
				$context->reply(B::formatError(
					'No QL {ql} items found matching {search}.',
					ql: B::strong($ql),
					search: B::kbd($search),
				));
			} else {
				$context->reply(B::formatError(
					'No items found matching {search}.',
					search: B::kbd($search),
				));
			}
			return;
		}
		if (count($data) === 1) {
			$this->weaponCommand($context, $data[0]->lowid, $ql ?? $data[0]->ql);
			return;
		}

		$window = B::window('Weapons (' . count($data) . ')')
			->add(B::section("Weapons matching {$search}")->add(
				B::ul()->add(...$this->getWeaponChoices($data, $ql)),
			));
		$context->reply($window->asDocument());
	}

	public function calcAttackTimeReduction(int $initSkill): float {
		if ($initSkill > 1_200) {
			$highRecharge = $initSkill - 1_200;
			$attackTimeReduction = ($highRecharge / 600) + 6;
		} else {
			$attackTimeReduction = $initSkill / 200;
		}

		return $attackTimeReduction;
	}

	public function calcBarSetting(float $effectiveAttackTime): float {
		if ($effectiveAttackTime < 0) {
			return 87.5 + (87.5 * $effectiveAttackTime);
		} elseif ($effectiveAttackTime > 0) {
			return 87.5 + (12 * $effectiveAttackTime);
		}
		return 87.5;
	}

	public function calcInits(float $attackTime): float {
		if ($attackTime < 0) {
			return 0;
		} elseif ($attackTime < 6) {
			return round($attackTime * 200, 2);
		}
		return round(1_200 + ($attackTime - 6) * 600, 2);
	}

	/**
	 * One `<slider>` per 10% step of the agg/def scale, full agg on top
	 *
	 * @return list<\AO\Markup\Content>
	 */
	public function getInitDisplay(float $attack, float $recharge): array {
		$sliders = [];
		for ($percent = 100; $percent >= 0; $percent -= 10) {
			$init = $this->getInitsForPercent($percent, $attack, $recharge);

			$sliders []= B::slider(
				pos: $percent,
				left: 'DEF',
				right: "AGG {$init}  ({$percent}%)",
			);
		}
		return $sliders;
	}

	/**
	 * @param null|int|list<int> $aoid
	 *
	 * @return Collection<int,WeaponAttribute>
	 */
	public function getWeaponAttributes(null|int|array $aoid): Collection {
		$query = $this->db->table(WeaponAttribute::getTable());
		if (is_int($aoid)) {
			$query->where('id', $aoid);
		} elseif (is_array($aoid)) {
			$query->whereIn('id', $aoid);
		}

		return $query->asObj(WeaponAttribute::class);
	}

	/**
	 * Render one `[stats]` item line per weapon match, ready for a `<ul>`
	 *
	 * @param list<ItemSearchResult> $data
	 *
	 * @return list<\AO\Markup\Builder\LiBuilder>
	 */
	protected function getWeaponChoices(array $data, ?int $ql): array {
		$choices = [];
		foreach ($data as $item) {
			$useQL = $ql ?? $item->ql;
			$choices []= B::li(B::text(
				'[',
				B::cmd("weapon {$item->lowid} {$useQL}", 'stats'),
				'] ',
				B::item($item->lowid, $item->highid, $useQL, $item->getNameAtQL($useQL)),
				" (QL {$useQL})",
			));
		}
		return $choices;
	}

	/**
	 * One profession's fist section: its item, the speed and the interpolated damage
	 *
	 * @param array{int, int, int} $range    skillLow, skillHigh and the (capped) skill
	 * @param list<int>            $minList
	 * @param list<int>            $maxList
	 * @param list<int>            $critList
	 * @param list<int>            $aoids    The template's IDs for each skill range
	 */
	private function fistSection(
		string $name,
		int $i,
		int $aoidQL,
		array $range,
		array $minList,
		array $maxList,
		array $critList,
		array $aoids,
		float $speed,
	): SectionBuilder {
		[$skillLow, $skillHigh, $skill] = $range;
		$min = Util::interpolate($skillLow, $skillHigh, $minList[$i], $minList[($i + 1)], $skill);
		$max = Util::interpolate($skillLow, $skillHigh, $maxList[$i], $maxList[($i + 1)], $skill);
		$crit = Util::interpolate($skillLow, $skillHigh, $critList[$i], $critList[($i + 1)], $skill);
		return B::section(B::text($name, ' (', B::item($aoids[$i], $aoids[($i + 1)], $aoidQL, 'item'), ')'))->add(
			B::dl()
				->add(
					B::dt('Fist speed')->add(B::dd(B::text($speed, 's/', $speed, 's'))),
					B::dt('Fist damage')->add(
						B::dd(B::text($min, '-', $max), note: "({$crit})")
					),
				),
		);
	}
}
