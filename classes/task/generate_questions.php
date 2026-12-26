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

namespace mod_googlemeet\task;

use core\task\adhoc_task;
use mod_googlemeet\ai_service;
use mod_googlemeet\gemini_safety_exception;
use mod_googlemeet\gemini_transient_exception;
use mod_googlemeet\local\group_fence;
use mod_googlemeet\local\log_text;
use mod_googlemeet\local\recordings;
use mod_googlemeet\question_service;

/**
 * Adhoc task to generate draft question-bank questions for a recording.
 *
 * A failure that may pass is thrown, so core runs the task again, MAX_ATTEMPTS times in all. Any other failure, and the
 * last of those, ends the task and is recorded for the teacher: while the task exists the hub shows "generating".
 *
 * @package     mod_googlemeet
 * @copyright   2026 PreparaOposiciones
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_questions extends adhoc_task {
    /** @var int Runs of one request, the first included; core waits 1, 2 and 4 minutes between them. */
    public const MAX_ATTEMPTS = 4;

    /**
     * Get the task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('question_generate_task', 'googlemeet');
    }

    /**
     * Execute the task.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $recordingid = (int)($data->recordingid ?? 0);
        $count = (int)($data->count ?? 10);

        $recording = $DB->get_record('googlemeet_recordings', ['id' => $recordingid, 'deleted' => 0], 'id, googlemeetid');
        if (!$recording || !$this->requester_may_generate((int)$recording->googlemeetid, $recordingid)) {
            mtrace("Recording {$recordingid} is gone, or its requester may no longer generate questions; nothing to do.");
            return;
        }

        mtrace("Generating Google Meet questions for recording {$recordingid}...");

        try {
            $created = (new ai_service())->generate_questions_for_recording($recordingid, $count);
            mtrace("Created {$created} draft questions.");
            $error = '';
        } catch (gemini_transient_exception $e) {
            mtrace('Transient error while generating questions: ' . log_text::one_line($e->getMessage()));
            if ($this->get_attempts_available() > 1) {
                throw $e;
            }
            $error = self::reason($e);
        } catch (\Throwable $e) {
            mtrace('Question generation failed: ' . log_text::one_line($e->getMessage()));
            $error = self::reason($e);
        }
        (new question_service())->record_generation((int)$recording->googlemeetid, $recordingid, $error);
    }

    /**
     * Whether the user who asked for the questions could still ask for them now.
     *
     * @param int $googlemeetid Activity instance id.
     * @param int $recordingid Recording id.
     * @return bool
     */
    private function requester_may_generate(int $googlemeetid, int $recordingid): bool {
        $userid = (int)($this->get_custom_data()->userid ?? 0);
        $cm = get_coursemodule_from_instance('googlemeet', $googlemeetid, 0, false, IGNORE_MISSING);
        $context = $cm ? \context_module::instance($cm->id, IGNORE_MISSING) : false;
        return $context
            && has_all_capabilities(['mod/googlemeet:managequestions', 'mod/googlemeet:generateai'], $context, $userid)
            && group_fence::allows(group_fence::group_of((object)['id' => $googlemeetid]), $context, $userid)
            && recordings::get_accessible_recording((object)['id' => $googlemeetid], $context, $recordingid, $userid);
    }

    /**
     * What the teacher reads about a failure.
     *
     * @param \Throwable $e Failure.
     * @return string Plain text.
     */
    private static function reason(\Throwable $e): string {
        if ($e instanceof gemini_safety_exception) {
            return $e->get_user_message();
        }
        if ($e instanceof \moodle_exception && $e->module === 'googlemeet') {
            // The 'ai_error' string talks about an analysis: keep only the provider's own text.
            return $e->errorcode === 'ai_error' && is_string($e->a) ? $e->a : get_string($e->errorcode, 'googlemeet', $e->a);
        }
        // An internal error (database, PHP) says nothing to a teacher; the task log has it.
        return get_string('ai_error_unknown', 'googlemeet');
    }
}
