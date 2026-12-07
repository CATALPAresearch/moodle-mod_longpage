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
 * ELO-based adaptive assessment external services.
 *
 * @package    mod_longpage
 * @category   external
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_longpage\external;

use Exception;
use external_function_parameters;
use external_multiple_structure;
use external_single_structure;
use external_value;
use stdClass;

defined('MOODLE_INTERNAL') || die;

global $CFG;
require_once("$CFG->libdir/externallib.php");

/**
 * External services implementing the ELO-rating adaptive assessment system.
 *
 * Two DB tables are used:
 *   - longpage_adaptive_user    (comprehension_points, comprehension_factor, streak, calibrated)
 *   - longpage_adaptive_question (difficulty, calibrated, was_calibrated)
 *
 * @package    mod_longpage
 * @category   external
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class elo_services extends base_external {
    // -------------------------------------------------------------------------
    // Public AJAX methods
    // -------------------------------------------------------------------------

    /**
     * Whether the ELO adaptive-assessment feature is switched on.
     *
     * Hidden/experimental feature, disabled by default: see the
     * 'longpage/enableelo' admin setting. Every public method on this class
     * must check this first and no-op otherwise, since the feature has not
     * had a full QA pass yet.
     *
     * @return bool
     */
    protected static function elo_enabled(): bool {
        return (bool) get_config('longpage', 'enableelo');
    }

    /**
     * Check whether a submitted question attempt was correct, then run the ELO
     * algorithm and return updated rating values.
     *
     * @param array $data
     * @return array
     */
    public static function update_readingskill(array $data): array {
        global $DB;

        self::validate_parameters(
            self::update_readingskill_parameters(),
            ['data' => $data]
        );

        if (!self::elo_enabled()) {
            return ['response' => json_encode(['error' => 'ELO feature disabled'])];
        }

        $embedid    = $data['embedid'];
        $lix        = (float) $data['lix'];
        $questionid = (int) $data['questionid'];
        $userid     = (int) $data['userid'];
        $longpageid = (int) $data['longpageid'];
        $slot       = (int) $data['slots'];
        $courseid   = (int) $data['courseid'];

        // Validate that the user has access to the longpage instance.
        $page = $DB->get_record('longpage', ['id' => $longpageid], '*', MUST_EXIST);
        [$course, $cm] = get_course_and_cm_from_instance($page, 'longpage');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/longpage:view', $context);

        $answer = null;
        $resultvalue = 0;

        // The question attempt may not be persisted immediately — retry up to 5 times.
        for ($attempts = 0; $attempts < 5; $attempts++) {
            $answer = $DB->get_record_sql(
                'SELECT * FROM {question_attempts}
                  WHERE questionid = :questionid AND slot = :slot
               ORDER BY timemodified DESC LIMIT 1',
                ['questionid' => $questionid, 'slot' => $slot]
            );

            if ($answer && !is_null($answer->responsesummary)) {
                $normalizedright    = trim(strtolower((string) $answer->rightanswer));
                $normalizedresponse = trim(strtolower((string) $answer->responsesummary));
                $resultvalue = ($normalizedright === $normalizedresponse) ? 1 : 0;
                break;
            }

            // Brief pause to let the attempt settle — use usleep to avoid blocking the whole process.
            usleep(100000); // 0.1 s
        }

        if (!$answer) {
            return ['response' => json_encode(['error' => 'No record found'])];
        }

        $updated = self::elo($userid, $longpageid, $questionid, $resultvalue, $lix, $courseid);

        return ['response' => json_encode([
            'updated'           => $updated,
            'comparison_result' => $resultvalue,
            'original_data'     => (array) $answer,
        ])];
    }

    /**
     * Parameters for update_readingskill.
     *
     * @return external_function_parameters
     */
    public static function update_readingskill_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_single_structure([
                'embedid'    => new external_value(PARAM_TEXT, 'embed id'),
                'questionid' => new external_value(PARAM_TEXT, 'question id'),
                'userid'     => new external_value(PARAM_TEXT, 'user id'),
                'longpageid' => new external_value(PARAM_TEXT, 'longpage id'),
                'courseid'   => new external_value(PARAM_TEXT, 'course id'),
                'slots'      => new external_value(PARAM_INT, 'question slot'),
                'lix'        => new external_value(PARAM_TEXT, 'LIX readability score'),
            ]),
        ]);
    }

    /**
     * Returns for update_readingskill.
     *
     * @return external_single_structure
     */
    public static function update_readingskill_returns(): external_single_structure {
        return new external_single_structure([
            'response' => new external_value(PARAM_TEXT, 'JSON response'),
        ]);
    }

    // -------------------------------------------------------------------------

    /**
     * Select the next question to show based on the user's current comprehension
     * score and the difficulty of available questions.
     *
     * @param array $data
     * @return array
     */
    public static function search_next_question(array $data): array {
        global $DB;

        self::validate_parameters(
            self::search_next_question_parameters(),
            ['data' => $data]
        );

        if (!self::elo_enabled()) {
            return ['response' => json_encode(['error' => 'ELO feature disabled'])];
        }

        $questions  = json_decode($data['questions_in_focus'], true);
        $userid     = (int) $data['userid'];
        $longpageid = (int) $data['longpageid'];
        $lix        = (float) $data['lix'];

        $page = $DB->get_record('longpage', ['id' => $longpageid], '*', MUST_EXIST);
        [$course, $cm] = get_course_and_cm_from_instance($page, 'longpage');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/longpage:view', $context);

        $questionids = array_filter(array_map(fn($item) => $item['questionId'] ?? null, $questions['data']));

        $foundquestions = [];
        if (!empty($questionids)) {
            [$insql, $params] = $DB->get_in_or_equal($questionids);
            $results = $DB->get_records_sql(
                "SELECT * FROM {longpage_adaptive_question} WHERE questionid $insql",
                $params
            );

            // Auto-calibrate any question not yet in the adaptive table.
            $knownids = array_column((array) $results, 'questionid');
            foreach ($questionids as $qid) {
                if (!in_array($qid, $knownids)) {
                    self::find_or_calibrate_question($qid, $lix);
                }
            }

            foreach ($results as $result) {
                $foundquestions[] = ['result' => clone $result];
            }
        }

        if (empty($foundquestions)) {
            return ['response' => json_encode(['error' => 'Keine Fragen gefunden!'])];
        }

        $userdata = self::get_user_adaptive_data($userid, $longpageid);
        $range    = 10;

        while (true) {
            $mindiff = $userdata['data']['comprehension_points'] - $range;
            $maxdiff = $userdata['data']['comprehension_points'] + $range;

            $inrange = array_filter($foundquestions, fn($q) =>
                $q['result']->difficulty >= $mindiff && $q['result']->difficulty <= $maxdiff);

            if (!empty($inrange)) {
                $attempts     = self::check_question_attempts(array_column($inrange, 'result'), $userid);
                $zerorigthkeys = [];
                foreach ($attempts as $key => $val) {
                    if ($val['right'] === 0) {
                        $zerorigthkeys[] = ['key' => $key, 'count' => $val['count']];
                    }
                }
                if (!empty($zerorigthkeys)) {
                    usort($zerorigthkeys, fn($a, $b) => $a['count'] <=> $b['count']);
                    return ['response' => json_encode(['key' => reset($zerorigthkeys)['key']])];
                }

                if ($range >= 90) {
                    uasort($attempts, function ($a, $b) {
                        if ($a['right'] === $b['right']) {
                            return $a['count'] <=> $b['count'];
                        }
                        return $a['right'] <=> $b['right'];
                    });
                    $firstkey = array_key_first($attempts);
                    if ($firstkey !== null) {
                        return ['response' => json_encode(['key' => $firstkey])];
                    }
                    return ['response' => json_encode(['error' => 'No valid keys found'])];
                }
            }

            $range += 10;
            if ($range >= 100) {
                break;
            }
        }

        return ['response' => json_encode(['error' => 'No valid question found'])];
    }

    /**
     * Parameters for search_next_question.
     *
     * @return external_function_parameters
     */
    public static function search_next_question_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_single_structure([
                'questions_in_focus' => new external_value(PARAM_TEXT, 'JSON array of question ids'),
                'userid'             => new external_value(PARAM_TEXT, 'user id'),
                'longpageid'         => new external_value(PARAM_TEXT, 'longpage id'),
                'lix'                => new external_value(PARAM_TEXT, 'LIX readability score'),
            ]),
        ]);
    }

    /**
     * Returns for search_next_question.
     *
     * @return external_single_structure
     */
    public static function search_next_question_returns(): external_single_structure {
        return new external_single_structure([
            'response' => new external_value(PARAM_TEXT, 'JSON response with next question key'),
        ]);
    }

    // -------------------------------------------------------------------------

    /**
     * Allow a teacher to manually calibrate the initial difficulty of a question.
     *
     * @param array $data
     * @return array
     */
    public static function calibrate_question_manually(array $data): array {
        global $DB;

        self::validate_parameters(
            self::calibrate_question_manually_parameters(),
            ['data' => $data]
        );

        if (!self::elo_enabled()) {
            return ['response' => json_encode(['error' => 'ELO feature disabled'])];
        }

        $questionid     = (int) $data['questionId'];
        $questionrating = (int) $data['questionRating'];
        $lix            = (float) $data['lix'];

        // Must already be calibrated (was_calibrated=1) or have >=10 auto-calibrations to block re-calibration.
        $existing = $DB->get_record_sql(
            "SELECT * FROM {longpage_adaptive_question}
              WHERE questionid = :questionid
                AND (was_calibrated = 1 OR calibrated > 10)",
            ['questionid' => $questionid]
        );

        if ($existing) {
            return ['response' => json_encode(['error' => true, 'message' => 'Frage ist bereits kalibriert.'])];
        }

        self::calibrate_question($questionid, $lix, $questionrating);
        return ['response' => json_encode(['success' => true, 'message' => 'Frage wurde erfolgreich kalibriert.'])];
    }

    /**
     * Parameters for calibrate_question_manually.
     *
     * @return external_function_parameters
     */
    public static function calibrate_question_manually_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_single_structure([
                'questionId'     => new external_value(PARAM_TEXT, 'question id'),
                'questionRating' => new external_value(PARAM_TEXT, 'teacher difficulty rating'),
                'lix'            => new external_value(PARAM_TEXT, 'LIX readability score'),
            ]),
        ]);
    }

    /**
     * Returns for calibrate_question_manually.
     *
     * @return external_single_structure
     */
    public static function calibrate_question_manually_returns(): external_single_structure {
        return new external_single_structure([
            'response' => new external_value(PARAM_TEXT, 'JSON response'),
        ]);
    }

    // -------------------------------------------------------------------------

    /**
     * Return adaptive data for a set of question IDs.
     *
     * @param array $data
     * @return array
     */
    public static function get_question_data_ajax(array $data): array {
        global $DB;

        self::validate_parameters(
            self::get_question_data_ajax_parameters(),
            ['data' => $data]
        );

        if (!self::elo_enabled()) {
            return ['response' => ['data' => []]];
        }

        $questionids = json_decode($data['questionIDs']);
        $return = [];

        foreach ($questionids as $questionid) {
            $questionid = (int) $questionid;
            $adaptive   = $DB->get_record_sql(
                'SELECT * FROM {longpage_adaptive_question} WHERE questionid = :questionid',
                ['questionid' => $questionid]
            );
            $qdata = self::get_question_bank_data($questionid);

            $return[] = [
                'questiontext'   => $qdata['questionData'][$questionid]->questiontext ?? '',
                'questionId'     => (string) $questionid,
                'difficulty'     => isset($adaptive->difficulty) ? (int) $adaptive->difficulty : null,
                'calibrated'     => isset($adaptive->calibrated) ? (int) $adaptive->calibrated : null,
                'was_calibrated' => isset($adaptive->was_calibrated) ? (int) $adaptive->was_calibrated : null,
            ];
        }

        return ['response' => ['data' => $return]];
    }

    /**
     * Parameters for get_question_data_ajax.
     *
     * @return external_function_parameters
     */
    public static function get_question_data_ajax_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_single_structure([
                'questionIDs' => new external_value(PARAM_TEXT, 'JSON array of question IDs'),
            ]),
        ]);
    }

    /**
     * Returns for get_question_data_ajax.
     *
     * @return external_single_structure
     */
    public static function get_question_data_ajax_returns(): external_single_structure {
        return new external_single_structure([
            'response' => new external_single_structure([
                'data' => new external_multiple_structure(
                    new external_single_structure([
                        'questiontext'   => new external_value(PARAM_RAW, 'question text'),
                        'questionId'     => new external_value(PARAM_RAW, 'question id'),
                        'difficulty'     => new external_value(PARAM_INT, 'difficulty score', VALUE_OPTIONAL),
                        'calibrated'     => new external_value(PARAM_INT, 'calibration count', VALUE_OPTIONAL),
                        'was_calibrated' => new external_value(PARAM_INT, 'manually calibrated flag', VALUE_OPTIONAL),
                    ])
                ),
            ]),
        ]);
    }

    // -------------------------------------------------------------------------

    /**
     * Directly set a user's comprehension factor (for testing / admin use).
     *
     * @param array $data
     * @return array
     */
    public static function set_comprehension_factor(array $data): array {
        global $DB;

        self::validate_parameters(
            self::set_comprehension_factor_parameters(),
            ['data' => $data]
        );

        if (!self::elo_enabled()) {
            return ['response' => 'ELO feature disabled.'];
        }

        $userid = (int) $data['user_id'];
        $factor = (float) $data['factor'];

        $record = $DB->get_record('longpage_adaptive_user', ['userid' => $userid]);
        if (!$record) {
            return ['response' => 'User not found.'];
        }

        $update = new stdClass();
        $update->id                   = $record->id;
        $update->comprehension_factor = $factor;

        try {
            $DB->update_record('longpage_adaptive_user', $update);
            return ['response' => 'User Comprehension Factor erfolgreich aktualisiert.'];
        } catch (Exception $e) {
            debugging('longpage elo_services: set_comprehension_factor - ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['response' => 'Fehler beim Aktualisieren.'];
        }
    }

    /**
     * Parameters for set_comprehension_factor.
     *
     * @return external_function_parameters
     */
    public static function set_comprehension_factor_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_single_structure([
                'factor'  => new external_value(PARAM_TEXT, 'comprehension factor'),
                'user_id' => new external_value(PARAM_TEXT, 'user id'),
            ]),
        ]);
    }

    /**
     * Returns for set_comprehension_factor.
     *
     * @return external_single_structure
     */
    public static function set_comprehension_factor_returns(): external_single_structure {
        return new external_single_structure([
            'response' => new external_value(PARAM_TEXT, 'result message'),
        ]);
    }

    // -------------------------------------------------------------------------
    // ELO core algorithm (private)
    // -------------------------------------------------------------------------

    /**
     * Orchestrate one full ELO update cycle for a question attempt.
     *
     * @param int   $userid
     * @param int   $longpageid
     * @param int   $questionid
     * @param int   $result      1 = correct, 0 = incorrect
     * @param float $lix         LIX readability score of the text section
     * @param int   $courseid
     * @return array
     */
    protected static function elo(int $userid, int $longpageid, int $questionid, int $result, float $lix, int $courseid): array {
        $userdata     = self::get_user_adaptive_data($userid, $longpageid);
        $questiondata = self::find_or_calibrate_question($questionid, $lix);

        $pcorrect = self::calculate_p_correct(
            $userdata['data']['comprehension_points'],
            $questiondata['data']['difficulty']
        );

        $questiondataupdated = self::calculate_update_question($questiondata['data'], $result, $pcorrect);
        $userdataupdated     = self::calculate_update_user($userdata['data'], $result, $pcorrect);

        self::update_adaptive_user($userid, $userdataupdated);
        self::update_question($questionid, $questiondataupdated);

        self::log_question_attempt(
            $questionid,
            $userid,
            $questiondata['data']['difficulty'],
            $questiondataupdated['difficulty'],
            $userdata['data']['comprehension_points'],
            $userdataupdated->comprehension_points,
            $result,
            $questiondataupdated['calibrated'],
            $userdataupdated->calibrated,
            $courseid
        );

        return ['values' => [
            'userData'             => json_encode($userdata),
            'questionData'         => json_encode($questiondata),
            'userData_updated'     => json_encode($userdataupdated),
            'questionData_updated' => json_encode($questiondataupdated),
            'result'               => json_encode($result),
        ]];
    }

    /**
     * P(correct) = 1 / (1 + e^(-0.05 * (Qs - Di)))
     *
     * @param float $qs User comprehension points
     * @param float $di Question difficulty
     * @return float
     */
    protected static function calculate_p_correct(float $qs, float $di): float {
        return 1 / (1 + exp(-0.05 * ($qs - $di)));
    }

    /**
     * Update user comprehension points using the ELO formula.
     *
     * @param float $qs
     * @param float $ks         Comprehension factor (K-value for user)
     * @param int   $correctsi  1 or 0
     * @param float $pcorrect
     * @param int   $calibrated How many times updated so far
     * @return float
     */
    protected static function calculate_qs(float $qs, float $ks, int $correctsi, float $pcorrect, int $calibrated): float {
        $result = $qs + (10 / (1 + 0.5 * $calibrated)) * $ks * ($correctsi - $pcorrect);
        $result = (int) round($result);
        return max(1, min(100, $result));
    }

    /**
     * Update question difficulty using a modified ELO formula.
     *
     * @param float $di
     * @param float $kd
     * @param int   $correctsi
     * @param float $pcorrect
     * @return float
     */
    protected static function calculate_di(float $di, float $kd, int $correctsi, float $pcorrect): float {
        if ($correctsi === 0 && $kd < 1) {
            $kd = 1 + (1 - $kd);
        } else if ($correctsi === 0 && $kd > 1) {
            $kd = 2 - $kd;
        }
        if ($correctsi === 1 && $kd < 1) {
            $kd = 1.5 - (1 - $kd);
        }
        $result = $di + ($kd * ($pcorrect - $correctsi));
        $result = (int) round($result);
        return max(1, min(100, $result));
    }

    /**
     * Update the question difficulty and calibration count.
     *
     * @param array $questiondata
     * @param int   $correctsi
     * @param float $pcorrect
     * @return array
     */
    protected static function calculate_update_question(array $questiondata, int $correctsi, float $pcorrect): array {
        $kd = $questiondata['calibrated'] < 10 ? 6 : 4 / (1 + 0.5 * $questiondata['calibrated']);
        $questiondata['calibrated']++;
        $questiondata['difficulty'] = self::calculate_di(
            $questiondata['difficulty'],
            $kd,
            $correctsi,
            $pcorrect
        );
        return $questiondata;
    }

    /**
     * Update user streak and comprehension factor, then recalculate comprehension points.
     *
     * @param array $userdata
     * @param int   $correctsi
     * @param float $pcorrect
     * @return stdClass
     */
    protected static function calculate_update_user(array $userdata, int $correctsi, float $pcorrect): stdClass {
        $user = (object) $userdata;
        $factorold = (float) $user->comprehension_factor;

        if ($correctsi === 1) {
            if ($user->streak >= 2) {
                if ($factorold < 1.5) {
                    $user->comprehension_factor = number_format(round($factorold + 0.1, 1), 1);
                }
                $user->streak = 0;
            } else if ($user->streak < 0) {
                $user->streak = 0;
            } else {
                $user->streak++;
            }
        } else {
            if ($user->streak <= -2) {
                if ($factorold > 0.5) {
                    $user->comprehension_factor = number_format(round($factorold - 0.1, 1), 1);
                }
                $user->streak = 0;
            } else if ($user->streak > 0) {
                $user->streak = 0;
            } else {
                $user->streak--;
            }
        }

        $user->calibrated++;
        $user->comprehension_points = self::calculate_qs(
            $user->comprehension_points,
            (float) $user->comprehension_factor,
            $correctsi,
            $pcorrect,
            $user->calibrated
        );

        return $user;
    }

    // -------------------------------------------------------------------------
    // DB helpers
    // -------------------------------------------------------------------------

    /**
     * Retrieve adaptive user record; create a default one if not found.
     *
     * @param int $userid
     * @param int $longpageid
     * @return array
     */
    protected static function get_user_adaptive_data(int $userid, int $longpageid): array {
        global $DB;

        $record = $DB->get_record_sql(
            'SELECT * FROM {longpage_adaptive_user} WHERE userid = :userid AND longpageid = :longpageid',
            ['userid' => $userid, 'longpageid' => $longpageid]
        );

        if ($record) {
            return ['data' => (array) $record];
        }

        $new = new stdClass();
        $new->userid                = $userid;
        $new->longpageid            = $longpageid;
        $new->comprehension_points  = 20.0;
        $new->comprehension_factor  = 1.0;
        $new->streak                = 0;
        $new->calibrated            = 0;
        $new->was_calibrated        = 0;
        $DB->insert_record('longpage_adaptive_user', $new);

        return ['data' => (array) $new];
    }

    /**
     * Persist updated adaptive user data.
     *
     * @param int      $userid
     * @param stdClass $data
     * @return void
     */
    protected static function update_adaptive_user(int $userid, stdClass $data): void {
        global $DB;

        $record = new stdClass();
        $record->id                   = $data->id;
        $record->userid               = $data->userid;
        $record->comprehension_points = $data->comprehension_points;
        $record->comprehension_factor = $data->comprehension_factor;
        $record->streak               = $data->streak;
        $record->calibrated           = $data->calibrated;

        try {
            $DB->update_record('longpage_adaptive_user', $record);
        } catch (Exception $e) {
            debugging('longpage elo_services: update_adaptive_user - ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Find or auto-calibrate an adaptive_question record.
     *
     * @param int   $questionid
     * @param float $lix
     * @return array
     */
    protected static function find_or_calibrate_question(int $questionid, float $lix): array {
        global $DB;

        $record = $DB->get_record_sql(
            'SELECT * FROM {longpage_adaptive_question} WHERE questionid = :questionid',
            ['questionid' => $questionid]
        );

        if ($record) {
            return ['data' => (array) $record];
        }

        self::calibrate_question($questionid, $lix);

        $record = $DB->get_record_sql(
            'SELECT * FROM {longpage_adaptive_question} WHERE questionid = :questionid',
            ['questionid' => $questionid]
        );

        return ['data' => (array) $record];
    }

    /**
     * Create or update an adaptive_question record with a computed initial difficulty.
     *
     * @param int      $questionid
     * @param float    $lix
     * @param int|null $submittedrating  Teacher-supplied rating (1–100), or null for auto.
     * @return bool|int
     */
    protected static function calibrate_question(int $questionid, float $lix, ?int $submittedrating = null) {
        global $DB;

        if ($submittedrating === 100) {
            return false;
        }

        $lixrating   = self::get_lix_rating($lix);
        $qdata       = self::get_question_bank_data($questionid);
        $answerrating = self::calculate_answer_rating($qdata);

        $data = new stdClass();
        $data->questionid = $questionid;
        $data->calibrated = 0;

        if ($submittedrating === null) {
            $questionrating      = self::get_question_type_rating($qdata['questionData'][$questionid]->qtype ?? 'multichoice');
            $data->was_calibrated = 0;
        } else {
            $questionrating      = $submittedrating;
            $data->was_calibrated = 1;
        }

        if ($questionrating >= 100) {
            $rating = 100;
        } else if ($questionrating >= 80) {
            $rating = $questionrating + $lixrating;
        } else {
            $rating = $questionrating + $lixrating + $answerrating;
        }

        $data->difficulty = $rating;

        $existing = $DB->get_record('longpage_adaptive_question', ['questionid' => $questionid]);
        if ($existing) {
            $data->id = $existing->id;
            try {
                $DB->update_record('longpage_adaptive_question', $data);
                return true;
            } catch (Exception $e) {
                debugging('longpage elo_services: calibrate_question update - ' . $e->getMessage(), DEBUG_DEVELOPER);
                return false;
            }
        } else {
            try {
                return $DB->insert_record('longpage_adaptive_question', $data);
            } catch (Exception $e) {
                debugging('longpage elo_services: calibrate_question insert - ' . $e->getMessage(), DEBUG_DEVELOPER);
                return false;
            }
        }
    }

    /**
     * Persist updated question difficulty/calibration data.
     *
     * @param int   $questionid  The question's natural id (not the adaptive record id).
     * @param array $data        Updated adaptive data array.
     * @return void
     */
    protected static function update_question(int $questionid, array $data): void {
        global $DB;

        $existing = $DB->get_record('longpage_adaptive_question', ['questionid' => $questionid]);
        if (!$existing) {
            return;
        }

        $record = new stdClass();
        $record->id = $existing->id;
        foreach ($data as $key => $value) {
            if ($value !== null && $value !== '') {
                $record->$key = $value;
            }
        }

        try {
            $DB->update_record('longpage_adaptive_question', $record);
        } catch (Exception $e) {
            debugging('longpage elo_services: update_question - ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Fire a Moodle event logging the ELO rating change.
     *
     * @param int   $questionid
     * @param int   $userid
     * @param float $questiondifficultyold
     * @param float $questiondifficultynew
     * @param float $usercomprehensionold
     * @param float $usercomprehensionnew
     * @param int   $answercorrect
     * @param int   $questionattempt
     * @param int   $userupdatetimes
     * @param int   $courseid
     * @return void
     */
    protected static function log_question_attempt(
        int $questionid,
        int $userid,
        float $questiondifficultyold,
        float $questiondifficultynew,
        float $usercomprehensionold,
        float $usercomprehensionnew,
        int $answercorrect,
        int $questionattempt,
        int $userupdatetimes,
        int $courseid
    ): void {
        $logentry = [
            'timestamp'               => date('Y-m-d H:i:s'),
            'questionid'              => $questionid,
            'userid'                  => $userid,
            'question_difficulty_old' => $questiondifficultyold,
            'question_difficulty_new' => $questiondifficultynew,
            'user_comprehension_old'  => $usercomprehensionold,
            'user_comprehension_new'  => $usercomprehensionnew,
            'answer_correct'          => $answercorrect,
            'question_attempt'        => $questionattempt,
            'user_update_times'       => $userupdatetimes,
        ];

        try {
            $event = \mod_longpage\event\adaptive_assessment_event::create_from_log_entry($logentry, $courseid);
            $event->trigger();
        } catch (Exception $e) {
            debugging('longpage elo_services: log_question_attempt - ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    // -------------------------------------------------------------------------
    // Question / text helpers
    // -------------------------------------------------------------------------

    /**
     * Map a LIX readability score to a 1–10 difficulty seed value.
     *
     * @param float $lix
     * @return int
     */
    protected static function get_lix_rating(float $lix): int {
        if ($lix < 40) {
            return 1;
        }
        if ($lix < 50) {
            return 2;
        }
        if ($lix < 53) {
            return 3;
        }
        if ($lix < 56) {
            return 4;
        }
        if ($lix < 59) {
            return 5;
        }
        if ($lix < 62) {
            return 6;
        }
        if ($lix < 64) {
            return 7;
        }
        if ($lix < 66) {
            return 8;
        }
        if ($lix < 68) {
            return 9;
        }
        return 10;
    }

    /**
     * Return a baseline difficulty value for a given Moodle question type.
     *
     * @param string $qtype
     * @return int
     */
    protected static function get_question_type_rating(string $qtype): int {
        switch ($qtype) {
            case 'calculated':
            case 'ddtoimage_base':
            case 'gapselect_base':
            case 'match':
            case 'missingtype':
            case 'multianswer':
            case 'multichoice':
            case 'numerical':
            case 'random':
            case 'randomsmatch':
                return 40;
            case 'description':
            case 'essay':
            case 'shortanswer':
                return 80;
            case 'truefalse':
            default:
                return 0;
        }
    }

    /**
     * Fetch question and answer rows from the question bank.
     *
     * @param int $questionid
     * @return array  ['questionData' => [...], 'answerData' => [...]]
     */
    protected static function get_question_bank_data(int $questionid): array {
        global $DB;

        try {
            return [
                'questionData' => $DB->get_records_sql('SELECT * FROM {question} WHERE id = :id', ['id' => $questionid]),
                'answerData'   => $DB->get_records_sql('SELECT * FROM {question_answers} WHERE question = :id', ['id' => $questionid]),
            ];
        } catch (Exception $e) {
            debugging('longpage elo_services: get_question_bank_data - ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['questionData' => [], 'answerData' => []];
        }
    }

    /**
     * Compute an answer-based difficulty modifier for initial calibration.
     *
     * @param array $qdata  Return value of get_question_bank_data().
     * @return float
     */
    protected static function calculate_answer_rating(array $qdata): float {
        if (empty($qdata['answerData'])) {
            return 5.0;
        }

        $counteranswer  = 0;
        $countercorrect = 0;

        foreach ($qdata['answerData'] as $answer) {
            $counteranswer++;
            if ((float) $answer->fraction > 0) {
                $countercorrect++;
            }
        }

        $rating = $counteranswer;
        if ($countercorrect > 0) {
            $rating += $counteranswer / $countercorrect;
        }

        return (float) $rating;
    }

    /**
     * Check how many times each question in the list has been answered (and how
     * many times it was answered correctly) by the given user.
     *
     * @param array $questions  Array of adaptive_question records (stdClass).
     * @param int   $userid
     * @return array  [ questionid => ['right' => int, 'count' => int], ... ]
     */
    protected static function check_question_attempts(array $questions, int $userid): array {
        global $DB;

        $counts = [];
        foreach ($questions as $q) {
            $qid      = $q->questionid;
            $attempts = $DB->get_records_sql(
                'SELECT qa.id AS attempt_id, qa.*, COUNT(uqa.userid) AS user_attempt_count
                   FROM {question_attempts} qa
                   JOIN {question_attempt_steps} uqa ON qa.id = uqa.questionattemptid
                  WHERE qa.questionid = :questionid AND uqa.userid = :userid
               GROUP BY qa.id',
                ['questionid' => $qid, 'userid' => $userid]
            );

            $right = 0;
            $count = 0;
            foreach ($attempts as $attempt) {
                if ($attempt->rightanswer === $attempt->responsesummary) {
                    $right++;
                }
                $count++;
            }

            $counts[$qid] = ['right' => $right, 'count' => $count];
        }

        return $counts;
    }
}
