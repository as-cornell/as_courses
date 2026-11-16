<?php

namespace Drupal\as_courses;

/**
 * Turns Class Roster API classes into the arrays the course templates use.
 */
class CourseRecords {

  /**
   * Term codes used in lastTermsOffered, as names.
   */
  const TERMS = ['FA' => 'Fall', 'SP' => 'Spring', 'SU' => 'Summer', 'WI' => 'Winter'];

  /**
   * Builds the list for a template: order, then the number of courses shown.
   *
   * @param array|null $courses
   *   Classes from the API.
   * @param int|string|null $courses_shown
   *   How many to show; empty shows them all.
   * @param string|null $list_order
   *   'random' to shuffle; anything else keeps the order given.
   *
   * @return array
   *   Course records for theming.
   */
  public static function build($courses, $courses_shown = NULL, $list_order = NULL) {
    $courses = array_values($courses ?? []);
    if ($list_order == 'random') {
      shuffle($courses);
    }
    if ((int) $courses_shown > 0) {
      $courses = array_slice($courses, 0, (int) $courses_shown);
    }
    return array_map([static::class, 'record'], $courses);
  }

  /**
   * Builds one course record.
   *
   * From the Fall 2025 roster on, catalogDistr and catalogWhenOffered are
   * always empty; their information is in crseAttrValueGroups and
   * lastTermsOffered, which are used in their place.
   *
   * @param array $course
   *   One class from the API.
   *
   * @return array
   *   The record: subject, number, title, description, offered, acadGroup,
   *   acadCareer and catalogDistr.
   */
  public static function record(array $course) {
    return [
      'subject' => $course['subject'] ?? '',
      'number' => $course['catalogNbr'] ?? '',
      'title' => $course['titleLong'] ?? '',
      'description' => $course['description'] ?? '',
      'offered' => !empty($course['catalogWhenOffered']) ? $course['catalogWhenOffered'] : static::lastTermsOffered($course['lastTermsOffered'] ?? ''),
      'acadGroup' => $course['acadGroup'] ?? '',
      'acadCareer' => $course['acadCareer'] ?? '',
      'catalogDistr' => !empty($course['catalogDistr']) ? $course['catalogDistr'] : static::distribution($course['crseAttrValueGroups'] ?? []),
    ];
  }

  /**
   * Turns lastTermsOffered ('2026FA, 2026SP') into 'Offered Fall 2026, Spring 2026'.
   *
   * @param string $terms
   *   The API value.
   *
   * @return string
   *   The terms as words, or an empty string.
   */
  public static function lastTermsOffered($terms) {
    $names = [];
    foreach (array_filter(array_map('trim', explode(',', (string) $terms))) as $term) {
      if (preg_match('/^(\d{4})(FA|SP|SU|WI)$/', $term, $m)) {
        $names[] = static::TERMS[$m[2]] . ' ' . $m[1];
      }
    }
    return $names ? 'Offered ' . implode(', ', $names) : '';
  }

  /**
   * Distribution requirements from crseAttrValueGroups, e.g. '(HA-AS, SBA-AS)'.
   *
   * @param array $groups
   *   The API value.
   *
   * @return string
   *   The codes, or an empty string.
   */
  public static function distribution(array $groups) {
    foreach ($groups as $group) {
      if (($group['attrDescr'] ?? '') === 'Distribution Requirements') {
        return (string) ($group['crseAttrValues'] ?? '');
      }
    }
    return '';
  }

}
