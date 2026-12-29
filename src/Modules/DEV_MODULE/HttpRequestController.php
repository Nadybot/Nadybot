<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use function Safe\{json_decode, json_encode};
use Amp\Dns\DnsException;
use Amp\Http\Client\{HttpClientBuilder, InvalidRequestException, Request};
use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};
use Safe\Exceptions\JsonException;

use Throwable;

/**
 * @author Nadyita
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'httprequest',
		accessLevel: AccessLevel::Mod,
		description: 'Test http/https requests'
	)
]
class HttpRequestController extends ModuleInstance {
	#[NCA\Inject]
	private HttpClientBuilder $builder;

	/** Load the given URL and show the result */
	#[NCA\HandlesCommand('httprequest')]
	public function httprequestCommand(CmdContext $context, string $url): void {
		$client = $this->builder->build();
		try {
			$response = $client->request(new Request($url));
			$body = $response->getBody()->buffer();
		} catch (InvalidRequestException) {
			$context->reply(B::formatError('<kbd>{url}</kbd> is not a valid http/https URL.', url: $url));
			return;
		} catch (DnsException $e) {
			$context->reply(B::formatError('<kbd>{url}</kbd> is not a valid domain.', url: $url));
			return;
		} catch (Throwable $e) {
			$context->reply(B::formatError('Error retrieving data: {error}', error: $e->getMessage()));
			return;
		}
		$headers = B::dl();
		foreach ($response->getHeaderPairs() as [$field, $value]) {
			$headers->addField($field, $value);
		}
		$window = B::window('Server reply')->add(B::section(
			'Headers',
			B::p("HTTP/{$response->getProtocolVersion()} {$response->getStatus()} {$response->getReason()}"),
			$headers,
		));
		if ($body !== '') {
			$window->add(B::pagebreak(), B::section('Body', B::pre(self::formatBody($body))));
		}
		$context->reply($window->link('Reply received'));
	}

	/** The body with JSON laid out, and very long lines wrapped, so it can be paginated */
	public static function formatBody(string $body): string {
		try {
			$body = json_encode(json_decode($body), \JSON_PRETTY_PRINT|\JSON_UNESCAPED_SLASHES);
		} catch (JsonException) {
			// Then it is shown as it is
		}
		return implode("\n", array_map(
			static fn (string $line): string => (strlen($line) > 500) ? wordwrap($line, 75, "\n", true) : $line,
			Safe::pregSplit("/\r?\n/", mb_scrub($body, 'UTF-8'))
		));
	}
}
