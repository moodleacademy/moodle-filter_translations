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

namespace filter_translations;

use core_question\local\bank\question_version_status;

/**
 * Tests for exporting question text for translation.
 *
 * @package    filter_translations
 * @copyright  2026 Moodle Pty Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(question_exporter::class)]
final class question_exporter_test extends \advanced_testcase {
    /**
     * Wrap text in a paragraph with a translation hash, as the editor does.
     *
     * @param string $text
     * @return array editor field value
     */
    private function hashed(string $text): array {
        return ['text' => "<p>{$text}<span data-translationhash=\"" . md5($text) . '"></span></p>', 'format' => FORMAT_HTML];
    }

    /**
     * Create a question in an activity of the course.
     *
     * @param \stdClass $activity
     * @param string $text question text
     * @param array $overrides other question fields
     * @param string $qtype
     * @param string $which example question of that type
     * @return \stdClass the question
     */
    private function create_question(
        \stdClass $activity,
        string $text,
        array $overrides = [],
        string $qtype = 'multichoice',
        string $which = 'one_of_four',
    ): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(['contextid' => \context_module::instance($activity->cmid)->id]);
        return $generator->create_question(
            $qtype,
            $which,
            $overrides + ['category' => $category->id, 'questiontext' => $this->hashed($text)],
        );
    }

    /**
     * Get the exported rows for a course, keyed by hash.
     *
     * @param \stdClass $course
     * @param array $translated records of existing translations, keyed by hash
     * @return array
     */
    private function export(\stdClass $course, array $translated = []): array {
        $filter = new text_filter(\context_system::instance(), []);
        return array_column(question_exporter::get_rows($course, 'de', $translated, $filter), null, 0);
    }

    public function test_exports_all_text_of_a_question_bank_question(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Question', [
            'generalfeedback' => $this->hashed('General feedback'),
            'correctfeedback' => $this->hashed('Correct feedback'),
            'partiallycorrectfeedback' => $this->hashed('Partially correct feedback'),
            'incorrectfeedback' => $this->hashed('Incorrect feedback'),
            'answer' => [$this->hashed('Answer one'), $this->hashed('Answer two')],
            'fraction' => ['1.0', '0.0'],
            'feedback' => [$this->hashed('Feedback one'), $this->hashed('Feedback two')],
            'noanswers' => 2,
            'hint' => [$this->hashed('Hint')],
        ]);

        $rows = $this->export($course);

        $expected = ['Question', 'General feedback', 'Correct feedback', 'Partially correct feedback', 'Incorrect feedback',
            'Answer one', 'Answer two', 'Feedback one', 'Feedback two', 'Hint'];
        $this->assertEqualsCanonicalizing(array_map('md5', $expected), array_keys($rows));
        $this->assertSame(
            [md5('Question'), '<p>Question</p>', '', 'de', \context_course::instance($course->id)->id],
            $rows[md5('Question')],
        );
    }

    public function test_leaves_out_translated_text(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Translated');
        $this->create_question($bank, 'Untranslated');

        $rows = $this->export($course, [md5('Translated') => (object) ['md5key' => md5('Translated')]]);

        $this->assertSame([md5('Untranslated')], array_keys($rows));
    }

    public function test_exports_questions_stored_in_a_quiz(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->create_question($quiz, 'In the quiz');

        $this->assertSame([md5('In the quiz')], array_keys($this->export($course)));
    }

    public function test_leaves_out_quiz_questions_for_users_who_cannot_preview_the_quiz(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->create_question($quiz, 'In the quiz');

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertSame([], $this->export($course));

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'teacher'));
        $this->assertSame([md5('In the quiz')], array_keys($this->export($course)));
    }

    public function test_leaves_out_banks_the_user_cannot_open(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Question');

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertSame([], $this->export($course));

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'teacher'));
        $this->assertSame([md5('Question')], array_keys($this->export($course)));
    }

    public function test_exports_only_the_latest_version(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $question = $this->create_question($bank, 'First version');
        $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question($question, null, ['questiontext' => $this->hashed('Second version')]);

        $this->assertSame([md5('Second version')], array_keys($this->export($course)));
    }

    public function test_exports_the_version_learners_see_when_there_is_a_newer_draft(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $question = $this->create_question($bank, 'Ready version');
        $draft = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question($question, null, ['questiontext' => $this->hashed('Draft version')]);
        $DB->set_field('question_versions', 'status', question_version_status::QUESTION_STATUS_DRAFT, ['questionid' => $draft->id]);

        $this->assertSame([md5('Ready version')], array_keys($this->export($course)));
    }

    public function test_exports_deleted_questions_only_while_a_quiz_shows_them(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $question = $this->create_question($bank, 'Deleted');
        quiz_add_quiz_question($question->id, $quiz);
        question_delete_question($question->id);
        $this->assertSame([md5('Deleted')], array_keys($this->export($course)));

        \mod_quiz\quiz_settings::create($quiz->id)->get_structure()->remove_slot(1);
        $this->assertSame([], $this->export($course));
    }

    public function test_exports_an_older_version_that_a_quiz_uses(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $question = $this->create_question($bank, 'First version');
        quiz_add_quiz_question($question->id, $quiz);
        $DB->set_field('question_references', 'version', 1, ['component' => 'mod_quiz', 'questionarea' => 'slot']);
        $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question($question, null, ['questiontext' => $this->hashed('Second version')]);

        $this->assertSame([md5('Second version'), md5('First version')], array_keys($this->export($course)));
    }

    public function test_exports_the_previous_version_when_the_latest_is_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $question = $this->create_question($bank, 'First version');
        $latest = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question($question, null, ['questiontext' => $this->hashed('Second version')]);
        $hidden = question_version_status::QUESTION_STATUS_HIDDEN;
        $DB->set_field('question_versions', 'status', $hidden, ['questionid' => $latest->id]);

        $this->assertSame([md5('First version')], array_keys($this->export($course)));
    }

    public function test_exports_one_row_for_a_duplicated_question_with_different_text(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $copied = $this->hashed('Capital of France?');
        $this->create_question($bank, 'Replaced', ['questiontext' => $copied]);
        $copied['text'] = str_replace('France', 'Spain', $copied['text']);
        $this->create_question($bank, 'Replaced', ['questiontext' => $copied]);

        $filter = new text_filter(\context_system::instance(), []);
        $rows = question_exporter::get_rows($course, 'de', [], $filter);
        $this->assertSame(['<p>Capital of France?</p>'], array_column($rows, 1));
    }

    public function test_exports_the_newest_text_of_versions_that_share_a_hash(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $text = $this->hashed('Old wording');
        $question = $this->create_question($bank, 'Replaced', ['questiontext' => $text]);
        quiz_add_quiz_question($question->id, $quiz);
        $DB->set_field('question_references', 'version', 1, ['component' => 'mod_quiz', 'questionarea' => 'slot']);
        $text['text'] = str_replace('Old', 'New', $text['text']);
        $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question($question, null, ['questiontext' => $text]);

        $filter = new text_filter(\context_system::instance(), []);
        $rows = question_exporter::get_rows($course, 'de', [], $filter);
        $this->assertSame(['<p>New wording</p>'], array_column($rows, 1));
    }

    /**
     * Test that a hash is left out if a translation would break any of the texts that share it.
     *
     * @param bool $imagefirst whether the text with an image is found first
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('image_order_provider')]
    public function test_leaves_out_a_hash_shared_with_text_that_cannot_be_translated(bool $imagefirst): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $plain = $this->hashed('Name this city');
        $image = $plain;
        $image['text'] .= '<img src="@@PLUGINFILE@@/city.png" alt="City">';
        foreach ($imagefirst ? [$image, $plain] : [$plain, $image] as $text) {
            $this->create_question($bank, 'Replaced', ['questiontext' => $text]);
        }
        $this->create_question($bank, 'Other question');

        $this->assertSame([md5('Other question')], array_keys($this->export($course)));
    }

    /**
     * The order in which the texts are found.
     *
     * @return array[]
     */
    public static function image_order_provider(): array {
        return [
            'Text with an image first' => ['imagefirst' => true],
            'Text with an image last' => ['imagefirst' => false],
        ];
    }

    public function test_exports_maths_in_questions_without_placeholders(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'What is \(\frac{1}{2}\) of 10?');

        $this->assertSame([md5('What is \(\frac{1}{2}\) of 10?')], array_keys($this->export($course)));
    }

    /**
     * Test that one damaged question doesn't stop the export or print into the file.
     *
     * @param string $qtype
     * @param string $which
     * @param string $table the table of the missing record
     * @param string $field
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('damaged_question_provider')]
    public function test_damaged_question_does_not_stop_the_export(
        string $qtype,
        string $which,
        string $table,
        string $field,
    ): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $damaged = $this->create_question($bank, 'Damaged', [], $qtype, $which);
        $this->create_question($bank, 'Fine');
        $DB->delete_records($table, [$field => $damaged->id]);

        $this->expectOutputString('');
        $this->assertArrayHasKey(md5('Fine'), $this->export($course));
    }

    /**
     * Questions with a missing database record.
     *
     * @return array[]
     */
    public static function damaged_question_provider(): array {
        return [
            'Matching' => ['qtype' => 'match', 'which' => 'foursubq', 'table' => 'qtype_match_options', 'field' => 'questionid'],
            'True/false' => ['qtype' => 'truefalse', 'which' => 'true', 'table' => 'question_truefalse', 'field' => 'question'],
        ];
    }

    public function test_leaves_out_text_with_embedded_files(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Look at this: <img src="@@PLUGINFILE@@/diagram.png" alt="Diagram">', [
            'generalfeedback' => $this->hashed('General feedback'),
        ]);

        $this->assertSame([md5('General feedback')], array_keys($this->export($course)));
    }

    public function test_exports_the_prompts_of_matching_questions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Match these', [
            'noanswers' => 2,
            'subquestions' => [$this->hashed('Prompt one'), $this->hashed('Prompt two')],
            'subanswers' => ['One', 'Two'],
        ], 'match', 'foursubq');

        $this->assertEqualsCanonicalizing(
            array_map('md5', ['Match these', 'Prompt one', 'Prompt two']),
            array_keys($this->export($course)),
        );
    }

    /**
     * Test text with placeholders that Moodle replaces when it displays the question.
     *
     * @param string $qtype
     * @param string $which
     * @param string $text
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('placeholder_provider')]
    public function test_leaves_out_text_with_placeholders(string $qtype, string $which, string $text): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $question = $this->create_question($bank, 'Replaced below', [], $qtype, $which);
        $DB->update_record('question', [
            'id' => $question->id,
            'questiontext' => $this->hashed($text)['text'],
            'generalfeedback' => $this->hashed('General feedback')['text'],
        ]);
        \question_bank::notify_question_edited($question->id);

        $this->assertSame([md5('General feedback')], array_keys($this->export($course)));
    }

    /**
     * Question types with placeholders in their text.
     *
     * @return array[]
     */
    public static function placeholder_provider(): array {
        return [
            'Embedded answers' => ['qtype' => 'multianswer', 'which' => 'twosubq', 'text' => 'The {#1} and the {#2}'],
            'Select missing words' => ['qtype' => 'gapselect', 'which' => 'missingchoiceno', 'text' => 'The [[1]] sat'],
            'Drag and drop into text' => ['qtype' => 'ddwtos', 'which' => 'fox', 'text' => 'The [[1]] brown'],
            'Calculated' => ['qtype' => 'calculated', 'which' => 'sum', 'text' => 'What is {a} + {b}?'],
            'Calculated with maths' => ['qtype' => 'calculated', 'which' => 'sum', 'text' => 'Use \(\frac{1}{2}\)'],
            'Calculated simple' => ['qtype' => 'calculatedsimple', 'which' => 'sumwithvariants', 'text' => 'What is {a} + {b}?'],
            'Calculated multichoice' => ['qtype' => 'calculatedmulti', 'which' => 'singleresponse', 'text' => 'It is {={a}+{b}}'],
        ];
    }

    public function test_exports_text_that_only_looks_like_a_placeholder(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'What do {#1}, [[1]] and {a} mean?');

        $this->assertSame([md5('What do {#1}, [[1]] and {a} mean?')], array_keys($this->export($course)));
    }

    public function test_exports_text_shared_by_questions_once(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, 'Shared');
        $this->create_question($bank, 'Shared');

        $filter = new text_filter(\context_system::instance(), []);
        $this->assertCount(1, question_exporter::get_rows($course, 'de', [], $filter));
    }

    public function test_leaves_out_a_hash_without_text(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $this->create_question($bank, '');

        $this->assertSame([], $this->export($course));
    }

    public function test_exports_subcategories_of_every_bank(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        foreach (['First bank', 'Second bank'] as $name) {
            $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
            $contextid = \context_module::instance($bank->cmid)->id;
            $parent = $generator->create_question_category(['contextid' => $contextid]);
            $child = $generator->create_question_category(['contextid' => $contextid, 'parent' => $parent->id]);
            $generator->create_question('truefalse', null, ['category' => $child->id, 'questiontext' => $this->hashed($name)]);
        }

        $this->assertEqualsCanonicalizing(array_map('md5', ['First bank', 'Second bank']), array_keys($this->export($course)));
    }

    public function test_leaves_out_hidden_activities_the_user_cannot_see(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'visible' => 0]);
        $this->create_question($quiz, 'Hidden quiz');
        $user = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        $this->setUser($user);
        $this->assertSame([md5('Hidden quiz')], array_keys($this->export($course)));

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($course->id);
        assign_capability('moodle/course:viewhiddenactivities', CAP_PROHIBIT, $roleid, $context, true);
        // The course details are cached for each user during a request.
        get_fast_modinfo($course, 0, true);
        $this->assertSame([], $this->export($course));
    }

    public function test_leaves_out_questions_in_other_courses(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $othercourse = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $othercourse->id]);
        $this->create_question($bank, 'Elsewhere');

        $this->assertSame([], $this->export($course));
    }
}
