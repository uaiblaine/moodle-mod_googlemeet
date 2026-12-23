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

namespace mod_googlemeet;

use core_question\local\bank\question_version_status;
use mod_googlemeet\local\sync_log;
use moodle_exception;
use moodle_url;
use question_bank;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/engine/bank.php');

/**
 * Question-bank integration for per-recording AI practice questions.
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_service {
    /** @var string Prefix of the per-recording question tag (followed by the local recording id). */
    public const TAG_PREFIX = 'googlemeet-rec-';

    /** @var string Prefix used to park tags whose recording was not part of a restore. */
    public const ORPHAN_TAG_PREFIX = 'googlemeet-orphan-rec-';

    /** @var string Prefix of the activity category idnumber (followed by the course-module id). */
    public const CATEGORY_IDNUMBER_PREFIX = 'googlemeet_cm_';

    /**
     * Build the deterministic tag used to bind questions to one recording.
     *
     * @param int $recordingid Recording id.
     * @return string
     */
    public static function tag_for_recording(int $recordingid): string {
        return self::TAG_PREFIX . $recordingid;
    }

    /**
     * Build the deterministic idnumber of the activity question category.
     *
     * @param int $cmid Course-module id.
     * @return string
     */
    public static function category_idnumber(int $cmid): string {
        return self::CATEGORY_IDNUMBER_PREFIX . $cmid;
    }

    /**
     * SQL condition keeping only the latest version of each question bank entry.
     *
     * Core's question editor saves an edit as a new question row and version, re-tags the new
     * question id and leaves the old version with its recording tag, so every query that reads
     * recording questions through the tag must drop the superseded versions. The status filter
     * applies afterwards: a newer draft hides an older published version, unlike core's random
     * loader, which takes the latest ready version. {@see local\list_aggregates::published_question_counts()}
     * and {@see local\practice_attempts::get_ready_question_map()} must use the same rule.
     *
     * @param string $qv Alias of {question_versions} in the outer query.
     * @param string $qbe Alias of {question_bank_entries} in the outer query.
     * @return string SQL fragment starting with AND.
     */
    public static function latest_version_sql(string $qv = 'qv', string $qbe = 'qbe'): string {
        return " AND {$qv}.version = (SELECT MAX(lv.version)
                                        FROM {question_versions} lv
                                       WHERE lv.questionbankentryid = {$qbe}.id)";
    }

    /**
     * Re-bind the private question bank of a restored/duplicated activity.
     *
     * Core restore copies the module-context categories, questions (with their draft/ready
     * status) and tags verbatim, so after a restore:
     *  - the category idnumber still carries the original course-module id, and
     *  - each question is still tagged with the original recording id.
     * This rewrites both to the new ids. It only touches categories/questions that live in the
     * given (new) module context, so it can never modify the source activity. It must run exactly
     * once per restore (from the restore step's after_restore()): the tag rewrite relies on the
     * restore id mappings and is not idempotent.
     *
     * Tags whose recording was not part of the restore (e.g. a recording in the trash, which is not
     * backed up) are renamed to the orphan prefix so they can never collide with a recording id
     * that exists on the target site.
     *
     * @param \context_module $context New module context.
     * @param int $oldcmid Course-module id of the activity in the backup.
     * @param callable $recordingmapper fn(int $oldrecordingid): int|false|null new local recording id.
     * @return array{categories: int, questions: int, orphans: int} Counters, for logging/tests.
     */
    public static function remap_restored_questions(\context_module $context, int $oldcmid, callable $recordingmapper): array {
        global $DB;

        $stats = ['categories' => 0, 'questions' => 0, 'orphans' => 0];
        $newcmid = (int)$context->instanceid;

        // 1. Category idnumber: googlemeet_cm_<old cmid> -> googlemeet_cm_<new cmid>.
        $newidnumber = self::category_idnumber($newcmid);
        if (
            $oldcmid !== $newcmid
                && !$DB->record_exists('question_categories', ['contextid' => $context->id, 'idnumber' => $newidnumber])
        ) {
            $category = $DB->get_record(
                'question_categories',
                ['contextid' => $context->id, 'idnumber' => self::category_idnumber($oldcmid)],
                'id'
            );
            if ($category) {
                $DB->set_field('question_categories', 'idnumber', $newidnumber, ['id' => $category->id]);
                $stats['categories']++;
            }
        }

        // 2. Per-recording tags of every question in this module context.
        $sql = "SELECT ti.id, ti.itemid, t.name
                  FROM {tag_instance} ti
                  JOIN {tag} t ON t.id = ti.tagid
                 WHERE ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND " . $DB->sql_like('t.name', ':prefix', false, false) . "
                   AND ti.itemid IN (
                        SELECT qv.questionid
                          FROM {question_versions} qv
                          JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                          JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                         WHERE qc.contextid = :contextid)";
        $rows = $DB->get_records_sql($sql, [
            'component' => 'core_question',
            'itemtype' => 'question',
            'prefix' => $DB->sql_like_escape(self::TAG_PREFIX) . '%',
            'contextid' => $context->id,
        ]);

        $byquestion = [];
        foreach ($rows as $row) {
            if (preg_match('/^' . preg_quote(self::TAG_PREFIX, '/') . '(\d+)$/', \core_text::strtolower($row->name), $m)) {
                $byquestion[(int)$row->itemid][] = (int)$m[1];
            }
        }

        foreach ($byquestion as $questionid => $oldrecordingids) {
            $newnames = [];
            foreach ($oldrecordingids as $oldrecordingid) {
                $newrecordingid = (int)$recordingmapper($oldrecordingid);
                if ($newrecordingid > 0) {
                    $newnames[] = self::tag_for_recording($newrecordingid);
                } else {
                    $newnames[] = self::ORPHAN_TAG_PREFIX . $oldrecordingid;
                    $stats['orphans']++;
                }
            }
            // Remove every old binding first, then add the new ones: a chain such as 5->9, 9->12
            // must not drop the freshly added "9" tag.
            foreach ($oldrecordingids as $oldrecordingid) {
                \core_tag_tag::remove_item_tag(
                    'core_question',
                    'question',
                    $questionid,
                    self::tag_for_recording($oldrecordingid)
                );
            }
            foreach (array_unique($newnames) as $name) {
                \core_tag_tag::add_item_tag('core_question', 'question', $questionid, $context, $name);
            }
            $stats['questions']++;
        }

        return $stats;
    }

    /**
     * Get or create this activity's module-context question category.
     *
     * Creating takes a lock and looks again under it, so two tasks end with one category. Call it with $create
     * before opening a transaction: the lock ends here, and the other task must then see the row.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param bool $create Create when missing.
     * @return stdClass|null
     */
    public function get_category(stdClass $googlemeet, stdClass $cm, \context_module $context, bool $create): ?stdClass {
        global $DB;

        $idnumber = self::category_idnumber((int)$cm->id);
        $conditions = ['contextid' => $context->id, 'idnumber' => $idnumber];
        $category = $DB->get_record('question_categories', $conditions);
        if (!$category) {
            $category = $this->adopt_stale_category($context, $idnumber);
        }
        if ($category || !$create) {
            return $category ?: null;
        }

        $factory = \core\lock\lock_config::get_lock_factory('mod_googlemeet');
        $lock = $factory->get_lock('question_category_' . $context->id, 10);
        if (!$lock) {
            throw new gemini_transient_exception('The question category is being created by another task');
        }
        try {
            return $DB->get_record('question_categories', $conditions)
                ?: $this->create_category($googlemeet, $context, $idnumber);
        } finally {
            $lock->release();
        }
    }

    /**
     * Create the activity's question category. The caller holds the lock and has checked that there is none.
     *
     * @param stdClass $googlemeet Activity record.
     * @param \context_module $context Module context.
     * @param string $idnumber Its idnumber.
     * @return stdClass
     */
    private function create_category(stdClass $googlemeet, \context_module $context, string $idnumber): stdClass {
        global $DB;

        $topcategory = question_get_top_category($context->id, true);
        if (!$topcategory) {
            throw new moodle_exception('error');
        }

        $category = new stdClass();
        $category->parent = $topcategory->id;
        $category->contextid = $context->id;
        $category->name = shorten_text(get_string('question_category_name', 'googlemeet', format_string($googlemeet->name)), 1333);
        $category->info = '';
        $category->infoformat = FORMAT_HTML;
        $category->sortorder = 999;
        $category->stamp = make_unique_id_code();
        $category->idnumber = $idnumber;
        $category->id = $DB->insert_record('question_categories', $category);

        $event = \core\event\question_category_created::create_from_question_category_instance((object) [
            'id' => $category->id,
            'contextid' => $context->id,
        ]);
        $event->trigger();

        return $category;
    }

    /**
     * Self-heal: adopt a category of this module context whose idnumber still points at another cmid.
     *
     * This happens when the activity was restored/duplicated by a version without the restore
     * remap, or the remap could not run. Only an unambiguous match (exactly one category of this
     * very module context with the googlemeet_cm_ prefix) is adopted, so questions of another
     * activity can never be picked up (categories are always filtered by this context id).
     *
     * @param \context_module $context Module context.
     * @param string $idnumber Expected idnumber for the current cmid.
     * @return stdClass|null
     */
    protected function adopt_stale_category(\context_module $context, string $idnumber): ?stdClass {
        global $DB;

        $select = 'contextid = :contextid AND parent <> 0 AND ' .
            $DB->sql_like('idnumber', ':prefix', false, false);
        $candidates = $DB->get_records_select('question_categories', $select, [
            'contextid' => $context->id,
            'prefix' => $DB->sql_like_escape(self::CATEGORY_IDNUMBER_PREFIX) . '%',
        ]);
        if (count($candidates) !== 1) {
            return null;
        }
        $category = reset($candidates);
        $DB->set_field('question_categories', 'idnumber', $idnumber, ['id' => $category->id]);
        $category->idnumber = $idnumber;

        return $category;
    }

    /**
     * Create one draft multichoice question and tag it for the recording.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @param array $data Question data from Gemini.
     * @return int Created question id.
     */
    public function create_draft_multichoice(
        stdClass $googlemeet,
        stdClass $cm,
        \context_module $context,
        int $recordingid,
        array $data
    ): int {
        $category = $this->get_category($googlemeet, $cm, $context, true);
        $stem = trim((string)($data['stem'] ?? ''));
        $options = array_values($data['options'] ?? []);
        $correctindex = (int)($data['correctindex'] ?? -1);
        if ($stem === '' || count($options) !== 4 || $correctindex < 0 || $correctindex > 3) {
            throw new moodle_exception('ai_invalid_analysis', 'googlemeet', '', 'Invalid question payload');
        }

        $question = new stdClass();
        $question->qtype = 'multichoice';

        $form = new stdClass();
        $form->category = $category->id . ',' . $context->id;
        $form->name = shorten_text(clean_param($stem, PARAM_TEXT), 250);
        $form->questiontext = ['text' => $this->html_paragraph($stem), 'format' => FORMAT_HTML];
        $form->generalfeedback = [
            'text' => $this->build_general_feedback($data['explanation'] ?? '', $data['citation'] ?? ''),
            'format' => FORMAT_HTML,
        ];
        $form->defaultmark = 1;
        $form->penalty = 0.3333333;
        $form->status = question_version_status::QUESTION_STATUS_DRAFT;
        $form->idnumber = null;
        $form->single = 1;
        $form->shuffleanswers = 0;
        $form->answernumbering = 'abc';
        $form->showstandardinstruction = 0;
        $form->shownumcorrect = 0;
        $form->correctfeedback = ['text' => '', 'format' => FORMAT_HTML];
        $form->partiallycorrectfeedback = ['text' => '', 'format' => FORMAT_HTML];
        $form->incorrectfeedback = ['text' => '', 'format' => FORMAT_HTML];
        $form->answer = [];
        $form->fraction = [];
        $form->feedback = [];

        foreach ($options as $i => $option) {
            $form->answer[$i] = ['text' => $this->html_paragraph((string)$option), 'format' => FORMAT_HTML];
            $form->fraction[$i] = ($i === $correctindex) ? 1.0 : 0.0;
            $form->feedback[$i] = ['text' => '', 'format' => FORMAT_HTML];
        }

        $created = question_bank::get_qtype('multichoice')->save_question($question, $form);
        \core_tag_tag::set_item_tags(
            'core_question',
            'question',
            $created->id,
            $context,
            [self::tag_for_recording($recordingid)],
            0
        );
        question_bank::notify_question_edited($created->id);

        return (int)$created->id;
    }

    /**
     * Return the teacher-facing question list for one recording.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @param bool $readyonly Only include published questions.
     * @return array
     */
    public function get_questions(
        stdClass $googlemeet,
        stdClass $cm,
        \context_module $context,
        int $recordingid,
        bool $readyonly = false
    ): array {
        global $DB;

        $category = $this->get_category($googlemeet, $cm, $context, false);
        if (!$category) {
            return [];
        }

        $params = [
            'categoryid' => $category->id,
            'component' => 'core_question',
            'itemtype' => 'question',
            'tagname' => \core_text::strtolower(self::tag_for_recording($recordingid)),
        ];
        $statussql = '';
        if ($readyonly) {
            $statussql = ' AND qv.status = :readystatus';
            $params['readystatus'] = question_version_status::QUESTION_STATUS_READY;
        }

        $latestsql = self::latest_version_sql();
        $sql = "SELECT q.id,
                       q.name,
                       q.questiontext,
                       q.questiontextformat,
                       q.generalfeedback,
                       q.generalfeedbackformat,
                       qv.status,
                       qv.version,
                       qbe.questioncategoryid
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  JOIN {tag_instance} ti ON ti.itemid = q.id
                  JOIN {tag} t ON t.id = ti.tagid
                 WHERE qbe.questioncategoryid = :categoryid
                   AND ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND t.name = :tagname
                   {$latestsql}
                   {$statussql}
              ORDER BY q.id DESC";

        $records = $DB->get_records_sql($sql, $params);
        $allanswers = self::answers_by_question(array_keys($records));
        $questions = [];
        foreach ($records as $record) {
            $answers = $allanswers[(int)$record->id] ?? [];
            $answerdata = [];
            $correctindex = 0;
            $index = 0;
            foreach ($answers as $answer) {
                $iscorrect = (float)$answer->fraction > 0;
                if ($iscorrect) {
                    $correctindex = $index;
                }
                $answerdata[] = [
                    'id' => (int)$answer->id,
                    'index' => $index,
                    'text' => format_text($answer->answer, $answer->answerformat, ['context' => $context]),
                    'plain' => trim(html_to_text($answer->answer, 0, false)),
                    'correct' => $iscorrect,
                ];
                $index++;
            }

            $status = $record->status ?: question_version_status::QUESTION_STATUS_READY;
            $questions[] = [
                'id' => (int)$record->id,
                'name' => format_string($record->name),
                'stem' => format_text($record->questiontext, $record->questiontextformat, ['context' => $context]),
                'stemplain' => trim(html_to_text($record->questiontext, 0, false)),
                'generalfeedback' => format_text($record->generalfeedback, $record->generalfeedbackformat, ['context' => $context]),
                'generalfeedbackplain' => trim(html_to_text($record->generalfeedback, 0, false)),
                'answers' => $answerdata,
                'correctindex' => $correctindex,
                'status' => $status,
                'isdraft' => $status === question_version_status::QUESTION_STATUS_DRAFT,
                'isready' => $status === question_version_status::QUESTION_STATUS_READY,
                'statuslabel' => $status === question_version_status::QUESTION_STATUS_READY
                    ? get_string('question_status_published', 'googlemeet')
                    : get_string('question_status_draft', 'googlemeet'),
                'advancedurl' => (new moodle_url('/question/bank/editquestion/question.php', [
                    'cmid' => $cm->id,
                    'id' => $record->id,
                ]))->out(false),
            ];
        }

        return $questions;
    }

    /**
     * Return ready questions for the student practice player without correctness data.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @return array
     */
    public function get_ready_practice_questions(
        stdClass $googlemeet,
        stdClass $cm,
        \context_module $context,
        int $recordingid
    ): array {
        $questions = $this->get_questions($googlemeet, $cm, $context, $recordingid, true);
        $practicequestions = [];

        foreach ($questions as $question) {
            $answers = [];
            foreach ($question['answers'] as $answer) {
                $answers[] = [
                    'answerid' => (int)$answer['id'],
                    'text' => $answer['text'],
                ];
            }

            $practicequestions[] = [
                'questionid' => (int)$question['id'],
                'stem' => $question['stem'],
                'options' => $answers,
            ];
        }

        return $practicequestions;
    }

    /**
     * The given questions as the practice player shows them, without correctness data, in two queries.
     *
     * It checks nothing: the ids come from {@see local\practice_attempts::get_ready_question_map()}.
     *
     * @param int[] $questionids Question ids.
     * @param \context_module $context Module context.
     * @return array[] Question id => ['questionid', 'stem', 'options'], in the order of the ids; a question that
     *     no longer exists is left out.
     */
    public function load_practice_questions(array $questionids, \context_module $context): array {
        global $DB;

        $records = $DB->get_records_list('question', 'id', $questionids, '', 'id, questiontext, questiontextformat');
        $answers = self::answers_by_question(array_keys($records));
        $questions = [];
        foreach ($questionids as $questionid) {
            $record = $records[$questionid] ?? null;
            if (!$record) {
                continue;
            }
            $questions[(int)$questionid] = [
                'questionid' => (int)$questionid,
                'stem' => format_text($record->questiontext, $record->questiontextformat, ['context' => $context]),
                'options' => array_map(static function (stdClass $answer) use ($context): array {
                    return [
                        'answerid' => (int)$answer->id,
                        'text' => format_text($answer->answer, $answer->answerformat, ['context' => $context]),
                    ];
                }, array_values($answers[(int)$questionid] ?? [])),
            ];
        }
        return $questions;
    }

    /**
     * The answers of several questions, in one query.
     *
     * @param int[] $questionids Question ids.
     * @return stdClass[][] Question id => answer rows in id order.
     */
    private static function answers_by_question(array $questionids): array {
        global $DB;

        $answers = [];
        $rows = $DB->get_records_list(
            'question_answers',
            'question',
            $questionids,
            'id ASC',
            'id, question, answer, answerformat, fraction'
        );
        foreach ($rows as $row) {
            $answers[(int)$row->question][] = $row;
        }
        return $answers;
    }

    /**
     * Validate a practice answer against a ready recording-scoped question.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @param int $questionid Question id.
     * @param int $answerid Answer id.
     * @return array
     */
    public function validate_practice_answer(
        stdClass $googlemeet,
        stdClass $cm,
        \context_module $context,
        int $recordingid,
        int $questionid,
        int $answerid
    ): array {
        global $DB;

        $rows = $this->require_questions_for_recording($googlemeet, $cm, $context, $recordingid, [$questionid], true);
        $row = reset($rows);
        if (!$row || $row->qtype !== 'multichoice') {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        $answers = $DB->get_records(
            'question_answers',
            ['question' => $questionid],
            'id ASC',
            'id, answer, answerformat, fraction'
        );
        if (empty($answers) || !isset($answers[$answerid])) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        $correctanswer = null;
        foreach ($answers as $answer) {
            if ((float)$answer->fraction > 0) {
                $correctanswer = $answer;
                break;
            }
        }
        if (!$correctanswer) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        $question = $DB->get_record('question', ['id' => $questionid], 'generalfeedback,generalfeedbackformat', IGNORE_MISSING);
        if (!$question) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        return [
            'correct' => (float)$answers[$answerid]->fraction > 0,
            'correctanswerid' => (int)$correctanswer->id,
            'explanation' => format_text($question->generalfeedback, $question->generalfeedbackformat, ['context' => $context]),
        ];
    }

    /**
     * Check that each question belongs to this recording and return its rows.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @param int $recordingid Recording id.
     * @param array $questionids Question ids.
     * @param bool $readyonly Require ready status.
     * @return array
     */
    public function require_questions_for_recording(
        stdClass $googlemeet,
        stdClass $cm,
        \context_module $context,
        int $recordingid,
        array $questionids,
        bool $readyonly = false
    ): array {
        global $DB;

        $recording = $DB->get_record(
            'googlemeet_recordings',
            ['id' => $recordingid, 'googlemeetid' => $googlemeet->id, 'deleted' => 0],
            'id',
            IGNORE_MISSING
        );
        if (!$recording) {
            throw new moodle_exception('recordingnotfound', 'googlemeet');
        }
        $category = $this->get_category($googlemeet, $cm, $context, false);
        if (!$category || empty($questionids)) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        $questionids = array_values(array_unique(array_map('intval', $questionids)));
        [$insql, $inparams] = $DB->get_in_or_equal($questionids, SQL_PARAMS_NAMED);
        $params = $inparams + [
            'categoryid' => $category->id,
            'component' => 'core_question',
            'itemtype' => 'question',
            'tagname' => \core_text::strtolower(self::tag_for_recording($recordingid)),
        ];
        $statussql = '';
        if ($readyonly) {
            $statussql = ' AND qv.status = :readystatus';
            $params['readystatus'] = question_version_status::QUESTION_STATUS_READY;
        }

        $latestsql = self::latest_version_sql();
        $sql = "SELECT q.id, q.qtype, qv.id AS versionid, qv.status
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  JOIN {tag_instance} ti ON ti.itemid = q.id
                  JOIN {tag} t ON t.id = ti.tagid
                 WHERE q.id {$insql}
                   AND qbe.questioncategoryid = :categoryid
                   AND ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND t.name = :tagname
                   {$latestsql}
                   {$statussql}";
        $records = $DB->get_records_sql($sql, $params);
        if (count($records) !== count($questionids)) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        return $records;
    }

    /**
     * Load the optional local_questions leak-check library (fugaslib) if it is installed.
     *
     * The leak check lives in local_questions; this plugin must keep working when that
     * plugin is missing or its API changes. In both cases the check is skipped; a changed API
     * is told with a debugging notice (once per request) instead of a fatal error.
     *
     * @param string[] $functions Functions that must exist after loading the library.
     * @return bool True if the library is loaded and all required functions exist.
     */
    protected static function leak_check_available(array $functions): bool {
        global $CFG;
        static $warned = false;

        $path = $CFG->dirroot . '/local/questions/fugaslib.php';
        if (!file_exists($path)) {
            // A site without that plugin has nothing to be told about.
            return false;
        }
        require_once($path);
        $missing = array_filter($functions, static function (string $fn): bool {
            return !function_exists($fn);
        });
        if (!$missing) {
            return true;
        }
        if (!$warned) {
            $warned = true;
            debugging('mod_googlemeet: leak check skipped, local/questions/fugaslib.php or functions (' .
                implode(', ', $missing) . ') not available.', DEBUG_DEVELOPER);
        }
        return false;
    }

    /**
     * Leak gate before publishing: every question of the batch must be clean, otherwise
     * an exception is thrown and nothing is published (all-or-nothing per batch).
     *
     * The check is optional (local_questions may be absent). Kept as an instance method so
     * tests can substitute the gate.
     *
     * @param array $questionrows Rows returned by require_questions_for_recording().
     * @return void
     * @throws moodle_exception When a question contains internal notes.
     */
    protected function assert_publishable(array $questionrows): void {
        if (!self::leak_check_available(['fugas_campos_pregunta', 'fugas_exigir_limpia'])) {
            return;
        }
        foreach ($questionrows as $row) {
            [$campos, $ctx] = fugas_campos_pregunta((int)$row->id);
            fugas_exigir_limpia($campos, $ctx, 'googlemeet: publicar pregunta ' . $row->id, true);
        }
    }

    /**
     * Draft questions of the whole activity, grouped by recording.
     *
     * Only questions in this activity's own category, tagged with one of its
     * non-deleted recordings, and in draft status are returned. The hidden recordings the
     * current user cannot open are left out ({@see local\recordings::get_accessible_recording()}).
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @return array recordingid => ['recording' => stdClass(id, name), 'rows' => array of question rows]
     */
    public function get_activity_drafts(stdClass $googlemeet, stdClass $cm, \context_module $context): array {
        global $DB;

        $category = $this->get_category($googlemeet, $cm, $context, false);
        if (!$category) {
            return [];
        }
        $conditions = ['googlemeetid' => $googlemeet->id, 'deleted' => 0];
        if (!has_capability('mod/googlemeet:editrecording', $context)) {
            $conditions['visible'] = 1;
        }
        $recordings = $DB->get_records('googlemeet_recordings', $conditions, 'createdtime ASC, id ASC', 'id, name');
        if (!$recordings) {
            return [];
        }
        $tagmap = [];
        foreach ($recordings as $recording) {
            $tagmap[\core_text::strtolower(self::tag_for_recording((int)$recording->id))] = (int)$recording->id;
        }

        [$tagsql, $tagparams] = $DB->get_in_or_equal(array_keys($tagmap), SQL_PARAMS_NAMED, 'tag');
        $params = $tagparams + [
            'categoryid' => $category->id,
            'component' => 'core_question',
            'itemtype' => 'question',
            'draftstatus' => question_version_status::QUESTION_STATUS_DRAFT,
        ];
        $latestsql = self::latest_version_sql();
        $sql = "SELECT ti.id AS tiid, q.id, q.qtype, qv.id AS versionid, qv.status, t.name AS tagname
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  JOIN {tag_instance} ti ON ti.itemid = q.id
                  JOIN {tag} t ON t.id = ti.tagid
                 WHERE qbe.questioncategoryid = :categoryid
                   AND ti.component = :component
                   AND ti.itemtype = :itemtype
                   AND qv.status = :draftstatus
                   AND t.name {$tagsql}
                   {$latestsql}
              ORDER BY q.id ASC";

        $grouped = [];
        $seen = [];
        foreach ($DB->get_records_sql($sql, $params) as $record) {
            if (isset($seen[$record->id])) {
                continue;
            }
            $seen[$record->id] = true;
            $recordingid = $tagmap[$record->tagname];
            if (!isset($grouped[$recordingid])) {
                $grouped[$recordingid] = ['recording' => $recordings[$recordingid], 'rows' => []];
            }
            unset($record->tiid, $record->tagname);
            $grouped[$recordingid]['rows'][$record->id] = $record;
        }

        // Keep the list order of recordings (oldest first).
        $ordered = [];
        foreach ($recordings as $recording) {
            if (isset($grouped[$recording->id])) {
                $ordered[$recording->id] = $grouped[$recording->id];
            }
        }
        return $ordered;
    }

    /**
     * Number of draft questions in the whole activity.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @return int
     */
    public function count_activity_drafts(stdClass $googlemeet, stdClass $cm, \context_module $context): int {
        $count = 0;
        foreach ($this->get_activity_drafts($googlemeet, $cm, $context) as $group) {
            $count += count($group['rows']);
        }
        return $count;
    }

    /**
     * Publish every draft question of the activity, one batch per recording.
     *
     * Each recording is an independent all-or-nothing batch (same publish path and leak
     * gate as set_status()): if any question of a recording fails the leak check, none of
     * that recording's drafts are published, and the other recordings are still processed.
     *
     * @param stdClass $googlemeet Activity record.
     * @param stdClass $cm Course-module record.
     * @param \context_module $context Module context.
     * @return array ['published' => int, 'failed' => int, 'results' => array of per-recording results]
     */
    public function publish_activity_drafts(stdClass $googlemeet, stdClass $cm, \context_module $context): array {
        $published = 0;
        $failed = 0;
        $results = [];
        foreach ($this->get_activity_drafts($googlemeet, $cm, $context) as $recordingid => $group) {
            $rows = $group['rows'];
            $result = [
                'recordingid' => (int)$recordingid,
                // Plain spelling: question_review.js escapes the name itself.
                'name' => format_string($group['recording']->name, true, ['context' => $context, 'escape' => false]),
                'count' => count($rows),
                'published' => 0,
                'success' => true,
                'error' => '',
            ];
            try {
                // The leak gate in set_status() checks the whole batch before writing anything.
                $result['published'] = $this->set_status($rows, question_version_status::QUESTION_STATUS_READY);
                $published += $result['published'];
            } catch (\Exception $e) {
                $failed += count($rows);
                $result['success'] = false;
                $result['error'] = $e instanceof moodle_exception
                    ? $e->getMessage()
                    : get_string('question_publish_error', 'googlemeet');
            }
            if ($result['success']) {
                \mod_googlemeet\event\questions_changed::trigger_for(
                    $context,
                    (int)$recordingid,
                    'published',
                    $result['published']
                );
            }
            $results[] = $result;
        }

        return ['published' => $published, 'failed' => $failed, 'results' => $results];
    }

    /**
     * Set draft/ready status for questions.
     *
     * @param array $questionrows Rows returned by require_questions_for_recording().
     * @param string $status Target status.
     * @return int
     */
    public function set_status(array $questionrows, string $status): int {
        global $DB;

        if (
            !in_array($status, [
            question_version_status::QUESTION_STATUS_DRAFT,
            question_version_status::QUESTION_STATUS_READY,
            ], true)
        ) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        // Publishing runs the all-or-nothing leak gate first: if one question fails, none is published.
        // See assert_publishable().
        if ($status === question_version_status::QUESTION_STATUS_READY) {
            $this->assert_publishable($questionrows);
        }
        foreach ($questionrows as $row) {
            $DB->set_field('question_versions', 'status', $status, ['id' => $row->versionid]);
            question_bank::notify_question_edited($row->id);
        }

        return count($questionrows);
    }

    /**
     * Delete draft questions.
     *
     * @param array $questionrows Rows returned by require_questions_for_recording().
     * @return int
     */
    public function discard_drafts(array $questionrows): int {
        foreach ($questionrows as $row) {
            if ($row->status !== question_version_status::QUESTION_STATUS_DRAFT) {
                throw new moodle_exception('question_discard_ready_error', 'googlemeet');
            }
            question_delete_question($row->id);
        }

        return count($questionrows);
    }

    /**
     * Update a question in place for compact teacher review edits.
     *
     * @param array $questionrows Exactly one verified question row.
     * @param string $stem Stem text.
     * @param array $options Four option strings.
     * @param int $correctindex Correct option index.
     * @param string $explanation Explanation.
     * @param string $citation Citation.
     * @return void
     */
    public function update_question(
        array $questionrows,
        string $stem,
        array $options,
        int $correctindex,
        string $explanation,
        string $citation
    ): void {
        global $DB;

        $row = reset($questionrows);
        if (!$row || $row->qtype !== 'multichoice') {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }
        $stem = trim($stem);
        $options = array_values($options);
        if ($stem === '' || count($options) !== 4 || $correctindex < 0 || $correctindex > 3) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }

        // Leak gate on the teacher's edited text; skipped (with a debugging notice) when local_questions
        // is not installed.
        if (self::leak_check_available(['fugas_exigir_limpia'])) {
            $visibles = ['enunciado' => $stem, 'feedback_general' => $this->build_general_feedback($explanation, $citation)];
            foreach ($options as $i => $o) {
                $visibles["opcion$i"] = (string)$o;
            }
            fugas_exigir_limpia($visibles, ['baraja' => false], 'googlemeet: editar pregunta', true);
        }

        $question = $DB->get_record('question', ['id' => $row->id], '*', IGNORE_MISSING);
        if (!$question) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }
        $question->name = shorten_text(clean_param($stem, PARAM_TEXT), 250);
        $question->questiontext = $this->html_paragraph($stem);
        $question->questiontextformat = FORMAT_HTML;
        $question->generalfeedback = $this->build_general_feedback($explanation, $citation);
        $question->generalfeedbackformat = FORMAT_HTML;
        $question->timemodified = time();
        $DB->update_record('question', $question);

        $answers = array_values($DB->get_records('question_answers', ['question' => $row->id], 'id ASC'));
        if (count($answers) !== 4) {
            throw new moodle_exception('invalidrecord', 'error', '', 'question');
        }
        foreach ($answers as $i => $answer) {
            $answer->answer = $this->html_paragraph((string)$options[$i]);
            $answer->answerformat = FORMAT_HTML;
            $answer->fraction = ($i === $correctindex) ? 1.0 : 0.0;
            $answer->feedback = '';
            $answer->feedbackformat = FORMAT_HTML;
            $DB->update_record('question_answers', $answer);
        }

        question_bank::notify_question_edited($row->id);
    }

    /**
     * Check whether a generation adhoc task is currently queued for this recording.
     *
     * The LIKE only narrows the candidates: '"recordingid":1' is also a prefix of 12, 100, ... so
     * the decoded custom data decides. A task without attempts left never runs again; core only keeps its row.
     *
     * @param int $recordingid Recording id.
     * @return bool
     */
    public function is_generation_queued(int $recordingid): bool {
        global $DB;

        $candidates = $DB->get_fieldset_select(
            'task_adhoc',
            'customdata',
            "(classname = :classname OR classname = :classname2)
                AND (attemptsavailable > 0 OR attemptsavailable IS NULL)
                AND " . $DB->sql_like('customdata', ':needle', false, false),
            [
                'classname' => '\\mod_googlemeet\\task\\generate_questions',
                'classname2' => 'mod_googlemeet\\task\\generate_questions',
                'needle' => '%"recordingid":' . $recordingid . '%',
            ]
        );
        foreach ($candidates as $customdata) {
            $data = json_decode((string)$customdata);
            if (is_object($data) && isset($data->recordingid) && (int)$data->recordingid === $recordingid) {
                return true;
            }
        }
        return false;
    }

    /**
     * Record how the generation of questions of a recording ended, in the activity's operational log.
     *
     * @param int $googlemeetid Activity instance id.
     * @param int $recordingid Recording id.
     * @param string $error Reason shown to teachers, or '' when it worked.
     * @return void
     */
    public function record_generation(int $googlemeetid, int $recordingid, string $error): void {
        $id = sync_log::start($googlemeetid, sync_log::KIND_QUESTIONS, sync_log::STATUS_RUNNING);
        sync_log::finish(
            $id,
            $error === '' ? sync_log::STATUS_SUCCESS : sync_log::STATUS_ERROR,
            ['recordingid' => $recordingid],
            $error
        );
    }

    /**
     * Why the last generation of questions of a recording failed.
     *
     * @param int $googlemeetid Activity instance id.
     * @param int $recordingid Recording id.
     * @return string Plain text; '' when it worked, or none ended within the log's retention.
     */
    public function last_generation_error(int $googlemeetid, int $recordingid): string {
        global $DB;

        $rows = $DB->get_records(
            sync_log::TABLE,
            ['googlemeetid' => $googlemeetid, 'kind' => sync_log::KIND_QUESTIONS],
            'id DESC',
            'id, status, stats, message'
        );
        foreach ($rows as $row) {
            $stats = json_decode((string)$row->stats);
            if ((int)($stats->recordingid ?? 0) === $recordingid) {
                return $row->status === sync_log::STATUS_ERROR ? (string)$row->message : '';
            }
        }
        return '';
    }

    /**
     * Build feedback HTML.
     *
     * @param string $explanation Explanation.
     * @param string|null $citation Citation.
     * @return string
     */
    private function build_general_feedback(string $explanation, ?string $citation): string {
        $explanation = trim($explanation);
        $citation = trim((string)$citation);
        if ($citation === '') {
            $citation = get_string('question_no_reference', 'googlemeet');
        }

        return $this->html_paragraph($explanation)
            . '<p><strong>' . s(get_string('question_reference_label', 'googlemeet')) . '</strong> '
            . s($citation) . '</p>';
    }

    /**
     * Convert plain text to a simple safe HTML paragraph.
     *
     * @param string $text Text.
     * @return string
     */
    private function html_paragraph(string $text): string {
        return '<p>' . nl2br(s(trim($text))) . '</p>';
    }
}
