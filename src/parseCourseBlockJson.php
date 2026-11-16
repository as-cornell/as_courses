<?php

namespace Drupal\as_courses;

use Drupal\as_courses\Service\CoursesApiService;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Twig extension for the course block paragraph.
 */
class parseCourseBlockJson extends \Twig\Extension\AbstractExtension implements ContainerInjectionInterface {

  /**
   * The courses API service.
   *
   * @var \Drupal\as_courses\Service\CoursesApiService
   */
  protected $coursesApi;

  /**
   * Constructs a parseCourseBlockJson object.
   *
   * @param \Drupal\as_courses\Service\CoursesApiService $courses_api
   *   The courses API service.
   */
  public function __construct(CoursesApiService $courses_api) {
    $this->coursesApi = $courses_api;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('as_courses.api')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getName() {
    return 'as_courses.parse.course_block';
  }

  /**
   * {@inheritdoc}
   */
  public function getFunctions() {
    return [
      new \Twig\TwigFunction('parse_course_block_json', [$this, 'parse_course_block_json']),
    ];
  }

  /**
   * Lists the courses a course block asks for.
   *
   * The first of these that the block fills in decides the list:
   * - course prefix and course numbers: those courses, in the order given;
   * - search term: courses matching it, within the subjects if any are given
   *   (title and description), otherwise across the roster (titles only);
   * - subjects (or a course prefix alone): every course in those subjects.
   *
   * @param string $semester
   *   The semester code (e.g., 'FA26').
   * @param string $subjects
   *   Comma-separated subject codes.
   * @param string $prefix
   *   One subject code for specific courses.
   * @param string $numbers
   *   Catalog numbers for specific courses, separated by commas.
   * @param string $search
   *   A search term.
   * @param int|string $courses_shown
   *   How many to show; empty shows them all.
   * @param string $list_order
   *   'random' to shuffle.
   *
   * @return array
   *   Course records for theming.
   */
  public function parse_course_block_json($semester, $subjects, $prefix = '', $numbers = '', $search = '', $courses_shown = NULL, $list_order = NULL) {
    if (trim((string) $prefix) !== '' && trim((string) $numbers) !== '') {
      $courses = $this->coursesApi->getCoursesByNumber($semester, $prefix, $numbers);
    }
    elseif (trim((string) $search) !== '') {
      $courses = $this->coursesApi->getCoursesBySearch($semester, $search, $subjects);
    }
    else {
      $courses = $this->coursesApi->getCoursesBySubject($semester, trim((string) $subjects) !== '' ? $subjects : $prefix);
    }
    return CourseRecords::build($courses, $courses_shown, $list_order);
  }

}
