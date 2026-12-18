<?php

namespace Drupal\Tests\as_courses\Unit;

use Drupal\as_courses\Service\CoursesApiService;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Unit tests for CoursesApiService.
 *
 * @group as_courses
 * @coversDefaultClass \Drupal\as_courses\Service\CoursesApiService
 */
class CoursesApiServiceTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface|\Prophecy\Prophecy\ObjectProphecy
   */
  protected $httpClient;

  /**
   * The mocked cache backend.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface|\Prophecy\Prophecy\ObjectProphecy
   */
  protected $cache;

  /**
   * The mocked logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface|\Prophecy\Prophecy\ObjectProphecy
   */
  protected $logger;

  /**
   * The mocked config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface|\Prophecy\Prophecy\ObjectProphecy
   */
  protected $configFactory;

  /**
   * The CoursesApiService instance.
   *
   * @var \Drupal\as_courses\Service\CoursesApiService
   */
  protected $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->httpClient = $this->prophesize(ClientInterface::class);
    $this->cache = $this->prophesize(CacheBackendInterface::class);
    $this->logger = $this->prophesize(LoggerChannelInterface::class);
    $this->configFactory = $this->prophesize(ConfigFactoryInterface::class);

    // Mock config.
    $config = $this->prophesize(ImmutableConfig::class);
    $config->get('api_timeout')->willReturn(10);
    $config->get('cache_duration')->willReturn(3600);
    $this->configFactory->get('as_courses.settings')->willReturn($config->reveal());

    $this->service = new CoursesApiService(
      $this->httpClient->reveal(),
      $this->cache->reveal(),
      $this->logger->reveal(),
      $this->configFactory->reveal()
    );
  }

  /**
   * Tests getCoursesBySubject with cached data.
   *
   * @covers ::getCoursesBySubject
   */
  public function testGetCoursesBySubjectWithCache() {
    $semester = 'SP26';
    $subjects = 'PSYCH';
    $cid = "as_courses:{$semester}:{$subjects}";
    $cached_data = [['subject' => 'PSYCH', 'catalogNbr' => '1101']];

    // Mock cache hit.
    $cache_item = (object) ['data' => $cached_data];
    $this->cache->get($cid)->willReturn($cache_item);

    $result = $this->service->getCoursesBySubject($semester, $subjects);

    $this->assertEquals($cached_data, $result);
  }

  /**
   * Tests getCoursesBySubject with API call.
   *
   * @covers ::getCoursesBySubject
   * @covers ::fetchFromApi
   */
  public function testGetCoursesBySubjectWithApiCall() {
    $semester = 'SP26';
    $subjects = 'PSYCH';
    $cid = "as_courses:{$semester}:{$subjects}";

    // Mock cache miss.
    $this->cache->get($cid)->willReturn(FALSE);

    // Mock API response.
    $api_data = [
      'data' => [
        'classes' => [
          ['subject' => 'PSYCH', 'catalogNbr' => '1101'],
        ],
      ],
    ];
    $response = new Response(200, [], json_encode($api_data));
    $this->httpClient->request('GET', Argument::containingString('roster=SP26'), Argument::any())
      ->willReturn($response);

    // Expect cache set.
    $this->cache->set($cid, $api_data['data']['classes'], Argument::type('int'))
      ->shouldBeCalled();

    $result = $this->service->getCoursesBySubject($semester, $subjects);

    $this->assertEquals($api_data['data']['classes'], $result);
  }

  /**
   * Tests getCoursesByInstructor.
   *
   * @covers ::getCoursesByInstructor
   */
  public function testGetCoursesByInstructor() {
    $semester = 'FA25';
    $netid = 'abc123';
    $cid = "as_courses:{$semester}:{$netid}";

    // Mock cache miss.
    $this->cache->get($cid)->willReturn(FALSE);

    // Mock API response.
    $api_data = [
      'data' => [
        'classes' => [
          ['subject' => 'PSYCH', 'catalogNbr' => '2200'],
        ],
      ],
    ];
    $response = new Response(200, [], json_encode($api_data));
    $this->httpClient->request('GET', Argument::containingString('instructor=' . $netid), Argument::any())
      ->willReturn($response);

    // Expect cache set.
    $this->cache->set($cid, $api_data['data']['classes'], Argument::type('int'))
      ->shouldBeCalled();

    $result = $this->service->getCoursesByInstructor($semester, $netid);

    $this->assertEquals($api_data['data']['classes'], $result);
  }

  /**
   * Tests API error handling.
   *
   * @covers ::fetchFromApi
   */
  public function testApiErrorHandling() {
    $semester = 'SP26';
    $subjects = 'INVALID';
    $cid = "as_courses:{$semester}:{$subjects}";

    // Mock cache miss.
    $this->cache->get($cid)->willReturn(FALSE);

    // Mock API error.
    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willThrow(new RequestException('API Error', $this->prophesize(\Psr\Http\Message\RequestInterface::class)->reveal()));

    // Expect error logging.
    $this->logger->error(Argument::containingString('Failed to fetch courses'), Argument::any())
      ->shouldBeCalled();

    $result = $this->service->getCoursesBySubject($semester, $subjects);

    $this->assertNull($result);
  }

  /**
   * Mocks a cache miss and an API response for a URL fragment.
   */
  protected function mockApi($cid, $url_part, array $classes) {
    $this->cache->get($cid)->willReturn(FALSE);
    $this->cache->set($cid, Argument::any(), Argument::type('int'))->willReturn(NULL);
    $response = new Response(200, [], json_encode(['data' => ['classes' => $classes]]));
    $this->httpClient->request('GET', Argument::containingString($url_part), Argument::any())
      ->willReturn($response);
  }

  /**
   * Tests that a comma-separated subject list is fetched one subject at a time.
   *
   * @covers ::getCoursesBySubject
   */
  public function testGetCoursesBySubjectList() {
    $this->mockApi('as_courses:FA26:GOVT', 'subject=GOVT', [['subject' => 'GOVT', 'catalogNbr' => '1111']]);
    $this->mockApi('as_courses:FA26:HIST', 'subject=HIST', [['subject' => 'HIST', 'catalogNbr' => '2500']]);

    $result = $this->service->getCoursesBySubject('FA26', 'govt, HIST');

    $this->assertEquals(['GOVT', 'HIST'], array_column($result, 'subject'));
  }

  /**
   * Tests that subject codes and roster codes are validated.
   *
   * @covers ::getCoursesBySubject
   */
  public function testGetCoursesBySubjectRejectsBadInput() {
    $this->httpClient->request(Argument::cetera())->shouldNotBeCalled();

    $this->assertNull($this->service->getCoursesBySubject('FA26', 'GOVT&q=x'));
    $this->assertNull($this->service->getCoursesBySubject('2026', 'GOVT'));
  }

  /**
   * Tests that specific courses come back in the order given.
   *
   * @covers ::getCoursesByNumber
   */
  public function testGetCoursesByNumber() {
    $this->mockApi('as_courses:FA26:GOVT', 'subject=GOVT', [
      ['subject' => 'GOVT', 'catalogNbr' => '1111'],
      ['subject' => 'GOVT', 'catalogNbr' => '2225'],
      ['subject' => 'GOVT', 'catalogNbr' => '3021'],
    ]);

    $result = $this->service->getCoursesByNumber('FA26', 'GOVT', '3021, 1111 9999');

    $this->assertEquals(['3021', '1111'], array_column($result, 'catalogNbr'));
  }

  /**
   * Tests that a search within subjects also matches descriptions.
   *
   * @covers ::getCoursesBySearch
   */
  public function testGetCoursesBySearchWithinSubjects() {
    $this->mockApi('as_courses:FA26:GOVT', 'subject=GOVT', [
      ['subject' => 'GOVT', 'catalogNbr' => '1109', 'titleLong' => 'Global Politics', 'description' => 'How <em>democracy</em> spreads.'],
      ['subject' => 'GOVT', 'catalogNbr' => '6211', 'titleLong' => 'Democracy', 'description' => ''],
      ['subject' => 'GOVT', 'catalogNbr' => '1111', 'titleLong' => 'Intro to American Government', 'description' => 'Institutions.'],
    ]);

    $result = $this->service->getCoursesBySearch('FA26', 'Democracy', 'GOVT');

    $this->assertEquals(['1109', '6211'], array_column($result, 'catalogNbr'));
  }

  /**
   * Tests that a search with no subjects asks the API across the roster.
   *
   * @covers ::getCoursesBySearch
   */
  public function testGetCoursesBySearchAcrossRoster() {
    $cid = 'as_courses:FA26:search:' . md5('democracy');
    $this->mockApi($cid, 'q=Democracy&instructMode%5B%5D=P', [['subject' => 'AMST', 'catalogNbr' => '2001']]);

    $result = $this->service->getCoursesBySearch('FA26', ' Democracy ');

    $this->assertEquals(['AMST'], array_column($result, 'subject'));
  }


  /**
   * Tests that a 404 (no classes) is cached as empty and not logged as an error.
   *
   * @covers ::fetchFromApi
   */
  public function testNoClassesNotFoundIsCachedQuietly() {
    $cid = 'as_courses:WI27:km626';
    $this->cache->get($cid)->willReturn(FALSE);
    $request = $this->prophesize(\Psr\Http\Message\RequestInterface::class)->reveal();
    $this->httpClient->request('GET', Argument::containingString('instructor=km626'), Argument::any())
      ->willThrow(new RequestException('Not Found', $request, new Response(404)));

    $this->cache->set($cid, [], Argument::type('int'))->shouldBeCalled();
    $this->logger->error(Argument::cetera())->shouldNotBeCalled();
    $this->logger->debug(Argument::cetera())->shouldNotBeCalled();

    $this->assertNull($this->service->getCoursesByInstructor('WI27', 'km626'));
  }

  /**
   * Tests that a 200 with no classes is cached as empty too.
   *
   * @covers ::fetchFromApi
   */
  public function testEmptyClassListIsCached() {
    $cid = 'as_courses:WI27:PSYCH';
    $this->cache->get($cid)->willReturn(FALSE);
    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willReturn(new Response(200, [], json_encode(['data' => ['classes' => []]])));

    $this->cache->set($cid, [], Argument::type('int'))->shouldBeCalled();
    $this->logger->warning(Argument::cetera())->shouldNotBeCalled();
    $this->logger->debug(Argument::cetera())->shouldNotBeCalled();

    $this->assertNull($this->service->getCoursesBySubject('WI27', 'PSYCH'));
  }

  /**
   * Tests that a cached empty result is served without calling the API.
   *
   * @covers ::getCoursesByInstructor
   * @covers ::fromCache
   */
  public function testCachedNoClassesSkipsTheApi() {
    $cid = 'as_courses:WI27:km626';
    $this->cache->get($cid)->willReturn((object) ['data' => []]);
    $this->httpClient->request(Argument::cetera())->shouldNotBeCalled();

    $this->assertNull($this->service->getCoursesByInstructor('WI27', 'km626'));
  }

  /**
   * Tests that a broken cache entry is fetched again rather than served.
   *
   * @covers ::fromCache
   */
  public function testBrokenCacheEntryIsFetchedAgain() {
    $cid = 'as_courses:SP27:km626';
    $classes = [['subject' => 'MATH', 'catalogNbr' => '1110']];
    $this->cache->get($cid)->willReturn((object) ['data' => NULL]);
    $this->cache->set($cid, $classes, Argument::type('int'))->shouldBeCalled();
    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willReturn(new Response(200, [], json_encode(['data' => ['classes' => $classes]])));

    $this->assertEquals($classes, $this->service->getCoursesByInstructor('SP27', 'km626'));
  }

  /**
   * Tests that a server error is still logged and not cached.
   *
   * @covers ::fetchFromApi
   */
  public function testServerErrorIsLoggedNotCached() {
    $cid = 'as_courses:SP27:km626';
    $this->cache->get($cid)->willReturn(FALSE);
    $request = $this->prophesize(\Psr\Http\Message\RequestInterface::class)->reveal();
    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willThrow(new RequestException('Server Error', $request, new Response(500)));

    $this->cache->set(Argument::cetera())->shouldNotBeCalled();
    $this->logger->error(Argument::containingString('Failed to fetch courses'), Argument::any())
      ->shouldBeCalled();

    $this->assertNull($this->service->getCoursesByInstructor('SP27', 'km626'));
  }

}
