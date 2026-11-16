<?php

namespace Drupal\as_courses;

use Drupal\as_courses\Service\CoursesApiService;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Twig extension for parsing courses JSON data.
 */
class parseCoursesJson extends \Twig\Extension\AbstractExtension implements ContainerInjectionInterface {

  /**
   * The courses API service.
   *
   * @var \Drupal\as_courses\Service\CoursesApiService
   */
  protected $coursesApi;

  /**
   * Constructs a parseCoursesJson object.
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
   * Let Drupal know the name of custom extension
   */
  public function getName()
  {
    return 'as_courses.parse.json';
  }


  /**
   * {@inheritdoc}
   * Return custom twig function to Drupal
   */
  public function getFunctions()
  {
    return [
      new \Twig\TwigFunction('parse_courses_json', [$this, 'parse_courses_json']),
    ];
  }

  /**
   * Parses courses JSON data into array for theming
   *
   *
   * @return array $course_record
   *   data in array for theming
   */
  public function parse_courses_json($semester,$subjects,$courses_shown,$list_order)
  {
    $courses_json = $this->coursesApi->getCoursesBySubject($semester, $subjects);
    return CourseRecords::build($courses_json, $courses_shown, $list_order);
  }
}
