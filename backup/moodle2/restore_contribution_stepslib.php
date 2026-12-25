<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Restore structure step for mod_contribution.
 *
 * @package    mod_contribution
 * @category   backup
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restores the activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_contribution_activity_structure_step extends restore_activity_structure_step {
    /** @var stdClass[] Dependencies held back until every round of the activity has a new id. */
    protected $pendingdeps = [];

    /** @var stdClass[] Rounds whose open trigger points at another round, held back the same way. */
    protected $pendingtriggers = [];

    /** @var stdClass[] Integrity flags held back until every round and person is mapped (their details name both). */
    protected $pendingflags = [];

    /** @var int[] Rows of entries made on a student's behalf (old ids), whose void is mapped after the overrides. */
    protected $pendingonbehalf = [];

    /** @var array[] The decisions restored (new id => the old ids of their flags), whose flags are mapped after them. */
    protected $pendingdecisions = [];

    /**
     * Declares the paths to process.
     *
     * @return restore_path_element[] The paths, wrapped for an activity.
     */
    protected function define_structure() {
        $round = '/activity/contribution/rounds/round';
        $paths = [
            new restore_path_element('contribution', '/activity/contribution'),
            new restore_path_element('contribution_round', $round),
            new restore_path_element('contribution_question', $round . '/questions/question'),
            new restore_path_element('contribution_criterion', $round . '/criteria/criterion'),
            new restore_path_element('contribution_rule', $round . '/rules/rule'),
            new restore_path_element('contribution_dep', $round . '/deps/dep'),
            new restore_path_element('contribution_reminder', $round . '/reminders/reminder'),
            new restore_path_element('contribution_tag', $round . '/tags/tag'),
        ];
        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element('contribution_snapshot', $round . '/snapshots/snapshot');
            $paths[] = new restore_path_element('contribution_allocation', $round . '/allocations/allocation');
            $paths[] = new restore_path_element('contribution_submission', $round . '/submissions/submission');
            $paths[] = new restore_path_element('contribution_rating', $round . '/submissions/submission/ratings/rating');
            $paths[] = new restore_path_element('contribution_answer', $round . '/submissions/submission/answers/answer');
            $paths[] = new restore_path_element(
                'contribution_nomination',
                $round . '/submissions/submission/nominations/nomination'
            );
            $paths[] = new restore_path_element('contribution_excusal', $round . '/excusals/excusal');
        }
        // Overrides of a round's dates: a team's with or without user data, a student's with them (the backup holds
        // only those it may).
        $paths[] = new restore_path_element('contribution_dateoverride', $round . '/dateoverrides/dateoverride');
        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element('contribution_moderation', $round . '/moderations/moderation');
            $paths[] = new restore_path_element('contribution_flag', $round . '/flags/flag');
            $paths[] = new restore_path_element('contribution_hold', $round . '/holds/hold');
            $activity = '/activity/contribution';
            $paths[] = new restore_path_element('contribution_lead', $activity . '/leads/lead');
            $paths[] = new restore_path_element('contribution_primaryteam', $activity . '/primaryteams/primaryteam');
            $paths[] = new restore_path_element('contribution_statement', $activity . '/statements/statement');
            $paths[] = new restore_path_element('contribution_result', $activity . '/results/result');
            $paths[] = new restore_path_element('contribution_teamgrade', $activity . '/teamgrades/teamgrade');
            $paths[] = new restore_path_element('contribution_decision', $activity . '/decisions/decision');
            $paths[] = new restore_path_element('contribution_onbehalf', $activity . '/onbehalfs/onbehalf');
            $paths[] = new restore_path_element('contribution_override', $activity . '/overrides/override');
            $paths[] = new restore_path_element('contribution_appeal', $activity . '/appeals/appeal');
            $paths[] = new restore_path_element('contribution_ack', $activity . '/acks/ack');
        }
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Whether this restore brings the user data.
     *
     * @return bool
     */
    protected function with_users(): bool {
        return (bool)$this->get_setting_value('userinfo');
    }

    /**
     * The new id of a person, or 0 when the person was not restored.
     *
     * @param mixed $oldid The id in the backup.
     * @return int
     */
    protected function user(mixed $oldid): int {
        return empty($oldid) ? 0 : (int)$this->get_mappingid('user', (int)$oldid);
    }

    /**
     * The new id of a round, or 0 for the activity (0) or a round not restored.
     *
     * @param mixed $oldid The id in the backup.
     * @return int
     */
    protected function round(mixed $oldid): int {
        return empty($oldid) ? 0 : (int)$this->get_mappingid('contribution_round', (int)$oldid);
    }

    /**
     * Restores the activity record.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution($data) {
        global $DB;

        $data = (object)$data;
        $data->course = $this->get_courseid();
        $data->hardreleasedate = $this->apply_date_offset($data->hardreleasedate);
        $data->teamgrouping = $this->map_optional('grouping', $data->teamgrouping);
        if (!empty($data->leadroleid)) {
            $data->leadroleid = $this->get_mappingid('role', $data->leadroleid) ?: null;
            if (!$data->leadroleid) {
                $data->leadsource = 'manual';
            }
        }
        if ($data->grade < 0) {
            $data->grade = -(int)$this->get_mappingid('scale', abs($data->grade));
        }
        if (!\mod_contribution\calc\registry::exists((string)($data->calculator ?? ''))) {
            // A calculator that is not installed here: the activity falls back to the default (WebPA).
            $data->calculator = \mod_contribution\calc\registry::DEFAULT;
            $data->calcconfig = null;
        }
        // The results page's sections: a backup made before version 0.6.0 has none, and gets what the upgrade gave
        // every activity (the breakdown, the position as a band, the 360 degree comparison); a value this version does
        // not know is the default too.
        $data->showbreakdown = isset($data->showbreakdown) ? (int)!empty($data->showbreakdown) : 1;
        $data->show360 = isset($data->show360) ? (int)!empty($data->show360) : 1;
        $positions = \mod_contribution\local\activity_settings::POSITIONSHOW;
        if (!in_array($data->positionshow ?? null, $positions, true)) {
            $data->positionshow = $positions[0];
        }
        // The acknowledgement: a backup made before version 0.7.0 asks for none, as the upgrade left every activity.
        $data->askack = (int)!empty($data->askack);
        $data->completionack = $data->askack ? (int)!empty($data->completionack) : 0;
        // Whether teachers were told that the results could not be released at the final release date belongs to the
        // run with its people: a restore without them starts untold.
        $data->releasenotice = $this->with_users() ? (int)($data->releasenotice ?? 0) : 0;
        // The linked activity is mapped by the task after every activity is restored.

        $newid = $DB->insert_record('contribution', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restores a round: as a draft without user data; with them, in the state it had, with its snapshot and pairs.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_round($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->groupingid = $this->map_optional('grouping', $data->groupingid);
        foreach (['timeopen', 'timedue', 'timecutoff', 'timerelease'] as $field) {
            $data->$field = $this->apply_date_offset($data->$field);
        }
        $states = ['draft', 'scheduled', 'open', 'closed', 'review', 'released'];
        if ($this->with_users() && in_array($data->status ?? '', $states, true)) {
            // The run comes with its people: the round keeps its state, its frozen pairs and when it was released.
            $data->allocationfrozen = (int)!empty($data->allocationfrozen);
            $data->snapshottime = (int)($data->snapshottime ?? 0);
            $data->snapshotack = $data->snapshotack ?? null;
            $data->releasedtime = (int)($data->releasedtime ?? 0);
        } else {
            $data->status = 'draft';
            $data->allocationfrozen = 0;
            $data->snapshottime = 0;
            $data->snapshotack = null;
            $data->releasedtime = 0;
        }
        // A backup made before version 0.3.1 has neither switch: its rounds rated both ways and sent no notices, so
        // they keep doing so.
        $data->allowmutual = isset($data->allowmutual) ? (int)!empty($data->allowmutual) : 1;
        $data->notifynewpairs = isset($data->notifynewpairs) ? (int)!empty($data->notifynewpairs) : 0;
        // A backup made before version 0.5.0 has no factor cap: off, as the round was.
        $data->capfactor = isset($data->capfactor) ? (float)$data->capfactor : 0;
        $data->capfactorlate = isset($data->capfactorlate) ? (int)!empty($data->capfactorlate) : 1;
        // Who sees the comments about a person: a backup made before version 0.6.0 has no value and gets the upgrade's,
        // without the rater's name; so does a value this version does not know.
        $visibilities = \mod_contribution\local\round\round_settings::COMMENTVISIBILITY;
        if (!in_array($data->commentvisibility ?? null, $visibilities, true)) {
            $data->commentvisibility = \mod_contribution\local\moderation\visibility::ANONYMOUS;
        }
        // The lead's extra reminder went in the run the user data belong to; without them it goes again.
        $data->leadremindersent = $this->with_users() ? (int)($data->leadremindersent ?? 0) : 0;
        // The seed of the shuffled feedback belongs to the release of the run; a backup made before 1.0.3 has none, and
        // the round fields of part B take the values that keep its behaviour (their defaults).
        $data->feedbackseed = $this->with_users() ? (int)($data->feedbackseed ?? 0) : 0;
        // The required network address: a backup made before 1.0.3 has none, as its rounds had; a list this version
        // cannot read is left out rather than letting nobody in.
        $subnet = \mod_contribution\local\participation\network::normalise((string)($data->subnet ?? ''));
        $data->subnet = \mod_contribution\local\participation\network::refusal($subnet) === null ? $subnet : '';
        if ($subnet !== $data->subnet) {
            // Said in the restore's log, as for an override's list: the teacher sets the address again.
            $this->log('mod_contribution: the network address list "' . $subnet . '" of the round "' . $data->name
                . '" cannot be read; the round is restored with no restriction', backup::LOG_WARNING);
        }
        if (!\mod_contribution\rank\registry::exists((string)($data->rankmethod ?? ''))) {
            // A method that is not installed here: the round falls back to the default method.
            $data->rankmethod = \mod_contribution\rank\registry::DEFAULT;
            $data->rankconfig = null;
        }

        // The round's secret: with its people the round keeps it, and with it its aliases; without them it is a new
        // round and draws its own, whether the backup holds the secret or, made without user data, only that there was
        // one.
        $salt = \mod_contribution\local\round\salt::clean($data->salt ?? null);
        $salted = $salt !== null || !empty($data->salted);
        $data->salt = $this->with_users() ? $salt : ($salted ? \mod_contribution\local\round\salt::draw() : null);

        // Hidden from the teachers too only where the results cannot tell: a round with the current rules that has not
        // opened, from a course where the ranking method was another or a build of this release, is hidden from the
        // students.
        $settings = \mod_contribution\local\round\round_settings::class;
        if ($data->salt !== null && in_array($data->status, ['draft', 'scheduled'], true) && $settings::results_tell($data)) {
            $data->anonymity = \mod_contribution\local\rating\anonymity::ANON_STUDENTS;
            $this->log('mod_contribution: the results of the round "' . $data->name . '" would tell who gave what; it is '
                . 'restored as "Hidden from students", not from teachers too', backup::LOG_WARNING);
        }

        // Which raters the minimum counts: as in the backup; from a release before 1.0.5 the older count for a round
        // whose results students saw.
        $seen = $data->status === 'released' || !empty($data->releasedtime) || !empty($data->feedbackseed);
        $data->minreal = $this->with_users() ? (int)!empty($data->minreal ?? !$seen) : 1;

        $newid = $DB->insert_record('contribution_round', $data);
        $this->set_mapping('contribution_round', $oldid, $newid);

        if ($data->opentrigger === 'afterround' && !empty($data->opentriggerref)) {
            $this->pendingtriggers[$newid] = (int)$data->opentriggerref;
        }
    }

    /**
     * Restores a ranking criterion.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_criterion($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $newid = $DB->insert_record('contribution_criteria', $data);
        $this->set_mapping('contribution_criterion', $oldid, $newid);
    }

    /**
     * Restores a rule row.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_rule($data) {
        global $DB;

        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        foreach (['ratersettype' => 'raterparam', 'rateesettype' => 'rateeparam'] as $typefield => $paramfield) {
            $itemname = $this->rule_param_itemname($data->$typefield);
            if ($itemname === null || empty($data->$paramfield)) {
                continue;
            }
            $newparam = $this->map_rule_param($itemname, (int)$data->$paramfield);
            if ($newparam) {
                $data->$paramfield = $newparam;
            } else {
                $data->enabled = 0;
            }
        }
        $DB->insert_record('contribution_rule', $data);
    }

    /**
     * Holds back a dependency until every round has its new id.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_dep($data) {
        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $this->pendingdeps[] = $data;
    }

    /**
     * Restores a reminder: not yet sent without user data; with them, sent or not as it was, so nobody is reminded
     * twice.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_reminder($data) {
        global $DB;

        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        if ($this->with_users()) {
            $data->sent = (int)!empty($data->sent);
            $data->timesent = (int)($data->timesent ?? 0);
        } else {
            $data->sent = 0;
            $data->timesent = 0;
        }
        $DB->insert_record('contribution_reminder', $data);
    }

    /**
     * Restores an outcome tag of a round or of one of its criteria.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_tag($data) {
        global $DB;

        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->contributionid = $this->get_new_parentid('contribution');
        if (!empty($data->criterionid)) {
            $data->criterionid = (int)$this->get_mappingid('contribution_criterion', $data->criterionid);
            if (!$data->criterionid) {
                return;
            }
        }
        $data->usermodified = 0;
        $DB->insert_record('contribution_tag', $data);
    }

    /**
     * Restores a person's place in a round's snapshot (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_snapshot($data) {
        global $DB;
        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        $data->groupid = $this->map_optional('group', $data->groupid);
        $DB->insert_record('contribution_snapshot', $data);
    }

    /**
     * Restores a pair of a round (user data): rater, person rated, the team of the person rated and the aliases.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_allocation($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->raterid = $this->user($data->raterid);
        $data->rateeid = $this->user($data->rateeid);
        if (!$data->raterid || !$data->rateeid) {
            return;
        }
        $data->rateegroupid = $this->map_optional('group', $data->rateegroupid);
        $newid = $DB->insert_record('contribution_allocation', $data);
        $this->set_mapping('contribution_allocation', $oldid, $newid);
    }

    /**
     * Restores a rater's submission of a round (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_submission($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->raterid = $this->user($data->raterid);
        if (!$data->raterid) {
            return;
        }
        // The reasons for an equal split, by card: a team's card named by its group.
        $flat = json_decode((string)($data->flatreason ?? ''), true);
        if (is_array($flat)) {
            $mapped = [];
            foreach ($flat as $card => $text) {
                if (preg_match('~^g(\d+)$~', (string)$card, $m)) {
                    $card = 'g' . $this->map_optional('group', (int)$m[1]);
                }
                $mapped[$card] = $text;
            }
            $data->flatreason = json_encode($mapped, JSON_UNESCAPED_UNICODE);
        }
        $newid = $DB->insert_record('contribution_submission', $data);
        $this->set_mapping('contribution_submission', $oldid, $newid);
    }

    /**
     * Restores one rating of a submission (user data): its pair and criterion mapped.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_rating($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->submissionid = (int)$this->get_new_parentid('contribution_submission');
        $data->allocationid = (int)$this->get_mappingid('contribution_allocation', (int)$data->allocationid);
        if (!$data->submissionid || !$data->allocationid) {
            return;
        }
        if (!empty($data->criterionid)) {
            $data->criterionid = (int)$this->get_mappingid('contribution_criterion', (int)$data->criterionid);
            if (!$data->criterionid) {
                return;
            }
        }
        $newid = $DB->insert_record('contribution_rating', $data);
        $this->set_mapping('contribution_rating', $oldid, $newid);
    }

    /**
     * Restores an evidence question of a round: a setting, with or without user data.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_question($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $newid = $DB->insert_record('contribution_question', $data);
        $this->set_mapping('contribution_question', $oldid, $newid);
    }

    /**
     * Restores a rater's answer to an evidence question about one person (user data): its pair and question mapped.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_answer($data) {
        global $DB;
        $data = (object)$data;
        $data->submissionid = (int)$this->get_new_parentid('contribution_submission');
        $data->allocationid = (int)$this->get_mappingid('contribution_allocation', (int)$data->allocationid);
        $data->questionid = (int)$this->get_mappingid('contribution_question', (int)$data->questionid);
        if ($data->submissionid && $data->allocationid && $data->questionid) {
            $DB->insert_record('contribution_answer', $data);
        }
    }

    /**
     * Restores a rater's nomination (user data): the person named mapped; "I would rather not say" (0) as it is; a
     * person not restored leaves the nomination out.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_nomination($data) {
        global $DB;
        $data = (object)$data;
        $data->submissionid = (int)$this->get_new_parentid('contribution_submission');
        $named = (int)$data->rateeid;
        $data->rateeid = $this->user($named);
        if ($data->submissionid && (!$named || $data->rateeid)) {
            $DB->insert_record('contribution_nomination', $data);
        }
    }

    /**
     * Restores a decision on a cluster, a selection or a team (user data): its team, teachers and members mapped (a
     * member not restored leaves it, as privacy deletion does); its flags once they are restored (after_execute()).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_decision($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->groupid = $this->map_optional('group', $data->groupid);
        $data->userid = $this->user($data->userid);
        $data->undoneby = $this->user($data->undoneby);
        $data->members = json_encode(array_values(array_filter(array_map(
            fn($id) => $this->user($id),
            json_decode((string)$data->members, true) ?: []
        ))));
        $flags = array_map('intval', json_decode((string)$data->flags, true) ?: []);
        $data->flags = '[]';
        $newid = $DB->insert_record('contribution_decision', $data);
        $this->set_mapping('contribution_decision', $oldid, $newid);
        $this->pendingdecisions[$newid] = $flags;
    }

    /**
     * Restores an extension or excusal of a round (user data), with the file of its request.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_excusal($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        if (!empty($data->userid)) {
            $data->userid = $this->user($data->userid);
            if (!$data->userid) {
                return;
            }
        }
        if (!empty($data->groupid)) {
            $data->groupid = $this->map_optional('group', $data->groupid);
            if (!$data->groupid) {
                return;
            }
        }
        $data->requestedby = $this->user($data->requestedby);
        $data->decidedby = $this->user($data->decidedby);
        $newid = $DB->insert_record('contribution_excusal', $data);
        $this->set_mapping('contribution_excusal', $oldid, $newid, true);
    }

    /**
     * Restores an override of a round's dates and network address: a team's (with or without user data) or a student's
     * (with them); the student, the team and who saved it mapped (an override whose student or team is not restored is
     * left out), its dates moved with the course, its own list of network addresses checked as the round's (an empty or
     * unreadable list follows the round, with a line in the restore log).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_dateoverride($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->userid = (int)($data->userid ?? 0);
        $data->groupid = (int)($data->groupid ?? 0);
        if ($data->userid) {
            if (!$this->with_users()) {
                return;
            }
            $data->userid = $this->user($data->userid);
            $data->groupid = 0;
        } else {
            $data->groupid = $this->map_optional('group', $data->groupid);
        }
        if (!$data->roundid || (!$data->userid && !$data->groupid)) {
            return;
        }
        foreach (['timeopen', 'timedue', 'timecutoff'] as $field) {
            $data->$field = empty($data->$field) ? null : $this->apply_date_offset((int)$data->$field);
        }
        $network = \mod_contribution\local\participation\network::class;
        $data->subnetmode = in_array($data->subnetmode ?? null, $network::MODES, true) ? $data->subnetmode : $network::ROUND;
        $data->subnet = $data->subnetmode === $network::OWN ? $network::normalise((string)($data->subnet ?? '')) : null;
        if ($data->subnetmode === $network::OWN && (!$network::items((string)$data->subnet) || $network::refusal($data->subnet))) {
            // An own list that is empty or that core cannot read follows the round, never "no restriction".
            $this->log('mod_contribution: an override\'s own network address list "' . $data->subnet
                . '" is empty or cannot be read; the override follows the round\'s address', backup::LOG_WARNING);
            $data->subnetmode = $network::ROUND;
            $data->subnet = null;
        }
        $data->usermodified = $this->with_users() ? $this->user($data->usermodified ?? 0) : 0;
        if (!$this->with_users()) {
            // A backup made by an earlier build may carry a team override's reason: it is not restored without user
            // data.
            $data->reason = null;
        }
        unset($data->excusalid);
        // The notice of a later own opening went in the run the user data belong to; without them it goes again.
        $data->opennotified = $this->with_users() ? (int)($data->opennotified ?? 0) : 0;
        if (
            $DB->record_exists('contribution_dateoverride', ['roundid' => $data->roundid, 'userid' => $data->userid,
                'groupid' => $data->groupid])
        ) {
            return;
        }
        $newid = $DB->insert_record('contribution_dateoverride', $data);
        $this->set_mapping('contribution_dateoverride', $oldid, $newid);
    }

    /**
     * Restores a step of a comment's moderation (user data): its rating mapped.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_moderation($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->ratingid = (int)$this->get_mappingid('contribution_rating', (int)$data->ratingid);
        if (!$data->ratingid) {
            return;
        }
        $data->usermodified = $this->user($data->usermodified);
        $newid = $DB->insert_record('contribution_moderation', $data);
        $this->set_mapping('contribution_moderation', $oldid, $newid);
    }

    /**
     * Holds an integrity flag back until every round and person is mapped (user data): its details name people and
     * other rounds.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_flag($data) {
        $data = (object)$data;
        $data->roundid = $this->get_new_parentid('contribution_round');
        $this->pendingflags[] = $data;
    }

    /**
     * Restores a team held back at a release (user data), when its team came along; the results keep their own state.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_hold($data) {
        global $DB;
        $data = (object)$data;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->roundid = $this->get_new_parentid('contribution_round');
        $data->groupid = $this->map_optional('group', $data->groupid);
        if ($data->groupid) {
            $DB->insert_record('contribution_hold', $data);
        }
    }

    /**
     * Restores a team lead flag (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_lead($data) {
        global $DB;
        $data = (object)$data;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        $data->groupid = $this->map_optional('group', $data->groupid);
        if (!$data->userid || !$data->groupid) {
            return;
        }
        $data->usermodified = $this->user($data->usermodified);
        $DB->insert_record('contribution_leads', $data);
    }

    /**
     * Restores a person's primary team (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_primaryteam($data) {
        global $DB;
        $data = (object)$data;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        $data->groupid = $this->map_optional('group', $data->groupid);
        if (!$data->userid || !$data->groupid) {
            return;
        }
        $data->groupingid = $this->map_optional('grouping', $data->groupingid);
        $data->usermodified = $this->user($data->usermodified);
        $DB->insert_record('contribution_primaryteam', $data);
    }

    /**
     * Restores a contribution statement (user data), with its files.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_statement($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->roundid = $this->round($data->roundid);
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        $newid = $DB->insert_record('contribution_statement', $data);
        $this->set_mapping('contribution_statement', $oldid, $newid, true);
    }

    /**
     * Restores a result (user data): the activity's, a round's or a criterion's.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_result($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        if (!empty($data->roundid)) {
            $data->roundid = $this->round($data->roundid);
            if (!$data->roundid) {
                return;
            }
        }
        if (!empty($data->criterionid)) {
            $data->criterionid = (int)$this->get_mappingid('contribution_criterion', (int)$data->criterionid);
            if (!$data->criterionid) {
                return;
            }
        }
        $data->groupid = $this->map_optional('group', $data->groupid);
        $data->usermodified = $this->user($data->usermodified);
        $data->breakdown = $this->breakdown($data->breakdown ?? null);
        $newid = $DB->insert_record('contribution_result', $data);
        $this->set_mapping('contribution_result', $oldid, $newid);
    }

    /**
     * A result's breakdown with the rounds it names mapped to the restored rounds: in a line whose value is a set of
     * values, "round" and "earlier" (one id each) and "rounds" (a list of ids); a round not restored becomes 0, which
     * reads as a round that is gone.
     *
     * @param string|null $json The stored breakdown.
     * @return string|null
     */
    protected function breakdown(?string $json): ?string {
        $lines = $json === null || $json === '' ? null : json_decode($json, true);
        if (!is_array($lines)) {
            return $json;
        }
        $changed = false;
        foreach ($lines as $i => $line) {
            if (!is_array($line) || !isset($line['value']) || !is_array($line['value'])) {
                continue;
            }
            $value = $line['value'];
            foreach (['round', 'earlier'] as $key) {
                if (array_key_exists($key, $value) && is_scalar($value[$key])) {
                    $value[$key] = $this->round($value[$key]);
                    $changed = true;
                }
            }
            if (isset($value['rounds']) && is_array($value['rounds'])) {
                $value['rounds'] = array_map(fn($id) => is_scalar($id) ? $this->round($id) : $id, $value['rounds']);
                $changed = true;
            }
            $lines[$i]['value'] = $value;
        }
        return $changed ? json_encode($lines) : $json;
    }

    /**
     * Restores a team grade typed in the activity (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_teamgrade($data) {
        global $DB;
        $data = (object)$data;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->groupid = $this->map_optional('group', $data->groupid);
        if (!$data->groupid) {
            return;
        }
        $data->usermodified = $this->user($data->usermodified);
        $DB->insert_record('contribution_teamgrade', $data);
    }

    /**
     * Restores a row of the record of entries made on a student's behalf (user data), with its files: the student, the
     * operator and the decider mapped (an operator or decider not restored becomes 0, as privacy deletion leaves them),
     * the round and the entry (the submission or the statement).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_onbehalf($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        if (!empty($data->roundid)) {
            $data->roundid = $this->round($data->roundid);
            if (!$data->roundid) {
                return;
            }
        }
        $itemname = $data->kind === \mod_contribution\local\onbehalf\entries::RATING ? 'contribution_submission'
            : 'contribution_statement';
        $data->entryid = (int)$this->get_mappingid($itemname, (int)$data->entryid);
        if (!$data->entryid) {
            return;
        }
        $data->operatorid = $this->user($data->operatorid);
        $data->decidedby = $this->user($data->decidedby);
        $this->pendingonbehalf[] = (int)$oldid;
        $newid = $DB->insert_record('contribution_onbehalf', $data);
        $this->set_mapping('contribution_onbehalf', $oldid, $newid, true);
    }

    /**
     * Restores a row of the record of changes to results (user data): a change, a step of a mark, or a proposal.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_override($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        if (!empty($data->roundid)) {
            $data->roundid = $this->round($data->roundid);
            if (!$data->roundid) {
                return;
            }
        }
        if (!empty($data->targetref)) {
            // The rater whose rating was left out; a rater not restored leaves the row out, as their rating is gone.
            $data->targetref = $this->user($data->targetref);
            if (!$data->targetref) {
                return;
            }
        }
        $data->proposedby = $this->user($data->proposedby);
        $data->decidedby = $this->user($data->decidedby);
        // The decision the row belongs to, restored before it.
        $data->decisionid = empty($data->decisionid) ? 0 : (int)$this->get_mappingid(
            'contribution_decision',
            (int)$data->decisionid
        );
        $newid = $DB->insert_record('contribution_override', $data);
        $this->set_mapping('contribution_override', $oldid, $newid);
    }

    /**
     * Restores an appeal (user data), with its file and the change it started.
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_appeal($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        $data->roundid = $this->round($data->roundid);
        $data->groupid = $this->map_optional('group', $data->groupid);
        $data->respondedby = $this->user($data->respondedby);
        $data->takenby = $this->user($data->takenby);
        $data->overrideid = empty($data->overrideid) ? 0
            : (int)$this->get_mappingid('contribution_override', (int)$data->overrideid);
        $newid = $DB->insert_record('contribution_appeal', $data);
        $this->set_mapping('contribution_appeal', $oldid, $newid, true);
    }

    /**
     * Restores an acknowledgement of results (user data).
     *
     * @param array $data The backed-up record.
     * @return void
     */
    protected function process_contribution_ack($data) {
        global $DB;
        $data = (object)$data;
        $data->contributionid = $this->get_new_parentid('contribution');
        $data->userid = $this->user($data->userid);
        if (!$data->userid) {
            return;
        }
        $data->roundid = $this->round($data->roundid);
        $DB->insert_record('contribution_ack', $data);
    }

    /**
     * Inserts the held-back integrity flags with every person, team and round of their details mapped, and the people
     * and the decision of each entry of their history.
     *
     * @return void
     */
    protected function restore_flags(): void {
        global $DB;
        foreach ($this->pendingflags as $flag) {
            $map = fn($id) => $this->user($id);
            $subjects = array_values(array_filter(array_map($map, json_decode((string)$flag->subjects, true) ?: [])));
            if (!$subjects) {
                continue;
            }
            sort($subjects);
            $flag->subjects = json_encode($subjects);
            $flag->groupid = $this->map_optional('group', $flag->groupid);
            $flag->reviewedby = $this->user($flag->reviewedby);
            $details = json_decode((string)$flag->details, true);
            if (is_array($details)) {
                $flag->details = json_encode($this->map_flag_values($details));
            }
            $actions = json_decode((string)($flag->actions ?? ''), true);
            if (is_array($actions)) {
                foreach ($actions as $i => $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    foreach (['userid', 'rater'] as $name) {
                        if (isset($entry[$name]) && is_scalar($entry[$name])) {
                            $actions[$i][$name] = $this->user($entry[$name]);
                        }
                    }
                    if (isset($entry['people']) && is_array($entry['people'])) {
                        $actions[$i]['people'] = array_values(array_filter(array_map($map, $entry['people'])));
                    }
                    if (isset($entry['decision']) && is_scalar($entry['decision'])) {
                        // Undoing the decision opens the flags whose last action names it (decisions:undo()).
                        $actions[$i]['decision'] = (int)$this->get_mappingid('contribution_decision', (int)$entry['decision']);
                    }
                }
                $flag->actions = json_encode($actions);
            }
            $oldid = (int)$flag->id;
            unset($flag->id);
            // The decisions name their flags; the clusters are worked out again when the flags are next looked at.
            $flag->clusterid = 0;
            $flag->clustersize = 0;
            $this->set_mapping('contribution_flag', $oldid, $DB->insert_record('contribution_flag', $flag));
        }
    }

    /**
     * A flag's details, or its finding's identity, with the ids mapped: people (single, lists, and values kept by
     * person), teams and rounds; the finding's key rebuilt from them.
     *
     * @param array $values The details or identity, decoded.
     * @return array
     */
    protected function map_flag_values(array $values): array {
        $map = fn($id) => $this->user($id);
        foreach (['rater', 'person'] as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) {
                $values[$key] = $this->user($values[$key]);
            }
        }
        foreach (['pair', 'raters', 'people', 'subjects'] as $key) {
            if (isset($values[$key]) && is_array($values[$key])) {
                $values[$key] = array_values(array_filter(array_map($map, $values[$key])));
                if ($key !== 'pair' && $key !== 'raters') {
                    sort($values[$key]);
                }
            }
        }
        if (isset($values['reliability']) && is_array($values['reliability'])) {
            $mapped = [];
            foreach ($values['reliability'] as $id => $value) {
                if ($newid = $this->user($id)) {
                    $mapped[$newid] = $value;
                }
            }
            $values['reliability'] = $mapped;
        }
        if (isset($values['deviations']) && is_array($values['deviations'])) {
            // The people whose points stand far from the rater's own answers, each with their numbers and the reason
            // given.
            $mapped = [];
            foreach ($values['deviations'] as $one) {
                if ($newid = $this->user($one['person'] ?? 0)) {
                    $mapped[] = ['person' => $newid] + $one;
                }
            }
            $values['deviations'] = $mapped;
        }
        foreach (['team', 'card'] as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) {
                $values[$key] = $this->map_optional('group', $values[$key]);
            }
        }
        if (isset($values['otherround']) && is_scalar($values['otherround'])) {
            $values['otherround'] = $this->round($values['otherround']);
        }
        // The rounds a pattern was found in (a pair that puts each other first keeps their number under the same name),
        // and the teams rated by two who favour each other.
        $lists = ['rounds' => fn($id) => $this->round($id), 'cards' => fn($id) => $this->map_optional('group', $id)];
        foreach ($lists as $key => $new) {
            if (isset($values[$key]) && is_array($values[$key])) {
                $values[$key] = array_values(array_filter(array_map($new, $values[$key])));
                sort($values[$key]);
            }
        }
        if (isset($values['key']) && is_string($values['key'])) {
            $parts = explode('|', $values['key'], 3);
            $identity = count($parts) === 3 ? json_decode($parts[2], true) : null;
            if (is_array($identity)) {
                unset($identity['key']);
                $values['key'] = \mod_contribution\local\integrity\check_base::finding(
                    $parts[0],
                    $this->map_optional('group', $parts[1]),
                    $this->map_flag_values($identity)
                );
            }
        }
        // The flag of a round hidden from the teachers too keeps each finding it stands for.
        return \mod_contribution\local\integrity\card_findings::map_each(
            $values,
            function (array $ids) use ($map): array {
                $ids = array_values(array_filter(array_map($map, $ids)));
                sort($ids);
                return $ids;
            },
            fn(array $one) => $this->map_flag_values($one)
        );
    }

    /**
     * Inserts the held-back dependencies and round triggers, and restores the intro files.
     *
     * @return void
     */
    protected function after_execute() {
        global $DB;

        foreach ($this->pendingdeps as $dep) {
            $dependsonid = $this->get_mappingid('contribution_round', $dep->dependsonid);
            if ($dependsonid) {
                $dep->dependsonid = $dependsonid;
                $DB->insert_record('contribution_round_dep', $dep);
            }
        }
        foreach ($this->pendingtriggers as $roundid => $oldref) {
            $newref = $this->get_mappingid('contribution_round', $oldref);
            $DB->update_record('contribution_round', (object)[
                'id' => $roundid,
                'opentrigger' => $newref ? 'afterround' : 'date',
                'opentriggerref' => $newref ?: 0,
            ]);
        }

        $this->add_related_files('mod_contribution', 'intro', null);
        if ($this->with_users()) {
            $this->restore_flags();
            // The flags each decision named, by their new ids.
            foreach ($this->pendingdecisions as $decisionid => $flagids) {
                $mapped = array_values(array_filter(array_map(
                    fn($id) => (int)$this->get_mappingid('contribution_flag', (int)$id),
                    $flagids
                )));
                $DB->set_field('contribution_decision', 'flags', json_encode($mapped), ['id' => $decisionid]);
            }
            // The void each entry made on a student's behalf names, by the restored record of changes.
            foreach ($this->pendingonbehalf as $oldid) {
                $newid = (int)$this->get_mappingid('contribution_onbehalf', $oldid);
                $row = $newid ? $DB->get_record('contribution_onbehalf', ['id' => $newid], 'id, overrideid') : null;
                if ($row && (int)$row->overrideid) {
                    $DB->set_field('contribution_onbehalf', 'overrideid', (int)$this->get_mappingid(
                        'contribution_override',
                        (int)$row->overrideid
                    ), ['id' => $newid]);
                }
            }
            // The files of the statements, of the requests for extensions, of the appeals and of the entries made on a
            // student's behalf, by their rows' new ids.
            $areas = [
                \mod_contribution\local\rating\statement::FILEAREA => 'contribution_statement',
                \mod_contribution\local\participation\excusals::FILEAREA => 'contribution_excusal',
                \mod_contribution\local\appeals\appeals::FILEAREA => 'contribution_appeal',
                \mod_contribution\local\onbehalf\entries::FILEAREA_EVIDENCE => 'contribution_onbehalf',
                \mod_contribution\local\onbehalf\entries::FILEAREA_DISPUTE => 'contribution_onbehalf',
            ];
            foreach ($areas as $area => $mapping) {
                $this->add_related_files('mod_contribution', $area, $mapping);
            }
            // A backup made before 1.0.3 holds extensions and no overrides: the extensions are restored as rows of
            // contribution_excusal and read as 1.0.2 read them, so nothing is carried over.
        }
    }

    /**
     * Maps a group or grouping id that may be 0 (meaning "none").
     *
     * @param string $itemname 'group' or 'grouping'.
     * @param mixed $oldid The id in the backup.
     * @return int The new id, or 0 if there is none or it cannot be mapped.
     */
    protected function map_optional(string $itemname, $oldid): int {
        if (empty($oldid)) {
            return 0;
        }
        return $this->map_rule_param($itemname, (int)$oldid);
    }

    /**
     * Tells which kind of id a rule set type's parameter holds.
     *
     * @param string $settype The rule set type.
     * @return string|null The mapping name, or null if the parameter is not an id.
     */
    protected function rule_param_itemname(string $settype): ?string {
        switch ($settype) {
            case 'group':
                return 'group';
            case 'grouping':
                return 'grouping';
            case 'role':
                return 'role';
            default:
                return null;
        }
    }

    /**
     * Maps a rule parameter.
     *
     * @param string $itemname 'group', 'grouping' or 'role'.
     * @param int $oldid The id in the backup.
     * @return int The id to use, or 0 if it cannot be mapped.
     */
    protected function map_rule_param(string $itemname, int $oldid): int {
        global $DB;

        $newid = (int)$this->get_mappingid($itemname, $oldid);
        if ($newid) {
            return $newid;
        }
        if (!$this->task->is_samesite()) {
            return 0;
        }
        $table = ['role' => 'role', 'group' => 'groups', 'grouping' => 'groupings'][$itemname];
        $here = ['id' => $oldid] + ($itemname === 'role' ? [] : ['courseid' => $this->get_courseid()]);
        return $DB->record_exists($table, $here) ? $oldid : 0;
    }
}
