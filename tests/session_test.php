<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests the session lifecycle with both Moodle course module representations.
 *
 * @package   mod_masterypractice
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_masterypractice;

use mod_masterypractice\session\service;

/**
 * Regression tests for the course module type accepted by the session service.
 *
 * @covers \mod_masterypractice\session\service
 */
final class session_test extends \advanced_testcase {
    /**
     * The same cm_info object used by session.php supports the entire lifecycle.
     */
    public function test_session_lifecycle_with_cm_info(): void {
        $this->assert_session_lifecycle(true);
    }

    /**
     * Existing callers using a database course module record remain supported.
     */
    public function test_session_lifecycle_with_stdclass(): void {
        $this->assert_session_lifecycle(false);
    }

    /**
     * Exercises start, resume, finish and repeated finish with real questions.
     *
     * @param bool $usecminfo Whether to use the cached course module object.
     */
    private function assert_session_lifecycle(bool $usecminfo): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $activity = $generator->create_module('masterypractice', [
            'course' => $course->id,
            'questionspersession' => 1,
            'minquestions' => 1,
            'maxquestions' => 1,
            'gradepolicy' => 'none',
        ]);
        $activity = $DB->get_record('masterypractice', ['id' => $activity->id], '*', MUST_EXIST);
        $record = get_coursemodule_from_instance('masterypractice', $activity->id, $course->id, false, MUST_EXIST);

        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category([
            'contextid' => \context_course::instance($course->id)->id,
        ]);
        $question = $questiongenerator->create_question('truefalse', 'true', ['category' => $category->id]);
        $now = time();
        $DB->insert_record('masterypractice_concepts', (object) [
            'masterypracticeid' => $activity->id,
            'sourcetype' => 'category',
            'sourceid' => $category->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $this->setUser($student);
        if ($usecminfo) {
            [, $cm] = get_course_and_cm_from_cmid($record->id, 'masterypractice');
            $this->assertInstanceOf(\cm_info::class, $cm);
        } else {
            $cm = $record;
            $this->assertInstanceOf(\stdClass::class, $cm);
        }

        $session = service::start($activity, $cm, $student->id, $now);
        $this->assertSame('inprogress', $session->state);
        $this->assertSame(1, (int) $session->questioncount);
        $this->assertGreaterThan(0, (int) $session->qubaid);

        $resumed = service::start($activity, $cm, $student->id, $now + 1);
        $this->assertEquals($session->id, $resumed->id);
        $this->assertEquals($session->qubaid, $resumed->qubaid);

        require_once($CFG->dirroot . '/question/engine/lib.php');
        $quba = \question_engine::load_questions_usage_by_activity($session->qubaid);
        $this->assertEquals(\context_module::instance($cm->id)->id, $quba->get_owning_context()->id);
        $this->assertEquals($question->id, $quba->get_question(1)->id);
        $quba->process_action(1, ['answer' => 1], $now + 5);
        \question_engine::save_questions_usage_by_activity($quba);

        $finished = service::finish($activity, $cm, $session->id, $student->id, [1 => 5], $now + 10);
        $this->assertSame('completed', $finished->state);
        $this->assertSame(1, (int) $finished->correctcount);
        $this->assertSame(1, (int) $finished->answeredcount);
        $this->assertEquals(100.0, (float) $finished->score);
        $this->assertEquals($now + 10, $finished->timecompleted);

        $stored = service::get($session->id, $activity->id, $student->id);
        $this->assertSame('completed', $stored->state);
        $this->assertEquals(100.0, (float) $stored->score);
        $row = $DB->get_record('masterypractice_squestions', ['sessionid' => $session->id], '*', MUST_EXIST);
        $this->assertEquals(1.0, (float) $row->fraction);
        $this->assertSame(5, (int) $row->responsetime);

        $repeated = service::finish($activity, $cm, $session->id, $student->id, [], $now + 20);
        $this->assertEquals($finished->id, $repeated->id);
        $this->assertEquals($finished->timecompleted, $repeated->timecompleted);
        $this->assertEquals(1, $DB->count_records('masterypractice_sessions', [
            'masterypracticeid' => $activity->id,
            'userid' => $student->id,
        ]));
        $this->assertEquals(1, $DB->get_field('masterypractice_qstate', 'reviewcount', [
            'masterypracticeid' => $activity->id,
            'userid' => $student->id,
            'entryid' => $row->entryid,
        ], MUST_EXIST));
    }
}
