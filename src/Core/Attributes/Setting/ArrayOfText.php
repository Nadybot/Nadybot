<?php declare(strict_types=1);

namespace Nadybot\Core\Attributes\Setting;

use Attribute;
use Nadybot\Core\Types\{AccessLevel, SettingMode};

#[Attribute(Attribute::TARGET_PROPERTY)]
class ArrayOfText extends ArraySetting {
	/**
	 * {@inheritDoc}
	 *
	 * @param null|int|float|string|bool|list<mixed>       $defaultValue
	 * @param array<string|int,int|string>                 $options           An optional list of values that the setting can be, semi-colon delimited.
	 *                                                                        Alternatively, use an associative array [label => value], where label is optional.
	 * @param array<int,int|float|string|bool|list<mixed>> $dimensionDefaults Defaults that differ on some servers, by dimension
	 */
	public function __construct(
		string $type='text[]',
		?string $name=null,
		null|int|float|string|bool|array $defaultValue=null,
		SettingMode $mode=SettingMode::Edit,
		array $options=[],
		AccessLevel $accessLevel=AccessLevel::Mod,
		?string $help=null,
		?bool $confidential=false,
		public ?string $delimiter='|',
		array $dimensionDefaults=[],
	) {
		parent::__construct(
			type: $type,
			name: $name,
			defaultValue: $defaultValue,
			mode: $mode,
			options: $options,
			accessLevel: $accessLevel,
			help: $help,
			confidential: $confidential,
			dimensionDefaults: $dimensionDefaults,
		);
		$this->type = 'text[]';
	}
}
