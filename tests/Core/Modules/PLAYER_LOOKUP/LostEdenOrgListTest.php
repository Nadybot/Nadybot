<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\PLAYER_LOOKUP;

use Amp\Cancellation;
use Amp\Http\Client\{ApplicationInterceptor, DelegateHttpClient, HttpClientBuilder, Request, Response};
use Nadybot\Core\Modules\PLAYER_LOOKUP\Directory\{DirectoryUnavailableException, LostEdenProvider, OrgListEntry};
use Nadybot\Core\Types\{Faction, Government};
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

/** The answers look like the ones of Lost Eden's API */
#[CoversClass(LostEdenProvider::class)]
class LostEdenOrgListTest extends TestCase {
	use CreatesMarkup;

	private const string LIST = '{"organizations":[{"id":2,"name":"Team Rainbow","faction":"Omni"},'.
		'{"id":5,"name":"Nobody Here","faction":null}],"updatedAt":"2026-12-29T19:50:04.923Z"}';

	private const string RAINBOW = '{"id":2,"name":"Team Rainbow","faction":"Omni","governingForm":"Faction",'.
		'"memberCount":1,"members":[{"id":4700,"name":"Sillyant","firstName":"","lastName":"","level":220,"titleLevel":7,'.
		'"alienLevel":30,"profession":"Trader","breed":"Nanomage","gender":"Male","faction":"Omni","headId":223923,'.
		'"pvpRating":1300,"rank":0,"rankTitle":"Director"}],"truncated":false,"updatedAt":"2026-12-29T19:50:25.494Z"}';

	private const string NOBODY = '{"id":5,"name":"Nobody Here","faction":null,"governingForm":"Feudalism",'.
		'"memberCount":0,"members":[],"truncated":false,"updatedAt":"2026-12-29T19:50:22.007Z"}';

	/** @var array<string,mixed> */
	private array $cached = [];

	#[Test]
	public function completesTheListWithTheDetailsOfEveryOrg(): void {
		$result = $this->provider(['/orgs' => self::LIST, '/orgs/2' => self::RAINBOW, '/orgs/5' => self::NOBODY])
			->lookupOrgList('others', 7);
		$expected = [
			new OrgListEntry(2, 'Team Rainbow', 1, Faction::Omni, Government::Faction),
			new OrgListEntry(5, 'Nobody Here', 0, Faction::Unknown, Government::Feudalism),
		];
		$this->assertFalse($result->fromCache);
		$this->assertEquals($expected, $result->orgs);

		$result = $this->provider([])->lookupOrgList('others', 7);
		$this->assertTrue($result->fromCache);
		$this->assertEquals($expected, $result->orgs);
	}

	#[Test]
	public function leavesOutOrgsWithoutDetailsAndTriesThemAgain(): void {
		$result = $this->provider(['/orgs' => self::LIST, '/orgs/2' => self::RAINBOW])->lookupOrgList('others', 7);
		$this->assertCount(1, $result->orgs);
		$this->assertSame(2, $result->orgs[0]->id);
		$this->assertSame([], $this->cached);
	}

	#[Test]
	public function failsWithoutAList(): void {
		$this->expectException(DirectoryUnavailableException::class);
		$this->provider(['/orgs' => 'maintenance'])->lookupOrgList('others', 7);
	}

	/** @param array<string,string> $answers The bodies by path, everything else is an error 500 */
	private function provider(array $answers): LostEdenProvider {
		$interceptor = new class ($answers) implements ApplicationInterceptor {
			/** @param array<string,string> $answers */
			public function __construct(private array $answers) {
			}

			public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response {
				$body = $this->answers[$request->getUri()->getPath()] ?? null;
				return new Response('1.1', isset($body) ? 200 : 500, null, [], $body ?? '', $request);
			}
		};
		$cache = $this->createStub(CacheInterface::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => $this->cached[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cached[$key] = $value;
			return true;
		});
		$provider = new LostEdenProvider(baseUrl: 'https://example.com', requestInterval: 0);
		$this->setProperties($provider, [
			'logger' => new NullLogger(),
			'builder' => (new HttpClientBuilder())->retry(0)->intercept($interceptor),
			'cache' => $cache,
		]);
		return $provider;
	}
}
