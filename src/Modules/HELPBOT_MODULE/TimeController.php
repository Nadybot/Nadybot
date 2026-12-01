<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use function Safe\date;
use AO\Markup\{Build as B, Content};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
	Util,
};
use Safe\DateTimeImmutable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'time',
		accessLevel: AccessLevel::Guest,
		description: 'Show the time in the different timezones',
	)
]
class TimeController extends ModuleInstance {
	/** Show the current time in a list of time zones */
	#[NCA\HandlesCommand('time')]
	public function timeListCommand(CmdContext $context): void {
		/** @var list<Content> */
		$lines = [];
		$lines []= B::section('Australia')->add(
			B::strong('Western Australia'),
			B::indent(B::text('Standard Time (AWST = UTC +8:00): ' . $this->safeGetTimezone('AWST')->time)),
			B::strong('Northern Territory/South Australia'),
			B::indent(B::text(
				'Standard Time (ACST = UTC+9:30): ' . $this->safeGetTimezone('ACST')->time,
				"\n",
				'Summer Time (ACDT = UTC+10:30): ' . $this->safeGetTimezone('ACDT')->time,
			)),
			B::strong('Queensland/Victoria/Tasmania'),
			B::indent(B::text(
				'Standard Time (AEST = UTC+10): ' . $this->safeGetTimezone('AEST')->time,
				"\n",
				'Summer Time (AEDT = UTC+11): ' . $this->safeGetTimezone('AEDT')->time,
			)),
		);

		$lines []= B::section('Asia')->add(
			B::strong('Thailand/Vietnam/Kambodscha'),
			B::indent(B::text('Standard Time (ICT = UTC+7): ' . $this->safeGetTimezone('ICT')->time)),
			B::strong('China/Malaysia/Singapur/Indonesien'),
			B::indent(B::text('Standard Time (CST = UTC+8): ' . $this->safeGetTimezone('CCST')->time)),
			B::strong('Japan/Korea'),
			B::indent(B::text('Standard Time (JST = UTC+9): ' . $this->safeGetTimezone('JST')->time)),
		);

		$lines []= B::section('Europe')->add(
			B::strong('England/Portugal'),
			B::indent(B::text(
				'Standard Time (UTC = UTC): ' . $this->safeGetTimezone('UTC')->time,
				"\n",
				'Summer Time (BST = UTC+1): ' . $this->safeGetTimezone('BST')->time,
			)),
			B::strong('France/Germany/Italy/Netherlands/Norway/Spain'),
			B::indent(B::text(
				'Standard Time (CET = UTC+1): ' . $this->safeGetTimezone('CET')->time,
				"\n",
				'Summer Time (CEST = UTC+2): ' . $this->safeGetTimezone('CEST')->time,
			)),
			B::strong('Egypt/Bulgary/Finland/Greece'),
			B::indent(B::text(
				'Standard Time (EET = UTC+2): ' . $this->safeGetTimezone('EET')->time,
				"\n",
				'Summer Time (EEST/EEDT = UTC+3): ' . $this->safeGetTimezone('EEST')->time,
			)),
			B::strong('Bahrain/Iraq/Russia/Saudi Arabia'),
			B::indent(B::text(
				'Standard Time (MSK = UTC+3): ' . $this->safeGetTimezone('MSK')->time,
				"\n",
				'Summer Time (MSD = UTC+4): ' . $this->safeGetTimezone('MSD')->time,
			)),
		);

		$lines []= B::section('West Asia')->add(
			B::text(
				B::strong('India (UTC+5:30)'),
				': ' . $this->safeGetTimezone('IST')->time,
				"\n",
				B::strong('Iran (UTC+3:30)'),
				': ' . $this->safeGetTimezone('IRT')->time,
			),
		);

		$lines []= B::section('North America')->add(
			B::strong('Newfoundland'),
			B::indent(B::text(
				'Standard Time (NST = UTC-3:30): ' . $this->safeGetTimezone('NST')->time,
				"\n",
				'Summer Time (NDT = UTC-2:30): ' . $this->safeGetTimezone('NDT')->time,
			)),
			B::strong('Toronto'),
			B::indent(B::text(
				'Standard Time (EDT = UTC-4): ' . $this->safeGetTimezone('EDT')->time,
				"\n",
				'Summer Time (AST = UTC-3): ' . $this->safeGetTimezone('AST')->time,
			)),
			B::strong('Florida/Indiana/New York/Maine/New Jersey/Washington D.C./Winnipeg'),
			B::indent(B::text(
				'Standard Time (EST = UTC-5): ' . $this->safeGetTimezone('EST')->time,
				"\n",
				'Summer Time (EDT = UTC-4): ' . $this->safeGetTimezone('EDT')->time,
			)),
			B::strong('Alaska'),
			B::indent(B::text(
				'Standard Time (AKST = UTC-9): ' . $this->safeGetTimezone('AKST')->time,
				"\n",
				'Summer Time (AKDT = UTC-8): ' . $this->safeGetTimezone('AKDT')->time,
			)),
			B::strong('California/Nevada/Washington'),
			B::indent(B::text(
				'Standard Time (PST = UTC-8): ' . $this->safeGetTimezone('PST')->time,
				"\n",
				'Summer Time (PDT = UTC-7): ' . $this->safeGetTimezone('PDT')->time,
			)),
			B::strong('Colorado/Montana/New Mexico/Utah/Vancouver'),
			B::indent(B::text(
				'Standard Time (MST = UTC-7): ' . $this->safeGetTimezone('MST')->time,
				"\n",
				'Summer Time (MDT = UTC-6): ' . $this->safeGetTimezone('MDT')->time,
			)),
			B::strong('Alabama/Illinois/Iowa/Michigan/Minnesota/Oklahoma/Edmonton'),
			B::indent(B::text(
				'Standard Time (CST = UTC-6): ' . $this->safeGetTimezone('CST')->time,
				"\n",
				'Summer Time (CDT = UTC-5): ' . $this->safeGetTimezone('CDT')->time,
			)),
		);

		$lines []= B::section('Unix time')->add(B::text((string)time()));

		$context->reply(B::document(
			B::strong(Util::date(time())),
			' ',
			B::window('All Timezones')->add(...$lines)->link('All Timezones'),
		));
	}

	/** Show the current time in a given time zones */
	#[NCA\HandlesCommand('time')]
	#[NCA\Help\Example('<symbol>time MST')]
	#[NCA\Help\Example('<symbol>time CET')]
	public function timeShowCommand(CmdContext $context, string $timeZone): void {
		$timeZone = strtoupper($timeZone);
		$timeZone = $this->getTimezone($timeZone);
		if ($timeZone !== null) {
			$msg = B::format(
				'{timezone} is <strong>{time}</strong>',
				timezone: $timeZone->name,
				time: $timeZone->time,
			);
		} else {
			$msg = B::error(B::format('Unknown timezone.'));
		}

		$context->reply($msg);
	}

	public function safeGetTimezone(string $tz): Timezone {
		$obj = $this->getTimezone($tz);
		if (isset($obj)) {
			return $obj;
		}
		return new Timezone(
			name: $tz,
			offset: 0,
			time: '&lt;unknown&gt;',
		);
	}

	public function getTimezone(string $tz): ?Timezone {
		$date = new DateTimeImmutable();
		$time = time() - $date->getOffset();
		$timeFormat = 'F j, Y, H:i';

		switch ($tz) {
			case 'CST':
				$name = 'Central Standard Time (UTC-6)';
				$offset = -(3_600*6);
				break;
			case 'CDT':
				$name = 'Central Daylight Time (UTC-5)';
				$offset = -(3_600*5);
				break;
			case 'MST':
				$name = 'Mountain Standard Time (UTC-7)';
				$offset = -(3_600*7);
				break;
			case 'MDT':
				$name = 'Mountain Daylight Time (UTC-6)';
				$offset = -(3_600*6);
				break;
			case 'PST':
				$name = 'Pacific Standard Time (UTC-8)';
				$offset = -(3_600*8);
				break;
			case 'PDT':
				$name = 'Pacific Daylight Time (UTC-7)';
				$offset = -(3_600*7);
				break;
			case 'AKST':
				$name = 'Alaska Standard Time (UTC-9)';
				$offset = -(3_600*9);
				break;
			case 'AKDT':
				$name = 'Alaska Daylight Time (UTC-8)';
				$offset = -(3_600*8);
				break;
			case 'AST':
				$name = 'Atlantic Standard Time (UTC-6)';
				$offset = -(3_600*6);
				break;
			case 'EST':
				$name = 'Eastern Standard Time (UTC-5)';
				$offset = -(3_600*5);
				break;
			case 'EDT':
				$name = 'Eastern Daylight Time (UTC-4)';
				$offset = -(3_600*4);
				break;
			case 'NST':
				$name = 'Newfoundland Standard Time (UTC-3:30)';
				$offset = -(3_600*3.5);
				break;
			case 'NDT':
				$name = 'Newfoundland Daylight Time (UTC-2:30)';
				$offset = -(3_600*2.5);
				break;
			case 'UTC':
			case 'UTC':
				$name = 'Coordinated Universal Time (UTC / GMT / AO)';
				$offset = 0;
				break;
			case 'BST':
				$name = 'British Summer Time (UTC+1)';
				$offset = 3_600;
				break;
			case 'CET':
				$name = 'Central European Time (UTC+1)';
				$offset = 3_600;
				break;
			case 'CEST':
				$name = 'Central European Summer Time (UTC+2)';
				$offset = 3_600*2;
				break;
			case 'EET':
				$name = 'Eastern European Time (UTC+2)';
				$offset = 3_600*2;
				break;
			case 'EEST':
				$name = 'Eastern European Summer Time (UTC+3)';
				$offset = 3_600*3;
				break;
			case 'EEDT':
				$name = 'Eastern European Daylight Time (UTC+3)';
				$offset = 3_600*3;
				break;
			case 'MSK':
				$name = 'Moscow Time (UTC+3)';
				$offset = 3_600*3;
				break;
			case 'MSD':
				$name = 'Moscow Daylight Time (UTC+4)';
				$offset = 3_600*4;
				break;
			case 'IRT':
				$name = 'Iran Time (UTC+3:30)';
				$offset = 3_600*3.5;
				break;
			case 'IST':
				$name = 'Indian Standard Time (UTC+5:30)';
				$offset = 3_600*5.5;
				break;
			case 'ICT':
				$name = 'Indochina Time (UTC+7)';
				$offset = 3_600*7;
				break;
			case 'CCST':
				$name = 'China Standard Time (UTC+8)';
				$offset = 3_600*8;
				break;
			case 'JST':
				$name = 'Japan Standard Time (UTC+9)';
				$offset = 3_600*9;
				break;
			case 'AWST':
				$name = 'Australian Western Standard Time (UTC+8)';
				$offset = 3_600*8;
				break;
			case 'ACST':
				$name = 'Australian Central Standard Time (UTC+9:30)';
				$offset = 3_600*9.5;
				break;
			case 'ACDT':
				$name = 'Australian Central Daylight Time (UTC+10:30)';
				$offset = 3_600*10.5;
				break;
			case 'AEST':
				$name = 'Australian Eastern Standard Time (UTC+10)';
				$offset = 3_600*10;
				break;
			case 'AEDT':
				$name = 'Australian Eastern Daylight Time (UTC+11)';
				$offset = 3_600*11;
				break;
			default:
				return null;
		}

		return new Timezone(
			name: $name,
			offset: $offset,
			time: date($timeFormat, (int)($time + $offset)),
		);
	}
}
