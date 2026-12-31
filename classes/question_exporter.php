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
 * Collects the text of a course's questions for the translation export.
 *
 * @package    filter_translations
 * @copyright  2026 Moodle Pty Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_exporter {
    /**
     * Placeholders that Moodle replaces with answer fields or numbers before the text is translated, by question type.
     *
     * A translation would show the placeholders instead, and could make the question impossible to answer.
     */
    private const PLACEHOLDERS = [
        'multianswer' => '/\{#\d+\}/',
        'gapselect' => '/\[\[\d+\]\]/',
        'ddwtos' => '/\[\[\d+\]\]/',
        'calculated' => '/\{[^{}]+\}/',
        'calculatedsimple' => '/\{[^{}]+\}/',
        'calculatedmulti' => '/\{[^{}]+\}/',
    ];

    /** Core question types without placeholders. For any other type, text that seems to have placeholders is left out. */
    private const WITHOUT_PLACEHOLDERS = [
        'ddimageortext', 'ddmarker', 'description', 'essay', 'match', 'multichoice', 'numerical', 'ordering', 'randomsamatch',
        'shortanswer', 'truefalse',
    ];

    /**
     * Get an export row for each untranslated hash in the course's question banks and quizzes.
     *
     * @param \stdClass $course
     * @param string $targetlanguage
     * @param array $translated existing translations in the target language, keyed by hash
     * @param text_filter $filter
     * @return array[] rows of hash, text, empty translation, language and context id
     */
    public static function get_rows(\stdClass $course, string $targetlanguage, array $translated, text_filter $filter): array {
        $coursecontextid = \context_course::instance($course->id)->id;
        $rows = [];
        $excluded = [];
        foreach (self::get_question_ids(self::get_context_ids($course)) as $questionid) {
            $question = self::load_question($questionid);
            if (!$question) {
                continue;
            }
            foreach (self::get_texts($question) as $text) {
                $hash = $filter->findandremovehash($text);
                if (empty($hash) || trim($text) === '' || array_key_exists($hash, $translated)) {
                    continue;
                }
                if (!self::can_be_translated($question->qtype, $text)) {
                    $excluded[$hash] = true;
                }
                // Only one translation can be imported for each hash. The newest version of a question comes first.
                $rows[$hash] ??= [$hash, $text, '', $targetlanguage, $coursecontextid];
            }
        }
        // A translation is shown for every text with the same hash, so it must be safe for all of them.
        return array_values(array_diff_key($rows, $excluded));
    }

    /**
     * Get the contexts of the question banks and quizzes whose questions the user may see.
     *
     * @param \stdClass $course
     * @return int[]
     */
    private static function get_context_ids(\stdClass $course): array {
        $contextids = [];
        $modinfo = get_fast_modinfo($course);
        foreach ($modinfo->get_instances_of('qbank') as $cm) {
            if ($cm->uservisible) {
                $contextids[] = $cm->context->id;
            }
        }
        foreach ($modinfo->get_instances_of('quiz') as $cm) {
            // Students can open a quiz, so being able to open it is not enough to export its answers.
            if ($cm->uservisible && has_capability('mod/quiz:preview', $cm->context)) {
                $contextids[] = $cm->context->id;
            }
        }
        return $contextids;
    }

    /**
     * Get the versions of each question that quizzes show.
     *
     * That is the latest one that isn't a draft, and any older one that a quiz is set to use.
     *
     * Deleted questions are only hidden while they are in use, so they are included while something such as a quiz refers to them.
     *
     * @param int[] $contextids
     * @return int[]
     */
    private static function get_question_ids(array $contextids): array {
        global $DB;

        if (!$contextids) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED);
        $params['draft'] = question_version_status::QUESTION_STATUS_DRAFT;
        $params['hidden'] = question_version_status::QUESTION_STATUS_HIDDEN;
        $sql = "SELECT q.id, qbe.questioncategoryid, qbe.id AS entryid, qv.version
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                 WHERE qc.contextid {$insql}
                   AND q.parent = 0
                   AND (qv.version = (SELECT MAX(v.version)
                                        FROM {question_versions} v
                                       WHERE v.questionbankentryid = qbe.id
                                             AND v.status <> :draft
                                             AND (v.status <> :hidden
                                                  OR EXISTS (SELECT 1
                                                               FROM {question_references} qr
                                                              WHERE qr.questionbankentryid = qbe.id)))
                        OR EXISTS (SELECT 1
                                     FROM {question_references} qr
                                    WHERE qr.questionbankentryid = qbe.id
                                          AND qr.version = qv.version))
              ORDER BY qbe.questioncategoryid, qbe.id, qv.version DESC";
        return array_keys($DB->get_records_sql($sql, $params));
    }

    /**
     * Load a question with its answers, feedback and hints.
     *
     * @param int $questionid
     * @return \stdClass|null null if the question is damaged or its type isn't installed
     */
    private static function load_question(int $questionid): ?\stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/question/engine/bank.php');

        $question = $DB->get_record('question', ['id' => $questionid], '*', MUST_EXIST);
        if (!\question_bank::is_qtype_installed($question->qtype)) {
            return null;
        }

        // Some question types print an error or throw one if a record is missing. Neither may end up in the exported file.
        ob_start();
        try {
            $loaded = \question_bank::get_qtype($question->qtype)->get_question_options($question);
        } catch (\Throwable $e) {
            $loaded = false;
        } finally {
            ob_end_clean();
        }
        return $loaded === false ? null : $question;
    }

    /**
     * Check that a question would still work if this text was replaced by an imported translation.
     *
     * @param string $qtype
     * @param string $text
     * @return bool
     */
    private static function can_be_translated(string $qtype, string $text): bool {
        // File links in questions differ for each attempt, so they would be broken in an imported translation.
        if (str_contains($text, '@@PLUGINFILE@@')) {
            return false;
        }
        if (in_array($qtype, self::WITHOUT_PLACEHOLDERS)) {
            return true;
        }
        return !preg_match(self::PLACEHOLDERS[$qtype] ?? '/\[\[[^\[\]]+\]\]|\{[^{}]+\}/', $text);
    }

    /**
     * Get all the translatable text of a question.
     *
     * @param \stdClass $question
     * @return string[]
     */
    private static function get_texts(\stdClass $question): array {
        $texts = [
            $question->questiontext,
            $question->generalfeedback,
            $question->options->correctfeedback ?? '',
            $question->options->partiallycorrectfeedback ?? '',
            $question->options->incorrectfeedback ?? '',
        ];
        foreach ($question->options->answers ?? [] as $answer) {
            $texts[] = $answer->answer ?? '';
            $texts[] = $answer->feedback ?? '';
        }
        // Prompts of matching questions.
        foreach ($question->options->subquestions ?? [] as $subquestion) {
            $texts[] = $subquestion->questiontext ?? '';
        }
        foreach ($question->hints ?? [] as $hint) {
            $texts[] = $hint->hint ?? '';
        }
        return $texts;
    }
}
