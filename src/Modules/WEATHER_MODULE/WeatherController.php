<?php declare(strict_types=1);

namespace Nadybot\Modules\WEATHER_MODULE;

use Amp\Cache\LocalCache;
use Amp\Http\Client\{HttpClientBuilder, Request};
use Amp\Http\Client\Interceptor\AddRequestHeader;
use AO\Markup\{Build as B, Content, InlineContent};
use DateTimeImmutable;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Exceptions\UserException,
	Hydrator,
	Markup,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};
use Nadylib\Type;
use Safe\Exceptions\JsonException;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'weather',
		accessLevel: AccessLevel::Guest,
		description: 'View Weather',
	)
]
class WeatherController extends ModuleInstance {
	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	/** @var LocalCache<string> */
	private LocalCache $cache;

	public function __construct() {
		/** @var LocalCache<string> */
		$cache = new LocalCache(60_000, 100);
		$this->cache = $cache;
	}

	/**
	 * Lookup the weather for a given location
	 *
	 * If the location found is not the right one, try adding country codes or other
	 * information like state, region, or zip, separated by a comma.
	 * You can search for anything in any language, down to house numbers, streets
	 * and objects, but also for countries, states and so on.
	 */
	#[NCA\HandlesCommand('weather')]
	#[NCA\Help\Example('weather uk')]
	#[NCA\Help\Example('weather london')]
	#[NCA\Help\Example('weather westminster')]
	#[NCA\Help\Example('weather hannover,us')]
	#[NCA\Help\Example('weather cologne cathedral')]
	#[NCA\Help\Example('weather athens,ga')]
	public function weatherCommand(CmdContext $context, string $location): void {
		try {
			$nominatim = $this->lookupLocation($location);
			$weather = $this->lookupWeather($nominatim);
			$msg = $this->getWeatherBlob($nominatim, $weather);
		} catch (UserException $e) {
			$msg = $this->markup->error($e->markup);
		}
		$context->reply($msg);
	}

	/**
	 * Lookup the coordinates of a location
	 *
	 * @param string $location The location to look up
	 */
	public function lookupLocation(string $location): Nominatim {
		$apiEndpoint = 'https://nominatim.openstreetmap.org/search?';
		$apiEndpoint .= http_build_query([
			'format' => 'jsonv2',
			'q' => $location,
			'namedetails' => 1,
			'addressdetails' => 1,
			'extratags' => 1,
			'limit' => 1,
		]);
		$body = $this->cache->get($apiEndpoint);
		if (!isset($body)) {
			$client = $this->builder
				->intercept(new AddRequestHeader('accept-language', 'en'))
				->build();

			$response = $client->request(new Request($apiEndpoint));
			if ($response->getStatus() !== 200) {
				throw new UserException('Error received from Location provider.');
			}
			$body = $response->getBody()->buffer();
			if ($body === '') {
				throw new UserException('No answer from Location provider. Please try again later.');
			}
			$this->cache->set($apiEndpoint, $body, 24*3_600);
		}
		return $this->decodeNominatim($body);
	}

	/** Lookup the weather for a location */
	public function lookupWeather(Nominatim $nom): Weather {
		$apiEndpoint = 'https://api.met.no/weatherapi/locationforecast/2.0/compact?';
		$apiEndpoint .= http_build_query([
			'lat' => sprintf('%.4f', $nom->lat),
			'lon' => sprintf('%.4f', $nom->lon),
		]);
		$client = $this->builder
			->intercept(new AddRequestHeader('accept-language', 'en'))
			->build();

		$response = $client->request(new Request($apiEndpoint));
		if ($response->getStatus() !== 200) {
			throw new UserException('Error received from Weather provider.');
		}
		$body = $response->getBody()->buffer();
		if ($body === '') {
			throw new UserException('No answer from Weather provider. Please try again later.');
		}
		return $this->decodeWeather($body);
	}

	/** Try to convert a wind degree into a wind direction */
	public function degreeToDirection(float $degree): string {
		$mapping = [
			  0 => 'N',
			 22 => 'NNE',
			 45 => 'NE',
			 67 => 'ENE',
			 90 => 'E',
			112 => 'ESE',
			135 => 'SE',
			157 => 'SSE',
			180 => 'S',
			202 => 'SSW',
			225 => 'SW',
			247 => 'WSW',
			270 => 'W',
			292 => 'WNW',
			315 => 'NW',
			337 => 'NNW',
			360 => 'N',
		];
		$current = 'unknown';
		$currentDiff = 360;
		foreach ($mapping as $mapDeg => $mapDir) {
			if (abs($degree-$mapDeg) < $currentDiff) {
				$current = $mapDir;
				$currentDiff = abs($degree-$mapDeg);
			}
		}
		return $current;
	}

	/** Convert the windspeed in m/s into the wind's strength according to beaufort */
	public function getWindStrength(float $speed): string {
		$beaufortScale = [
			'32.7' => 'hurricane',
			'28.5' => 'violent storm',
			'24.5' => 'storm',
			'20.8' => 'strong gale',
			'17.2' => 'gale',
			'13.9' => 'high wind',
			'10.8' => 'strong breeze',
			 '8.0' => 'fresh breeze',
			 '5.5' => 'moderate breeze',
			 '3.4' => 'gentle breeze',
			 '1.6' => 'light breeze',
			 '0.5' => 'light air',
			 '0.0' => 'calm',
		];
		foreach ($beaufortScale as $windSpeed => $windStrength) {
			if ($speed >= $windSpeed) {
				return $windStrength;
			}
		}
		return 'unknown';
	}

	/**
	 * Return a link to OpenStreetMap at the given coordinates
	 *
	 * @param \Nadybot\Modules\WEATHER_MODULE\Nominatim $nominatim The location object
	 *
	 * @return string The URL to OSM
	 */
	public function getOSMLink(Nominatim $nominatim): string {
		$zoom = 12; // Zoom is 1 to 20 (full in)
		$lat = number_format((float)$nominatim->lat, 4);
		$lon = number_format((float)$nominatim->lon, 4);

		return "https://www.openstreetmap.org/#map={$zoom}/{$lat}/{$lon}";
	}

	/**
	 * Convert a forecast icon (e.g. "heavysnowshowersandthunder") into a sentence
	 *
	 * @param string $icon The icon name
	 *
	 * @return string A forecast summary
	 */
	public function iconToForecastSummary(string $icon): string {
		$icon = Safe::pregReplace('/_.+/', '', $icon);
		$matches = Safe::pregMatchAll(
			'/(and|clear|cloudy|fair|fog|heavy|light|partly|rain|showers|sky|sleet|snow|thunder)/',
			$icon,
		);
		return implode(' ', $matches[1]??[]);
	}

	/** The details of the weather at a location, as the body of a window */
	public function renderWeather(Nominatim $nominatim, Weather $weather): Content {
		$units = $weather->properties->meta->units;
		$now = $weather->properties->timeseries[0];
		$currentWeather = $now->data->instant->details;
		$currentSummary = $this->iconToForecastSummary($now->data->next_1_hours->summary->symbol_code ?? 'unknown');
		$forecastSummary = $this->iconToForecastSummary($now->data->next_6_hours->summary->symbol_code ?? 'unknown');
		$precipitation = $now->data->next_1_hours->details->precipitation_amount ?? 0.00;
		$precipitationForecast = $now->data->next_6_hours->details->precipitation_amount ?? 0.00;
		$tempDegree = $this->nameToDegree($units->air_temperature);
		$windDirection = $this->degreeToDirection($currentWeather->wind_from_direction);
		$windStrength = $this->getWindStrength($currentWeather->wind_speed);

		$updated = DateTimeImmutable::createFromFormat(\DATE_ATOM, $now->time);
		$place = B::dl()
			->addField('Last Updated', B::strong(B::datetime($updated === false ? null : $updated, $now->time)))
			->addField('Location', B::strong($nominatim->display_name));
		if (isset($nominatim->extratags['population']) && is_numeric($nominatim->extratags['population'])) {
			$place->addField('Population', B::strong(number_format((float)$nominatim->extratags['population'])));
		}
		$place
			->addField('Lat/Lon', B::text(
				B::strong("{$nominatim->lat}° {$nominatim->lon}°"),
				' ',
				B::url($this->getOSMLink($nominatim), 'OpenStreetMap'),
			))
			->addField('Height', B::strong("{$weather->geometry->coordinates[2]}m"));

		$conditions = B::dl()
			->addField('Currently', B::text(
				B::strong("{$currentWeather->air_temperature}{$tempDegree}"),
				', ',
				B::strong($currentSummary),
				self::precipitation($precipitation, $units->precipitation_amount),
			))
			->addField('Forecast', B::text(
				B::strong($forecastSummary),
				self::precipitation($precipitationForecast, $units->precipitation_amount),
			))
			->addField('Clouds', B::strong("{$currentWeather->cloud_area_fraction}{$units->cloud_area_fraction}"))
			->addField('Pressure', B::strong("{$currentWeather->air_pressure_at_sea_level} {$units->air_pressure_at_sea_level}"))
			->addField('Humidity', B::strong("{$currentWeather->relative_humidity}{$units->relative_humidity}"))
			->addField('Wind', B::format(
				'<strong>{strength}</strong> (<strong>{speed}</strong>) from <strong>{direction}</strong>',
				strength: $windStrength,
				speed: "{$currentWeather->wind_speed} {$units->wind_speed}",
				direction: $windDirection,
			));

		return B::document(
			$place,
			$conditions,
			B::footer(
				'Location search ',
				self::linkUrls(lcfirst($nominatim->licence)),
				B::br(),
				'Weather forecast data by Meteorologisk institutt of Norway',
			),
		);
	}

	/** Text with every http(s) URL in it as a link */
	public static function linkUrls(string $text): InlineContent {
		$parts = [];
		foreach (Safe::pregSplit('/(https?:\/\/[^ ]+)/', $text, -1, true) as $i => $part) {
			$parts []= ($i % 2 === 1) ? B::url($part, $part) : $part;
		}
		return B::text(...$parts);
	}

	protected function getWeatherBlob(Nominatim $nominatim, Weather $weather): Content {
		$placeParts = explode(', ', $nominatim->display_name);
		$locationName = $placeParts[0];
		// If we're being shown just a ZIP code or house number, add one more layer of info
		if (Safe::pregMatches("/^\d+/", $locationName)) {
			$locationName = "{$placeParts[1]} {$locationName}";
		}
		$region = null;
		if (count($placeParts) > 2 && $nominatim->address->country_code === 'us' && isset($nominatim->address->state)) {
			$region = $nominatim->address->state;
		} elseif (count($placeParts) > 1 && isset($nominatim->address->country)) {
			$region = $nominatim->address->country;
		}
		$title = "The current weather for {$locationName}" . (isset($region) ? ", {$region}" : '');
		$now = $weather->properties->timeseries[0]->data;
		$currentSummary = $this->iconToForecastSummary($now->next_1_hours?->summary->symbol_code ?? 'unknown');
		$tempUnit = $this->nameToDegree($weather->properties->meta->units->air_temperature);
		$window = B::window($title)->add($this->renderWeather($nominatim, $weather));

		return B::p(B::format(
			'The current weather for <strong>{location}</strong>{region}: <strong>{temp}</strong>, <strong>{summary}</strong> [{details}]',
			location: $locationName,
			region: isset($region) ? ", {$region}" : null,
			temp: "{$now->instant->details->air_temperature}{$tempUnit}",
			summary: $currentSummary,
			details: $window->link('details'),
		));
	}

	/**
	 * Convert the written temperature unit to short
	 *
	 * @param string $name Name of the unit ("celsius", "fahrenheit")
	 */
	protected function nameToDegree(string $name): string {
		if ($name === 'fahrenheit') {
			return '°F';
		}
		return '°C';
	}

	/** " (<strong>1.2mm</strong> precipitation)", or nothing without any */
	private static function precipitation(float $amount, string $unit): ?InlineContent {
		if ($amount <= 0) {
			return null;
		}
		return B::format(' (<strong>{amount}</strong> precipitation)', amount: "{$amount}{$unit}");
	}

	private function decodeNominatim(string $body): Nominatim {
		try {
			$data = Safe::jsonDecode(
				$body,
				Type\vec(Type\dict(Type\string(), Type\mixed()))
			);
		} catch (JsonException $e) {
			throw new UserException(
				B::format('Invalid JSON received from Location provider: <strong>{body}</strong>.', body: $body),
				0,
				$e
			);
		} catch (\Exception $e) {
			throw new UserException(
				B::format('Invalid answer received from Location provider: <strong>{body}</strong>.', body: $body),
				previous: $e,
			);
		}
		if (!count($data)) {
			throw new UserException('Location not found');
		}

		$nominatim = Hydrator::hydrate(Nominatim::class, $data[0]);
		return $nominatim;
	}

	private function decodeWeather(string $body): Weather {
		try {
			$data = Safe::jsonDecode(
				$body,
				Type\dict(Type\string(), Type\mixed())
			);
		} catch (JsonException $e) {
			throw new UserException(
				B::format('Invalid JSON received from Weather provider: <strong>{body}</strong>.', body: $body),
				0,
				$e
			);
		} catch (Exception $e) {
			throw new UserException(
				B::format('Invalid answer received from Weather provider: <strong>{body}</strong>.', body: $body),
				previous: $e
			);
		}

		$weather = Hydrator::literalHydrate(Weather::class, $data);
		return $weather;
	}
}
