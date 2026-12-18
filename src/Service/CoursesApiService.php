<?php

namespace Drupal\as_courses\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Service for interacting with the Cornell Classes API.
 *
 * Provides methods to fetch course data by subject or instructor from
 * the Cornell Classes API (classes.cornell.edu).
 */
class CoursesApiService {

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The cache backend.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cache;

  /**
   * The logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The base URL for the Cornell Classes API.
   *
   * @var string
   */
  const API_BASE_URL = 'https://classes.cornell.edu/api/2.0/search/classes.json';

  /**
   * Instruction modes sent in place of a subject for a roster-wide search.
   *
   * A class matches when any of its sections has one of these modes. Seen on
   * the Fall 2026 roster: P, IS, RE, OL, SD and AD; HY and DL are kept in case
   * they return. Unknown codes are accepted by the API and match nothing.
   *
   * @var string[]
   */
  const ALL_INSTRUCTION_MODES = ['P', 'IS', 'RE', 'OL', 'SD', 'AD', 'HY', 'DL'];

  /**
   * Seconds to leave between requests that miss the cache.
   *
   * The API asks for no more than one request per second.
   *
   * @var float
   */
  const MIN_REQUEST_INTERVAL = 1.0;

  /**
   * When the last API request was sent, as a microtime float.
   *
   * @var float
   */
  protected static $lastRequest = 0.0;

  /**
   * Constructs a CoursesApiService object.
   *
   * @param \GuzzleHttp\ClientInterface $http_client
   *   The HTTP client.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(
    ClientInterface $http_client,
    CacheBackendInterface $cache,
    LoggerChannelInterface $logger,
    ConfigFactoryInterface $config_factory
  ) {
    $this->httpClient = $http_client;
    $this->cache = $cache;
    $this->logger = $logger;
    $this->configFactory = $config_factory;
  }

  /**
   * Fetches courses by subject for a given semester.
   *
   * @param string $semester
   *   The semester code (e.g., 'SP26', 'FA25').
   * @param string $subjects
   *   Comma-separated list of subject codes (e.g., 'PSYCH,ECON').
   *
   * @return array|null
   *   Array of course data, or NULL if no courses found or error occurred.
   */
  public function getCoursesBySubject($semester, $subjects) {
    // The API takes one subject per request, so a list is fetched subject by
    // subject (each cached on its own) and merged.
    $list = $this->splitSubjects($subjects);
    if (count($list) > 1) {
      $merged = [];
      foreach ($list as $subject) {
        $merged = array_merge($merged, $this->getCoursesBySubject($semester, $subject) ?? []);
      }
      return $merged ?: NULL;
    }
    if (!$list || !$this->isSemester($semester)) {
      return NULL;
    }
    $subjects = $list[0];

    $cid = "as_courses:{$semester}:{$subjects}";

    // Check cache first.
    if (($cached = $this->fromCache($cid)) !== NULL) {
      return $cached ?: NULL;
    }

    // Build API URL.
    $url = self::API_BASE_URL . "?roster={$semester}&subject={$subjects}";

    // Fetch from API.
    $courses_json = $this->fetchFromApi($url, $cid);

    return $courses_json;
  }

  /**
   * Fetches courses by instructor netid for a given semester.
   *
   * @param string $semester
   *   The semester code (e.g., 'SP26', 'FA25').
   * @param string $netid
   *   The instructor's Cornell NetID.
   *
   * @return array|null
   *   Array of course data, or NULL if no courses found or error occurred.
   */
  public function getCoursesByInstructor($semester, $netid) {
    $cid = "as_courses:{$semester}:{$netid}";

    // Check cache first.
    if (($cached = $this->fromCache($cid)) !== NULL) {
      return $cached ?: NULL;
    }

    // Build API URL.
    $url = self::API_BASE_URL . "?roster={$semester}&instructor={$netid}";

    // Fetch from API.
    $courses_json = $this->fetchFromApi($url, $cid);

    return $courses_json;
  }

  /**
   * Fetches specific courses from one subject, in the order given.
   *
   * @param string $semester
   *   The semester code (e.g., 'FA26').
   * @param string $prefix
   *   One subject code (e.g., 'GOVT').
   * @param string $numbers
   *   Catalog numbers separated by commas or spaces (e.g., '1111, 2225').
   *
   * @return array|null
   *   Array of course data, or NULL if none of the courses were found.
   */
  public function getCoursesByNumber($semester, $prefix, $numbers) {
    $prefix = $this->splitSubjects($prefix)[0] ?? NULL;
    $wanted = array_values(array_filter(
      preg_split('/[\s,]+/', strtoupper(trim((string) $numbers))),
      fn($n) => preg_match('/^\d{4}[A-Z]?$/', $n)
    ));
    if (!$prefix || !$wanted) {
      return NULL;
    }

    // One request for the subject, then pick the courses out of it.
    $by_number = [];
    foreach ($this->getCoursesBySubject($semester, $prefix) ?? [] as $course) {
      $by_number[$course['catalogNbr']] ??= $course;
    }
    $courses = [];
    foreach (array_unique($wanted) as $number) {
      if (isset($by_number[$number])) {
        $courses[] = $by_number[$number];
      }
    }
    return $courses ?: NULL;
  }

  /**
   * Fetches courses matching a search term.
   *
   * With subjects, every course in those subjects whose title or description
   * contains the term, which is what the Class Roster website's search does.
   * Without subjects, a single roster-wide request; the API's own search only
   * looks at titles, so courses that mention the term only in the
   * description are not found this way.
   *
   * @param string $semester
   *   The semester code (e.g., 'FA26').
   * @param string $term
   *   The search term (e.g., 'Democracy').
   * @param string $subjects
   *   Optional comma-separated subject codes to search within.
   *
   * @return array|null
   *   Array of course data, or NULL if nothing matched.
   */
  public function getCoursesBySearch($semester, $term, $subjects = '') {
    $term = trim(preg_replace('/\s+/', ' ', (string) $term));
    if ($term === '' || !$this->isSemester($semester)) {
      return NULL;
    }

    if ($this->splitSubjects($subjects)) {
      $matches = array_filter(
        $this->getCoursesBySubject($semester, $subjects) ?? [],
        fn($course) => mb_stripos(strip_tags(($course['titleLong'] ?? '') . ' ' . ($course['description'] ?? '')), $term) !== FALSE
      );
      return $matches ? array_values($matches) : NULL;
    }

    $cid = "as_courses:{$semester}:search:" . md5(mb_strtolower($term));
    if (($cached = $this->fromCache($cid)) !== NULL) {
      return $cached ?: NULL;
    }

    // The API needs a subject unless a filter such as instructMode[] is
    // given, so every instruction mode stands in for "all subjects".
    $modes = implode('', array_map(fn($mode) => '&instructMode%5B%5D=' . $mode, self::ALL_INSTRUCTION_MODES));
    $url = self::API_BASE_URL . "?roster={$semester}&q=" . rawurlencode($term) . $modes;

    return $this->fetchFromApi($url, $cid);
  }

  /**
   * Splits a comma-separated subject list into valid, unique subject codes.
   *
   * @param string $subjects
   *   Subject codes such as 'MATH, psych'.
   *
   * @return string[]
   *   Upper-cased codes; anything that is not a subject code is dropped.
   */
  protected function splitSubjects($subjects) {
    $codes = array_map('trim', explode(',', strtoupper((string) $subjects)));
    return array_values(array_unique(array_filter($codes, fn($code) => preg_match('/^[A-Z][A-Z0-9]{1,7}$/', $code))));
  }

  /**
   * Checks a roster code such as FA26.
   *
   * @param string $semester
   *   The semester code.
   *
   * @return bool
   *   TRUE when it is a roster code.
   */
  protected function isSemester($semester) {
    return (bool) preg_match('/^(FA|SP|SU|WI)\d{2}$/', (string) $semester);
  }

  /**
   * Reads a cached result.
   *
   * @param string $cid
   *   The cache ID.
   *
   * @return array|null
   *   The cached classes; an empty array when the API is known to have none
   *   (see fetchFromApi()); NULL on a miss or anything that is not an array,
   *   so a broken entry is fetched again rather than served.
   */
  protected function fromCache($cid) {
    $cache = $this->cache->get($cid);
    return ($cache && is_array($cache->data)) ? $cache->data : NULL;
  }

  /**
   * Fetches data from the Cornell Classes API.
   *
   * "No classes" is an answer, not a failure: the API returns 404 for a
   * search with no results (an instructor who does not teach that term,
   * which is most faculty in winter), and sometimes 200 with no classes.
   * Both are cached as an empty array for the usual duration, so a page for
   * someone with no classes does not call the API on every build, and
   * neither is logged above debug. Other errors are logged and not cached.
   *
   * @param string $url
   *   The API URL to fetch from.
   * @param string $cid
   *   The cache ID to use for storing the result.
   *
   * @return array|null
   *   Array of course data, or NULL if there is none or an error occurred.
   */
  protected function fetchFromApi($url, $cid) {
    $config = $this->configFactory->get('as_courses.settings');
    $timeout = $config->get('api_timeout') ?? 10;
    $cache_duration = $config->get('cache_duration') ?? 3600;

    // Keep uncached requests at least MIN_REQUEST_INTERVAL apart, so a page
    // with several course lists stays within the API's usage limit.
    $wait = self::MIN_REQUEST_INTERVAL - (microtime(TRUE) - static::$lastRequest);
    if ($wait > 0) {
      usleep((int) ($wait * 1000000));
    }
    static::$lastRequest = microtime(TRUE);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'timeout' => $timeout,
        'connect_timeout' => $timeout,
      ]);
      $json = json_decode($response->getBody()->getContents(), TRUE);
    }
    catch (RequestException $e) {
      if ($e->hasResponse() && $e->getResponse()->getStatusCode() === 404) {
        $this->cacheNoClasses($url, $cid, $cache_duration);
        return NULL;
      }
      $this->logger->error('Failed to fetch courses from Cornell API: @message. URL: @url', [
        '@message' => $e->getMessage(),
        '@url' => $url,
      ]);
      return NULL;
    }
    catch (GuzzleException $e) {
      $this->logger->error('Failed to fetch courses from Cornell API: @message. URL: @url', [
        '@message' => $e->getMessage(),
        '@url' => $url,
      ]);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logger->error('Unexpected error fetching courses: @message. URL: @url', [
        '@message' => $e->getMessage(),
        '@url' => $url,
      ]);
      return NULL;
    }

    if (!is_array($json)) {
      $this->logger->warning('Unreadable response from Cornell API for URL: @url', [
        '@url' => $url,
      ]);
      return NULL;
    }
    if (empty($json['data']['classes'])) {
      $this->cacheNoClasses($url, $cid, $cache_duration);
      return NULL;
    }

    $courses_json = $json['data']['classes'];
    $this->cache->set($cid, $courses_json, time() + $cache_duration);
    return $courses_json;
  }

  /**
   * Caches a search that the API says has no classes.
   *
   * @param string $url
   *   The API URL that was fetched.
   * @param string $cid
   *   The cache ID.
   * @param int $cache_duration
   *   How long to keep it, in seconds.
   */
  protected function cacheNoClasses($url, $cid, $cache_duration) {
    // Not logged: most instructors have no classes in some term, so a log
    // line here is thousands of rows a day that crowd out real entries.
    $this->cache->set($cid, [], time() + $cache_duration);
  }

}
