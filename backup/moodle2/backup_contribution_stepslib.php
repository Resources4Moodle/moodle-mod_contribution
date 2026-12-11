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
 * Backup structure step for mod_contribution.
 *
 * @package    mod_contribution
 * @category   backup
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the backup structure (Section 17.1). Without user data: the activity settings, rounds, criteria, rules,
 * dependencies, reminders, outcome tags and the teams' overrides of the rounds' dates (SPEC 22.8). With user data (M7;
 * DECISIONS M1-10, M4.1-09, M5-21, M6-08 ended): also the team leads, primary teams, each round's snapshot, pairs,
 * submissions with their ratings, extensions and excusals with the files of their requests, the students' overrides,
 * the moderation of the comments and the integrity flags; the contribution
 * statements with their files; the results, typed team grades, the record of entries made on a student's behalf with
 * the evidence and the disputes' files (SPEC 21.11), the record of changes with its proposals, the appeals with their
 * files, and the acknowledgements. The stored previews are never backed up (DECISIONS M3.1-02).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_contribution_activity_structure_step extends backup_activity_structure_step {
    /**
     * Builds the backup tree.
     *
     * @return backup_nested_element The root element, wrapped for an activity.
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');
        $contribution = new backup_nested_element('contribution', ['id'], [
            'name', 'intro', 'introformat', 'grade', 'teamgradesource', 'linkedcmid', 'teamgrouping',
            'calculator', 'calcformula', 'calcconfig', 'missingrater', 'factorcapmin', 'factorcapmax', 'gradefloor',
            'policypreset', 'totalpenaltycap', 'leadsource', 'leadroleid', 'releasemode',
            'hardreleasedate', 'completionsubmitall', 'completionontime', 'completionstatement', 'completionack',
            'reviewbelow', 'appealdays', 'releasenotice', 'showbreakdown', 'positionshow', 'show360', 'askack', 'timecreated',
            'timemodified', 'reviewweight', 'showdistribution', 'reviewpool', 'reviewmin', 'reviewsdk', 'reviewfloor',
            'reviewfloormark',
        ]);

        $rounds = new backup_nested_element('rounds');
        $round = new backup_nested_element('round', ['id'], [
            'roundtype', 'name', 'sortorder', 'varname', 'enabled', 'countsforgrade', 'weight', 'groupingid',
            'preset', 'rulesmode', 'rankmethod', 'rankconfig', 'allownotobserved',
            'notobservedcap', 'anonymity', 'aliasstyle', 'justify', 'justifymin', 'prompts', 'showposition',
            'calibration', 'calibrationformat', 'editafter', 'timeopen', 'timedue', 'timecutoff', 'timerelease',
            'opentrigger', 'opentriggerref', 'latetype', 'latevalue', 'latecap', 'missedtype', 'missedvalue',
            'gates', 'qualitymode', 'qualitypenalty', 'minraters', 'minraterspct', 'fallback',
            'reliabilityweight', 'leadpolicy', 'allowmutual', 'notifynewpairs', 'askwelldone', 'welldonemin', 'showoutcomes',
            'capfactor', 'capfactorlate', 'commentvisibility', 'status', 'allocationfrozen', 'snapshottime', 'snapshotack',
            'releasedtime', 'leadremindersent', 'timecreated', 'timemodified', 'subnet', 'justifyprivate', 'feedbackmin',
            'feedbackseed', 'nominations', 'reviewmark',
        ]);

        // The evidence questions of a round (SPEC 23.3): settings, with and without user data.
        $questions = new backup_nested_element('questions');
        $question = new backup_nested_element('question', ['id'], ['sortorder', 'text', 'anchors', 'weight']);

        // Overrides of a round's dates and network address (SPEC 22.8): a team's travel with the activity, a student's
        // with user data.
        $dateoverrides = new backup_nested_element('dateoverrides');
        $dateoverride = new backup_nested_element('dateoverride', ['id'], ['userid', 'groupid', 'timeopen', 'timedue',
            'timecutoff', 'subnetmode', 'subnet', 'reason', 'opennotified', 'usermodified', 'timecreated',
            'timemodified']);

        $criteria = new backup_nested_element('criteria');
        $criterion = new backup_nested_element('criterion', ['id'], ['name', 'description', 'weight', 'sortorder']);

        $rules = new backup_nested_element('rules');
        $rule = new backup_nested_element('rule', ['id'], [
            'sortorder', 'ratersettype', 'raterparam', 'effect', 'rateesettype', 'rateeparam', 'scope', 'scopen',
            'enabled',
        ]);

        $deps = new backup_nested_element('deps');
        $dep = new backup_nested_element('dep', ['id'], [
            'dependsonid', 'onmissed', 'extrapenalty', 'onlate', 'latepenalty',
        ]);

        $reminders = new backup_nested_element('reminders');
        $reminder = new backup_nested_element('reminder', ['id'], ['relativeto', 'offsetsecs', 'audience', 'sent', 'timesent']);

        // Outcome tags are settings (M4.1): they travel with and without user data, by key with their label.
        $tags = new backup_nested_element('tags');
        $tag = new backup_nested_element('tag', ['id'], ['criterionid', 'entrykey', 'entrylevel', 'recordrevisionid',
            'fwrevisionid', 'share', 'label', 'status', 'timecreated', 'timemodified']);

        // User data of a round (M7): its snapshot, pairs, submissions with their ratings, extensions and excusals, the
        // moderation of its comments and its integrity flags. A round's children come in this order, so that ratings
        // find their pairs and the moderation finds its ratings when restored.
        $snapshots = new backup_nested_element('snapshots');
        $snapshot = new backup_nested_element('snapshot', ['id'], ['userid', 'groupid', 'teamorder', 'islead', 'israter',
            'isratee', 'state', 'source']);
        $allocations = new backup_nested_element('allocations');
        $allocation = new backup_nested_element('allocation', ['id'], ['raterid', 'rateeid', 'rateegroupid', 'alias',
            'teamalias', 'displayorder', 'optional', 'source']);
        $submissions = new backup_nested_element('submissions');
        $submission = new backup_nested_element('submission', ['id'], ['raterid', 'status', 'timefirstview', 'timestarted',
            'timesubmitted', 'timemodified', 'secondsactive', 'orderchanged', 'lateminutes', 'qualityflags', 'flatreason']);
        // A rater's answers to the evidence questions and their nominations (SPEC 23.3, 23.4).
        $answers = new backup_nested_element('answers');
        $answer = new backup_nested_element('answer', ['id'], ['allocationid', 'questionid', 'level']);
        $nominations = new backup_nested_element('nominations');
        $nomination = new backup_nested_element('nomination', ['id'], ['kind', 'rateeid']);
        $ratings = new backup_nested_element('ratings');
        $rating = new backup_nested_element('rating', ['id'], ['allocationid', 'criterionid', 'value', 'outof', 'notobserved',
            'justification', 'justificationformat', 'feedback', 'proposal', 'proposalreason', 'showntext']);
        $excusals = new backup_nested_element('excusals');
        $excusal = new backup_nested_element('excusal', ['id'], ['userid', 'groupid', 'kind', 'newdue', 'newcutoff', 'reason',
            'requestedby', 'status', 'decidedby', 'decisionnote', 'timecreated', 'timedecided', 'timemodified']);
        $moderations = new backup_nested_element('moderations');
        $moderation = new backup_nested_element('moderation', ['id'], ['ratingid', 'field', 'action', 'note', 'noteformat',
            'usermodified', 'timecreated']);
        $flags = new backup_nested_element('flags');
        $flag = new backup_nested_element('flag', ['id'], ['checktype', 'severity', 'subjects', 'details', 'status',
            'reviewedby', 'note', 'timecreated', 'timereviewed', 'groupid', 'actions']);

        // User data of the activity (M7).
        $leads = new backup_nested_element('leads');
        $lead = new backup_nested_element('lead', ['id'], ['groupid', 'userid', 'usermodified', 'timemodified']);
        $primaryteams = new backup_nested_element('primaryteams');
        $primaryteam = new backup_nested_element('primaryteam', ['id'], ['groupingid', 'userid', 'groupid', 'usermodified',
            'timemodified']);
        $statements = new backup_nested_element('statements');
        $statement = new backup_nested_element('statement', ['id'], ['roundid', 'userid', 'text', 'textformat', 'timemodified']);
        $results = new backup_nested_element('results');
        $result = new backup_nested_element('result', ['id'], ['roundid', 'criterionid', 'userid', 'groupid', 'nraters',
            'rawscore', 'normscore', 'factor', 'latepenalty', 'missedpenalty', 'qualitypenalty', 'deppenalty', 'totalpenalty',
            'factorcap', 'teamgrade', 'rawgrade', 'grade', 'fallbackused', 'breakdown', 'flags', 'timecalculated', 'isfinal',
            'state', 'timereleased', 'usermodified', 'pending']);
        $teamgrades = new backup_nested_element('teamgrades');
        $teamgrade = new backup_nested_element('teamgrade', ['id'], ['groupid', 'grade', 'usermodified', 'timemodified']);
        // The decisions on clusters, selections and teams (SPEC 23.8, 23.9), before the record of changes, whose rows name
        // them.
        $decisions = new backup_nested_element('decisions');
        $decision = new backup_nested_element('decision', ['id'], ['kind', 'groupid', 'members', 'flags', 'params', 'note',
            'status', 'userid', 'timecreated', 'undoneby', 'timeundone']);
        // Entries made on a student's behalf from the command line (SPEC 21.11), before the record of changes, whose voids
        // name them.
        $onbehalfs = new backup_nested_element('onbehalfs');
        $onbehalf = new backup_nested_element('onbehalf', ['id'], ['roundid', 'kind', 'entryid', 'userid', 'operatorid',
            'sysuser', 'host', 'reason', 'timecreated', 'entryhash', 'disputestate', 'disputetext', 'timedisputed', 'decidedby',
            'decisionreason', 'timedecided', 'overrideid']);
        $overrides = new backup_nested_element('overrides');
        $override = new backup_nested_element('override', ['id'], ['roundid', 'userid', 'target', 'targetref', 'oldvalue',
            'newvalue', 'reason', 'proposedby', 'status', 'decidedby', 'decisionnote', 'timecreated', 'timedecided', 'decisionid']);
        $appeals = new backup_nested_element('appeals');
        $appeal = new backup_nested_element('appeal', ['id'], ['roundid', 'userid', 'text', 'textformat', 'status', 'response',
            'respondedby', 'timecreated', 'timeresolved', 'groupid', 'overrideid', 'timemodified', 'takenby', 'timetaken']);
        $acks = new backup_nested_element('acks');
        $ack = new backup_nested_element('ack', ['id'], ['roundid', 'userid', 'timeack', 'actionplan', 'actionplanformat']);

        $contribution->add_child($rounds);
        $rounds->add_child($round);
        $round->add_child($questions);
        $questions->add_child($question);
        $round->add_child($criteria);
        $criteria->add_child($criterion);
        $round->add_child($rules);
        $rules->add_child($rule);
        $round->add_child($deps);
        $deps->add_child($dep);
        $round->add_child($reminders);
        $reminders->add_child($reminder);
        $round->add_child($tags);
        $tags->add_child($tag);
        $round->add_child($snapshots);
        $snapshots->add_child($snapshot);
        $round->add_child($allocations);
        $allocations->add_child($allocation);
        $round->add_child($submissions);
        $submissions->add_child($submission);
        $submission->add_child($ratings);
        $ratings->add_child($rating);
        $submission->add_child($answers);
        $answers->add_child($answer);
        $submission->add_child($nominations);
        $nominations->add_child($nomination);
        $round->add_child($excusals);
        $excusals->add_child($excusal);
        $round->add_child($dateoverrides);
        $dateoverrides->add_child($dateoverride);
        $round->add_child($moderations);
        $moderations->add_child($moderation);
        $round->add_child($flags);
        $flags->add_child($flag);
        $contribution->add_child($leads);
        $leads->add_child($lead);
        $contribution->add_child($primaryteams);
        $primaryteams->add_child($primaryteam);
        $contribution->add_child($statements);
        $statements->add_child($statement);
        $contribution->add_child($results);
        $results->add_child($result);
        $contribution->add_child($teamgrades);
        $teamgrades->add_child($teamgrade);
        $contribution->add_child($decisions);
        $decisions->add_child($decision);
        $contribution->add_child($onbehalfs);
        $onbehalfs->add_child($onbehalf);
        $contribution->add_child($overrides);
        $overrides->add_child($override);
        $contribution->add_child($appeals);
        $appeals->add_child($appeal);
        $contribution->add_child($acks);
        $acks->add_child($ack);

        $contribution->set_source_table('contribution', ['id' => backup::VAR_ACTIVITYID]);
        $round->set_source_table('contribution_round', ['contributionid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');
        $criterion->set_source_table('contribution_criteria', ['roundid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');
        $question->set_source_table('contribution_question', ['roundid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');
        $rule->set_source_table('contribution_rule', ['roundid' => backup::VAR_PARENTID], 'sortorder ASC, id ASC');
        $dep->set_source_table('contribution_round_dep', ['roundid' => backup::VAR_PARENTID], 'id ASC');
        $reminder->set_source_table('contribution_reminder', ['roundid' => backup::VAR_PARENTID], 'id ASC');
        $tag->set_source_table('contribution_tag', ['roundid' => backup::VAR_PARENTID], 'criterionid ASC, id ASC');
        // Without user data only the teams' overrides go, without the teacher's reason (free text that may name a
        // student) and without who saved them (B-7).
        $dateoverride->set_source_sql(
            $userinfo ? 'SELECT * FROM {contribution_dateoverride} WHERE roundid = ? ORDER BY id ASC'
                : 'SELECT id, userid, groupid, timeopen, timedue, timecutoff, subnetmode, subnet, NULL AS reason, opennotified,
                          0 AS usermodified, timecreated, timemodified
                     FROM {contribution_dateoverride}
                    WHERE roundid = ? AND groupid > 0
                 ORDER BY id ASC',
            [backup::VAR_PARENTID]
        );

        if ($userinfo) {
            $byround = ['roundid' => backup::VAR_PARENTID];
            $byactivity = ['contributionid' => backup::VAR_PARENTID];
            $snapshot->set_source_table('contribution_snapshot', $byround, 'id ASC');
            $allocation->set_source_table('contribution_allocation', $byround, 'id ASC');
            $submission->set_source_table('contribution_submission', $byround, 'id ASC');
            $rating->set_source_table('contribution_rating', ['submissionid' => backup::VAR_PARENTID], 'id ASC');
            $answer->set_source_table('contribution_answer', ['submissionid' => backup::VAR_PARENTID], 'id ASC');
            $nomination->set_source_table('contribution_nomination', ['submissionid' => backup::VAR_PARENTID], 'id ASC');
            $excusal->set_source_table('contribution_excusal', $byround, 'id ASC');
            $moderation->set_source_table('contribution_moderation', $byround, 'id ASC');
            $flag->set_source_table('contribution_flag', $byround, 'id ASC');
            $lead->set_source_table('contribution_leads', $byactivity, 'id ASC');
            $primaryteam->set_source_table('contribution_primaryteam', $byactivity, 'id ASC');
            $statement->set_source_table('contribution_statement', $byactivity, 'id ASC');
            $result->set_source_table('contribution_result', $byactivity, 'id ASC');
            $teamgrade->set_source_table('contribution_teamgrade', $byactivity, 'id ASC');
            $decision->set_source_table('contribution_decision', $byactivity, 'id ASC');
            $onbehalf->set_source_table('contribution_onbehalf', $byactivity, 'id ASC');
            $override->set_source_table('contribution_override', $byactivity, 'id ASC');
            $appeal->set_source_table('contribution_appeal', $byactivity, 'id ASC');
            $ack->set_source_table('contribution_ack', $byactivity, 'id ASC');
        }

        $contribution->annotate_ids('grouping', 'teamgrouping');
        $contribution->annotate_ids('role', 'leadroleid');
        $round->annotate_ids('grouping', 'groupingid');
        $snapshot->annotate_ids('user', 'userid');
        $snapshot->annotate_ids('group', 'groupid');
        $allocation->annotate_ids('user', 'raterid');
        $allocation->annotate_ids('user', 'rateeid');
        $allocation->annotate_ids('group', 'rateegroupid');
        $submission->annotate_ids('user', 'raterid');
        foreach (['userid', 'requestedby', 'decidedby'] as $field) {
            $excusal->annotate_ids('user', $field);
        }
        $excusal->annotate_ids('group', 'groupid');
        $dateoverride->annotate_ids('user', 'userid');
        $dateoverride->annotate_ids('user', 'usermodified');
        $dateoverride->annotate_ids('group', 'groupid');
        $moderation->annotate_ids('user', 'usermodified');
        $flag->annotate_ids('user', 'reviewedby');
        $flag->annotate_ids('group', 'groupid');
        $lead->annotate_ids('user', 'userid');
        $lead->annotate_ids('user', 'usermodified');
        $lead->annotate_ids('group', 'groupid');
        $primaryteam->annotate_ids('user', 'userid');
        $primaryteam->annotate_ids('user', 'usermodified');
        $primaryteam->annotate_ids('group', 'groupid');
        $primaryteam->annotate_ids('grouping', 'groupingid');
        $statement->annotate_ids('user', 'userid');
        $result->annotate_ids('user', 'userid');
        $result->annotate_ids('user', 'usermodified');
        $result->annotate_ids('group', 'groupid');
        $teamgrade->annotate_ids('group', 'groupid');
        $teamgrade->annotate_ids('user', 'usermodified');
        foreach (['userid', 'operatorid', 'decidedby'] as $field) {
            $onbehalf->annotate_ids('user', $field);
        }
        // A void (target voidentry, SPEC 21.10) leaves targetref empty: the row of contribution_onbehalf names it.
        foreach (['userid', 'targetref', 'proposedby', 'decidedby'] as $field) {
            $override->annotate_ids('user', $field);
        }
        foreach (['userid', 'respondedby', 'takenby'] as $field) {
            $appeal->annotate_ids('user', $field);
        }
        $appeal->annotate_ids('group', 'groupid');
        $ack->annotate_ids('user', 'userid');
        $nomination->annotate_ids('user', 'rateeid');
        $decision->annotate_ids('user', 'userid');
        $decision->annotate_ids('user', 'undoneby');
        $decision->annotate_ids('group', 'groupid');

        $contribution->annotate_files('mod_contribution', 'intro', null);
        $statement->annotate_files('mod_contribution', \mod_contribution\local\rating\statement::FILEAREA, 'id');
        $excusal->annotate_files('mod_contribution', \mod_contribution\local\participation\excusals::FILEAREA, 'id');
        $appeal->annotate_files('mod_contribution', \mod_contribution\local\appeals\appeals::FILEAREA, 'id');
        $onbehalf->annotate_files('mod_contribution', \mod_contribution\local\onbehalf\entries::FILEAREA_EVIDENCE, 'id');
        $onbehalf->annotate_files('mod_contribution', \mod_contribution\local\onbehalf\entries::FILEAREA_DISPUTE, 'id');

        return $this->prepare_activity_structure($contribution);
    }
}
