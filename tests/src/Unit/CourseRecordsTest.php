<?php

namespace Drupal\Tests\as_courses\Unit;

use Drupal\as_courses\CourseRecords;
use Drupal\Tests\UnitTestCase;

/**
 * Unit tests for CourseRecords.
 *
 * @group as_courses
 * @coversDefaultClass \Drupal\as_courses\CourseRecords
 */
class CourseRecordsTest extends UnitTestCase {

  /**
   * Tests the fallbacks for fields the Fall 2025 rosters leave empty.
   *
   * @covers ::record
   * @covers ::lastTermsOffered
   * @covers ::distribution
   */
  public function testRecordUsesNewElements() {
    $record = CourseRecords::record([
      'subject' => 'GOVT',
      'catalogNbr' => '1111',
      'titleLong' => 'Intro to American Government',
      'catalogWhenOffered' => NULL,
      'catalogDistr' => NULL,
      'lastTermsOffered' => '2026FA, 2026SP',
      'crseAttrValueGroups' => [
        ['attrDescr' => 'Course Fee', 'crseAttrValues' => 'X'],
        ['attrDescr' => 'Distribution Requirements', 'crseAttrValues' => '(SBA-AS), (SSC-AS)'],
      ],
    ]);

    $this->assertEquals('Offered Fall 2026, Spring 2026', $record['offered']);
    $this->assertEquals('(SBA-AS), (SSC-AS)', $record['catalogDistr']);
  }

  /**
   * Tests that legacy rosters keep their own values.
   *
   * @covers ::record
   */
  public function testRecordKeepsLegacyValues() {
    $record = CourseRecords::record([
      'catalogWhenOffered' => 'Fall, Spring.',
      'catalogDistr' => '(HA-AS)',
      'lastTermsOffered' => '2024FA',
    ]);

    $this->assertEquals('Fall, Spring.', $record['offered']);
    $this->assertEquals('(HA-AS)', $record['catalogDistr']);
  }

  /**
   * Tests the number of courses shown.
   *
   * @covers ::build
   */
  public function testBuildLimitsCount() {
    $courses = [['catalogNbr' => '1'], ['catalogNbr' => '2'], ['catalogNbr' => '3']];

    $this->assertCount(2, CourseRecords::build($courses, '2'));
    $this->assertCount(3, CourseRecords::build($courses, ''));
    $this->assertSame([], CourseRecords::build(NULL, 5));
  }

}
