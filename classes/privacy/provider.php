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

namespace mod_contribution\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_contribution\local\appeals\appeals;
use mod_contribution\local\appeals\proposal;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\moderation\visibility;
use mod_contribution\local\onbehalf\entries as onbehalf;
use mod_contribution\local\participation\excusals;
use mod_contribution\local\rating\statement;
use mod_contribution\local\review\moderation;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\snapshot;
use stdClass;

/**
 * Privacy provider (decision D10, finding C4): team leads, primary teams, round snapshots and
 * allocations, and the stored previews of rounds that have not opened (D21); since M4 the results and
 * team grades, since M4.1 the record of changes to results (overrides, review, adjudication), since M5 the
 * extensions and excusals, since M6 the integrity flags, the moderation of comments, the proposals of changes
 * and the appeals with their files, and since release 1.0.2 the record of entries made on a student's behalf from the
 * command line with its evidence and the disputes' files (SPEC 21.11); since release 1.0.3 the evidence answers, the
 * nominations and the decisions (SPEC 23.13). Every table that holds user data is written.
 *
 * Exports never say who rates the user: a person learns which people they rate (by the alias
 * shown to them, once aliases exist) and how many people rate them, as on the rating pages.
 *
 * The export mirrors what the person sees (the owner's M6-D6): the comments about them without the rater, a withheld
 * comment as the notice with the teacher's note, a round whose comments are not shown as a line saying so; the texts
 * stay in the raters' own exports. An integrity flag that names a person is exported as the fact that it names them,
 * with its state and dates, never the check, its weight, its numbers, the others it names or the teacher's note:
 * those would tell a student how classmates rated (the review's privacy-backup-1). The administrators' privacy
 * notes say that the full texts and findings are kept and can be released through the site's data-protection process.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string The file area of the appeals (local\appeals\appeals, M6). */
    const APPEAL_FILEAREA = appeals::FILEAREA;

    /** @var string[] Keys of a flag's details that hold one user id (local\integrity\check). */
    const FLAG_USER_KEYS = ['rater', 'person'];

    /** @var string[] Keys of a flag's details that hold a list of user ids. */
    const FLAG_USER_LISTS = ['pair', 'raters', 'people'];

    /** @var string[] Keys of a flag's details that hold values keyed by user id (a rater's reliability). */
    const FLAG_USER_MAPS = ['reliability'];

    /** @var int The most users one deletion query names (three lists of them fit well within 65,535 parameters). */
    const CHUNK = 1000;

    /**
     * Describes the personal data the activity stores.
     *
     * @param collection $collection The collection to add to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('contribution_leads', [
            'groupid' => 'privacy:metadata:contribution_leads:groupid',
            'userid' => 'privacy:metadata:contribution_leads:userid',
            'usermodified' => 'privacy:metadata:contribution_leads:usermodified',
            'timemodified' => 'privacy:metadata:contribution_leads:timemodified',
        ], 'privacy:metadata:contribution_leads');
        $collection->add_database_table('contribution_primaryteam', [
            'userid' => 'privacy:metadata:contribution_primaryteam:userid',
            'groupid' => 'privacy:metadata:contribution_primaryteam:groupid',
            'usermodified' => 'privacy:metadata:contribution_primaryteam:usermodified',
            'timemodified' => 'privacy:metadata:contribution_primaryteam:timemodified',
        ], 'privacy:metadata:contribution_primaryteam');
        $collection->add_database_table('contribution_snapshot', [
            'userid' => 'privacy:metadata:contribution_snapshot:userid',
            'groupid' => 'privacy:metadata:contribution_snapshot:groupid',
            'islead' => 'privacy:metadata:contribution_snapshot:islead',
            'israter' => 'privacy:metadata:contribution_snapshot:israter',
            'isratee' => 'privacy:metadata:contribution_snapshot:isratee',
            'state' => 'privacy:metadata:contribution_snapshot:state',
            'source' => 'privacy:metadata:contribution_snapshot:source',
        ], 'privacy:metadata:contribution_snapshot');
        $collection->add_database_table('contribution_allocation', [
            'raterid' => 'privacy:metadata:contribution_allocation:raterid',
            'rateeid' => 'privacy:metadata:contribution_allocation:rateeid',
            'alias' => 'privacy:metadata:contribution_allocation:alias',
            'teamalias' => 'privacy:metadata:contribution_allocation:teamalias',
        ], 'privacy:metadata:contribution_allocation');
        $collection->add_database_table('contribution_submission', [
            'raterid' => 'privacy:metadata:contribution_submission:raterid',
            'status' => 'privacy:metadata:contribution_submission:status',
            'timefirstview' => 'privacy:metadata:contribution_submission:timefirstview',
            'timesubmitted' => 'privacy:metadata:contribution_submission:timesubmitted',
            'secondsactive' => 'privacy:metadata:contribution_submission:secondsactive',
            'orderchanged' => 'privacy:metadata:contribution_submission:orderchanged',
            'lateminutes' => 'privacy:metadata:contribution_submission:lateminutes',
            'qualityflags' => 'privacy:metadata:contribution_submission:qualityflags',
            'flatreason' => 'privacy:metadata:contribution_submission:flatreason',
        ], 'privacy:metadata:contribution_submission');
        // Release 1.0.3, part B (SPEC 23.3, 23.4): a rater's answers about each person and their nominations are the
        // rater's data about others: exported to the rater, never to the people named.
        $collection->add_database_table('contribution_answer', [
            'submissionid' => 'privacy:metadata:contribution_answer:submissionid',
            'allocationid' => 'privacy:metadata:contribution_answer:allocationid',
            'questionid' => 'privacy:metadata:contribution_answer:questionid',
            'level' => 'privacy:metadata:contribution_answer:level',
        ], 'privacy:metadata:contribution_answer');
        $collection->add_database_table('contribution_nomination', [
            'submissionid' => 'privacy:metadata:contribution_nomination:submissionid',
            'kind' => 'privacy:metadata:contribution_nomination:kind',
            'rateeid' => 'privacy:metadata:contribution_nomination:rateeid',
        ], 'privacy:metadata:contribution_nomination');
        // The decisions on clusters, selections and teams (SPEC 23.8, 23.9): who decided or undid one, and whom it named.
        $collection->add_database_table('contribution_decision', [
            'kind' => 'privacy:metadata:contribution_decision:kind',
            'members' => 'privacy:metadata:contribution_decision:members',
            'note' => 'privacy:metadata:contribution_decision:note',
            'userid' => 'privacy:metadata:contribution_decision:userid',
            'timecreated' => 'privacy:metadata:contribution_decision:timecreated',
            'undoneby' => 'privacy:metadata:contribution_decision:undoneby',
            'timeundone' => 'privacy:metadata:contribution_decision:timeundone',
        ], 'privacy:metadata:contribution_decision');
        $collection->add_database_table('contribution_excusal', [
            'userid' => 'privacy:metadata:contribution_excusal:userid',
            'groupid' => 'privacy:metadata:contribution_excusal:groupid',
            'kind' => 'privacy:metadata:contribution_excusal:kind',
            'newdue' => 'privacy:metadata:contribution_excusal:newdue',
            'newcutoff' => 'privacy:metadata:contribution_excusal:newcutoff',
            'reason' => 'privacy:metadata:contribution_excusal:reason',
            'requestedby' => 'privacy:metadata:contribution_excusal:requestedby',
            'status' => 'privacy:metadata:contribution_excusal:status',
            'decidedby' => 'privacy:metadata:contribution_excusal:decidedby',
            'decisionnote' => 'privacy:metadata:contribution_excusal:decisionnote',
            'timecreated' => 'privacy:metadata:contribution_excusal:timecreated',
            'timedecided' => 'privacy:metadata:contribution_excusal:timedecided',
        ], 'privacy:metadata:contribution_excusal');
        // Overrides of a round's dates and network address (SPEC 22.8): a student's own are theirs.
        $collection->add_database_table('contribution_dateoverride', [
            'userid' => 'privacy:metadata:contribution_dateoverride:userid',
            'groupid' => 'privacy:metadata:contribution_dateoverride:groupid',
            'timeopen' => 'privacy:metadata:contribution_dateoverride:timeopen',
            'timedue' => 'privacy:metadata:contribution_dateoverride:timedue',
            'timecutoff' => 'privacy:metadata:contribution_dateoverride:timecutoff',
            'subnetmode' => 'privacy:metadata:contribution_dateoverride:subnetmode',
            'subnet' => 'privacy:metadata:contribution_dateoverride:subnet',
            'reason' => 'privacy:metadata:contribution_dateoverride:reason',
            'usermodified' => 'privacy:metadata:contribution_dateoverride:usermodified',
            'timemodified' => 'privacy:metadata:contribution_dateoverride:timemodified',
        ], 'privacy:metadata:contribution_dateoverride');
        $collection->add_database_table('contribution_rating', [
            'submissionid' => 'privacy:metadata:contribution_rating:submissionid',
            'allocationid' => 'privacy:metadata:contribution_rating:allocationid',
            'value' => 'privacy:metadata:contribution_rating:value',
            'notobserved' => 'privacy:metadata:contribution_rating:notobserved',
            'justification' => 'privacy:metadata:contribution_rating:justification',
            'feedback' => 'privacy:metadata:contribution_rating:feedback',
            'proposal' => 'privacy:metadata:contribution_rating:proposal',
            'proposalreason' => 'privacy:metadata:contribution_rating:proposalreason',
            'showntext' => 'privacy:metadata:contribution_rating:showntext',
        ], 'privacy:metadata:contribution_rating');
        $collection->add_database_table('contribution_statement', [
            'userid' => 'privacy:metadata:contribution_statement:userid',
            'text' => 'privacy:metadata:contribution_statement:text',
            'timemodified' => 'privacy:metadata:contribution_statement:timemodified',
        ], 'privacy:metadata:contribution_statement');
        $collection->add_database_table('contribution_preview', [
            'raterid' => 'privacy:metadata:contribution_preview:raterid',
            'ratergroupid' => 'privacy:metadata:contribution_preview:ratergroupid',
            'rateeid' => 'privacy:metadata:contribution_preview:rateeid',
            'rateegroupid' => 'privacy:metadata:contribution_preview:rateegroupid',
            'timecreated' => 'privacy:metadata:contribution_preview:timecreated',
        ], 'privacy:metadata:contribution_preview');
        $collection->add_database_table('contribution_preview_team', [
            'checks' => 'privacy:metadata:contribution_preview_team:checks',
            'timecreated' => 'privacy:metadata:contribution_preview_team:timecreated',
        ], 'privacy:metadata:contribution_preview_team');
        $collection->add_database_table('contribution_result', [
            'userid' => 'privacy:metadata:contribution_result:userid',
            'groupid' => 'privacy:metadata:contribution_result:groupid',
            'nraters' => 'privacy:metadata:contribution_result:nraters',
            'rawscore' => 'privacy:metadata:contribution_result:rawscore',
            'normscore' => 'privacy:metadata:contribution_result:normscore',
            'factor' => 'privacy:metadata:contribution_result:factor',
            'teamgrade' => 'privacy:metadata:contribution_result:teamgrade',
            'rawgrade' => 'privacy:metadata:contribution_result:rawgrade',
            'grade' => 'privacy:metadata:contribution_result:grade',
            'breakdown' => 'privacy:metadata:contribution_result:breakdown',
            'flags' => 'privacy:metadata:contribution_result:flags',
            'state' => 'privacy:metadata:contribution_result:state',
            'timecalculated' => 'privacy:metadata:contribution_result:timecalculated',
            'timereleased' => 'privacy:metadata:contribution_result:timereleased',
            'usermodified' => 'privacy:metadata:contribution_result:usermodified',
        ], 'privacy:metadata:contribution_result');
        $collection->add_database_table('contribution_teamgrade', [
            'groupid' => 'privacy:metadata:contribution_teamgrade:groupid',
            'grade' => 'privacy:metadata:contribution_teamgrade:grade',
            'usermodified' => 'privacy:metadata:contribution_teamgrade:usermodified',
            'timemodified' => 'privacy:metadata:contribution_teamgrade:timemodified',
        ], 'privacy:metadata:contribution_teamgrade');
        $collection->add_database_table('contribution_override', [
            'userid' => 'privacy:metadata:contribution_override:userid',
            'target' => 'privacy:metadata:contribution_override:target',
            'targetref' => 'privacy:metadata:contribution_override:targetref',
            'oldvalue' => 'privacy:metadata:contribution_override:oldvalue',
            'newvalue' => 'privacy:metadata:contribution_override:newvalue',
            'reason' => 'privacy:metadata:contribution_override:reason',
            'proposedby' => 'privacy:metadata:contribution_override:proposedby',
            'decidedby' => 'privacy:metadata:contribution_override:decidedby',
            'decisionnote' => 'privacy:metadata:contribution_override:decisionnote',
            'status' => 'privacy:metadata:contribution_override:status',
            'timecreated' => 'privacy:metadata:contribution_override:timecreated',
            'timedecided' => 'privacy:metadata:contribution_override:timedecided',
        ], 'privacy:metadata:contribution_override');
        // M6: the integrity flags, the moderation of comments and the appeals.
        $collection->add_database_table('contribution_flag', [
            'checktype' => 'privacy:metadata:contribution_flag:checktype',
            'severity' => 'privacy:metadata:contribution_flag:severity',
            'subjects' => 'privacy:metadata:contribution_flag:subjects',
            'groupid' => 'privacy:metadata:contribution_flag:groupid',
            'details' => 'privacy:metadata:contribution_flag:details',
            'status' => 'privacy:metadata:contribution_flag:status',
            'note' => 'privacy:metadata:contribution_flag:note',
            'reviewedby' => 'privacy:metadata:contribution_flag:reviewedby',
            'timecreated' => 'privacy:metadata:contribution_flag:timecreated',
            'timereviewed' => 'privacy:metadata:contribution_flag:timereviewed',
            'actions' => 'privacy:metadata:contribution_flag:actions',
        ], 'privacy:metadata:contribution_flag');
        $collection->add_database_table('contribution_moderation', [
            'ratingid' => 'privacy:metadata:contribution_moderation:ratingid',
            'action' => 'privacy:metadata:contribution_moderation:action',
            'note' => 'privacy:metadata:contribution_moderation:note',
            'usermodified' => 'privacy:metadata:contribution_moderation:usermodified',
            'timecreated' => 'privacy:metadata:contribution_moderation:timecreated',
        ], 'privacy:metadata:contribution_moderation');
        $collection->add_database_table('contribution_appeal', [
            'userid' => 'privacy:metadata:contribution_appeal:userid',
            'text' => 'privacy:metadata:contribution_appeal:text',
            'status' => 'privacy:metadata:contribution_appeal:status',
            'response' => 'privacy:metadata:contribution_appeal:response',
            'respondedby' => 'privacy:metadata:contribution_appeal:respondedby',
            'timecreated' => 'privacy:metadata:contribution_appeal:timecreated',
            'timeresolved' => 'privacy:metadata:contribution_appeal:timeresolved',
            'groupid' => 'privacy:metadata:contribution_appeal:groupid',
            'overrideid' => 'privacy:metadata:contribution_appeal:overrideid',
            'timemodified' => 'privacy:metadata:contribution_appeal:timemodified',
            'takenby' => 'privacy:metadata:contribution_appeal:takenby',
            'timetaken' => 'privacy:metadata:contribution_appeal:timetaken',
        ], 'privacy:metadata:contribution_appeal');
        $collection->add_database_table('contribution_tag', [
            'usermodified' => 'privacy:metadata:contribution_tag:usermodified',
            'timemodified' => 'privacy:metadata:contribution_tag:timemodified',
        ], 'privacy:metadata:contribution_tag');
        // M7: the acknowledgements of results with their action plans, and who saved a template.
        $collection->add_database_table('contribution_ack', [
            'userid' => 'privacy:metadata:contribution_ack:userid',
            'timeack' => 'privacy:metadata:contribution_ack:timeack',
            'actionplan' => 'privacy:metadata:contribution_ack:actionplan',
        ], 'privacy:metadata:contribution_ack');
        $collection->add_database_table('contribution_template', [
            'createdby' => 'privacy:metadata:contribution_template:createdby',
            'name' => 'privacy:metadata:contribution_template:name',
            'timecreated' => 'privacy:metadata:contribution_template:timecreated',
        ], 'privacy:metadata:contribution_template');
        // Entries made on a student's behalf from the command line (SPEC 21.6, 21.11).
        $collection->add_database_table('contribution_onbehalf', [
            'userid' => 'privacy:metadata:contribution_onbehalf:userid',
            'operatorid' => 'privacy:metadata:contribution_onbehalf:operatorid',
            'sysuser' => 'privacy:metadata:contribution_onbehalf:sysuser',
            'host' => 'privacy:metadata:contribution_onbehalf:host',
            'reason' => 'privacy:metadata:contribution_onbehalf:reason',
            'timecreated' => 'privacy:metadata:contribution_onbehalf:timecreated',
            'disputestate' => 'privacy:metadata:contribution_onbehalf:disputestate',
            'disputetext' => 'privacy:metadata:contribution_onbehalf:disputetext',
            'timedisputed' => 'privacy:metadata:contribution_onbehalf:timedisputed',
            'decidedby' => 'privacy:metadata:contribution_onbehalf:decidedby',
            'decisionreason' => 'privacy:metadata:contribution_onbehalf:decisionreason',
            'timedecided' => 'privacy:metadata:contribution_onbehalf:timedecided',
        ], 'privacy:metadata:contribution_onbehalf');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        return $collection;
    }

    /**
     * The SQL that finds the activity contexts holding data about a user, with its parameters.
     *
     * @param int $userid The user.
     * @return array [sql, params]
     */
    protected static function contexts_sql(int $userid): array {
        global $DB;
        [$subjects, $subjectparams] = self::subjects_sql($userid, 'f.subjects');
        // The members a decision names (SPEC 23.8): a JSON list of user ids, as a flag's subjects.
        [$members, $memberparams] = self::subjects_sql($userid, 'dc.members', 'member');
        // A teacher's actions on a flag (its history, M6 finish): each entry is {"action":...,"userid":N,"time":...}.
        $actions = $DB->sql_like('f.actions', ':u28');
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :level
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'contribution'
                  JOIN {contribution} c ON c.id = cm.instance
                 WHERE EXISTS (SELECT 1 FROM {contribution_leads} l
                                WHERE l.contributionid = c.id AND (l.userid = :u1 OR l.usermodified = :u7))
                    OR EXISTS (SELECT 1 FROM {contribution_primaryteam} p
                                WHERE p.contributionid = c.id AND (p.userid = :u2 OR p.usermodified = :u3))
                    OR EXISTS (SELECT 1 FROM {contribution_snapshot} s JOIN {contribution_round} r ON r.id = s.roundid
                                WHERE r.contributionid = c.id AND s.userid = :u4)
                    OR EXISTS (SELECT 1 FROM {contribution_allocation} a JOIN {contribution_round} r ON r.id = a.roundid
                                WHERE r.contributionid = c.id AND (a.raterid = :u5 OR a.rateeid = :u6))
                    OR EXISTS (SELECT 1 FROM {contribution_submission} s JOIN {contribution_round} r ON r.id = s.roundid
                                WHERE r.contributionid = c.id AND s.raterid = :u8)
                    OR EXISTS (SELECT 1 FROM {contribution_statement} st WHERE st.contributionid = c.id AND st.userid = :u9)
                    OR EXISTS (SELECT 1 FROM {contribution_preview} pv JOIN {contribution_round} r ON r.id = pv.roundid
                                WHERE r.contributionid = c.id AND (pv.raterid = :u10 OR pv.rateeid = :u11))
                    OR EXISTS (SELECT 1 FROM {contribution_result} res
                                WHERE res.contributionid = c.id AND (res.userid = :u12 OR res.usermodified = :u13))
                    OR EXISTS (SELECT 1 FROM {contribution_teamgrade} tg
                                WHERE tg.contributionid = c.id AND tg.usermodified = :u14)
                    OR EXISTS (SELECT 1 FROM {contribution_override} o
                                WHERE o.contributionid = c.id AND (o.userid = :u15 OR o.proposedby = :u16
                                      OR o.decidedby = :u17 OR o.targetref = :u18))
                    OR EXISTS (SELECT 1 FROM {contribution_tag} tag WHERE tag.contributionid = c.id AND tag.usermodified = :u19)
                    OR EXISTS (SELECT 1 FROM {contribution_excusal} e JOIN {contribution_round} r ON r.id = e.roundid
                                WHERE r.contributionid = c.id AND (e.userid = :u20 OR e.requestedby = :u21
                                      OR e.decidedby = :u22))
                    OR EXISTS (SELECT 1 FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid
                                WHERE r.contributionid = c.id AND (f.reviewedby = :u23 OR $subjects OR $actions))
                    OR EXISTS (SELECT 1 FROM {contribution_moderation} md
                                WHERE md.contributionid = c.id AND md.usermodified = :u24)
                    OR EXISTS (SELECT 1 FROM {contribution_appeal} ap
                                WHERE ap.contributionid = c.id AND (ap.userid = :u25 OR ap.respondedby = :u26
                                      OR ap.takenby = :u27))
                    OR EXISTS (SELECT 1 FROM {contribution_ack} ak WHERE ak.contributionid = c.id AND ak.userid = :u29)
                    OR EXISTS (SELECT 1 FROM {contribution_onbehalf} ob
                                WHERE ob.contributionid = c.id AND (ob.userid = :u30 OR ob.operatorid = :u31
                                      OR ob.decidedby = :u32))
                    OR EXISTS (SELECT 1 FROM {contribution_dateoverride} dov JOIN {contribution_round} r ON r.id = dov.roundid
                                WHERE r.contributionid = c.id AND (dov.userid = :u33 OR dov.usermodified = :u34))
                    OR EXISTS (SELECT 1 FROM {contribution_nomination} nm
                                 JOIN {contribution_submission} ns ON ns.id = nm.submissionid
                                 JOIN {contribution_round} r ON r.id = ns.roundid
                                WHERE r.contributionid = c.id AND nm.rateeid = :u35)
                    OR EXISTS (SELECT 1 FROM {contribution_decision} dc
                                WHERE dc.contributionid = c.id AND (dc.userid = :u36 OR dc.undoneby = :u37 OR $members))";
        $params = ['level' => CONTEXT_MODULE, 'u29' => $userid, 'u30' => $userid, 'u31' => $userid, 'u32' => $userid,
            'u33' => $userid, 'u34' => $userid, 'u35' => $userid, 'u36' => $userid, 'u37' => $userid] + $subjectparams
            + $memberparams;
        foreach (range(1, 27) as $n) {
            $params['u' . $n] = $userid;
        }
        $params['u28'] = '%"userid":' . $userid . ',%';
        return [$sql, $params];
    }

    /**
     * The SQL that finds the flags naming a user among their subjects (a JSON list of user ids, M6).
     *
     * @param int $userid The user.
     * @param string $column The column, as f.subjects.
     * @param string $prefix The parameters' prefix.
     * @return array [sql, params]
     */
    protected static function subjects_sql(int $userid, string $column, string $prefix = 'subject'): array {
        global $DB;
        $patterns = ['[' . $userid . ']', '[' . $userid . ',%', '%,' . $userid . ',%', '%,' . $userid . ']'];
        $sql = [];
        $params = [];
        foreach ($patterns as $i => $pattern) {
            $sql[] = $DB->sql_like($column, ':' . $prefix . $i);
            $params[$prefix . $i] = $pattern;
        }
        return ['(' . implode(' OR ', $sql) . ')', $params];
    }

    /**
     * The contexts holding data about a user.
     *
     * @param int $userid The user.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        [$sql, $params] = self::contexts_sql($userid);
        $contextlist->add_from_sql($sql, $params);
        // The templates the user saved or imported (M7): a course's context or the system context.
        $contextlist->add_from_sql(
            'SELECT contextid FROM {contribution_template} WHERE createdby = :userid',
            ['userid' => $userid]
        );
        return $contextlist;
    }

    /**
     * Whether a context holds templates (a course's or the system's, M7).
     *
     * @param \context $context The context.
     * @return bool
     */
    protected static function template_context(\context $context): bool {
        return $context instanceof \context_course || $context instanceof \context_system;
    }

    /**
     * The users with data in a context.
     *
     * @param userlist $userlist The list to fill.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if (self::template_context($context)) {
            $userlist->add_from_sql(
                'createdby',
                'SELECT createdby FROM {contribution_template} WHERE contextid = :ctx AND createdby > 0',
                ['ctx' => $context->id]
            );
            return;
        }
        if (!$context instanceof \context_module || !($contributionid = self::instance_of($context))) {
            return;
        }
        $params = ['c' => $contributionid];
        $userlist->add_from_sql('userid', 'SELECT userid FROM {contribution_ack} WHERE contributionid = :c', $params);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {contribution_leads} WHERE contributionid = :c', $params);
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_leads} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        $userlist->add_from_sql('userid', 'SELECT userid FROM {contribution_primaryteam} WHERE contributionid = :c', $params);
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_primaryteam} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        $rounds = 'SELECT id FROM {contribution_round} WHERE contributionid = :c';
        $userlist->add_from_sql('userid', "SELECT userid FROM {contribution_snapshot} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('raterid', "SELECT raterid FROM {contribution_allocation} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('rateeid', "SELECT rateeid FROM {contribution_allocation} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('raterid', "SELECT raterid FROM {contribution_submission} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {contribution_statement} WHERE contributionid = :c', $params);
        $userlist->add_from_sql('raterid', "SELECT raterid FROM {contribution_preview} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('rateeid', "SELECT rateeid FROM {contribution_preview} WHERE roundid IN ($rounds)", $params);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {contribution_result} WHERE contributionid = :c', $params);
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_result} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_teamgrade} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        foreach (['userid', 'proposedby', 'decidedby', 'targetref'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_override} WHERE contributionid = :c AND $field > 0",
                $params
            );
        }
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_tag} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        foreach (['userid', 'requestedby', 'decidedby'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_excusal} WHERE roundid IN ($rounds) AND $field > 0",
                $params
            );
        }
        // Overrides of a round's dates (SPEC 22.8): the student of a student override, and who saved one.
        foreach (['userid', 'usermodified'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_dateoverride} WHERE roundid IN ($rounds) AND $field > 0",
                $params
            );
        }
        // M6: the people a flag names and who reviewed it; who moderated; appeals and who answered them.
        global $DB;
        $named = [];
        // Read row by row: an activity at the scale of SPEC 18.6 may hold thousands of flags.
        $flags = $DB->get_recordset_select(
            'contribution_flag',
            "roundid IN ($rounds)",
            $params,
            '',
            'id, subjects, reviewedby, actions'
        );
        foreach ($flags as $flag) {
            foreach (json_decode((string)$flag->subjects, true) ?: [] as $subject) {
                $named[(int)$subject] = (int)$subject;
            }
            if ((int)$flag->reviewedby) {
                $named[(int)$flag->reviewedby] = (int)$flag->reviewedby;
            }
            // The teachers who acted on it, and the rater and people an action named (M6 finish).
            foreach (json_decode((string)($flag->actions ?? ''), true) ?: [] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                foreach (['userid', 'rater'] as $key) {
                    if (!empty($entry[$key]) && is_scalar($entry[$key])) {
                        $named[(int)$entry[$key]] = (int)$entry[$key];
                    }
                }
                foreach (is_array($entry['people'] ?? null) ? $entry['people'] : [] as $person) {
                    $named[(int)$person] = (int)$person;
                }
            }
        }
        $flags->close();
        unset($named[0]);
        $userlist->add_users(array_values($named));
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {contribution_moderation} WHERE contributionid = :c AND usermodified > 0',
            $params
        );
        foreach (['userid', 'respondedby', 'takenby'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_appeal} WHERE contributionid = :c AND $field > 0",
                $params
            );
        }
        // Entries made on a student's behalf: the students, the operators and the teachers who decided (SPEC 21.11).
        foreach (['userid', 'operatorid', 'decidedby'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_onbehalf} WHERE contributionid = :c AND $field > 0",
                $params
            );
        }
        // Release 1.0.3, part B: the people nominated (the raters are there with their submissions), and the teachers
        // who decided or undid a decision and the members it named (SPEC 23.4, 23.8).
        $userlist->add_from_sql(
            'rateeid',
            "SELECT nm.rateeid FROM {contribution_nomination} nm
               JOIN {contribution_submission} ns ON ns.id = nm.submissionid
              WHERE ns.roundid IN ($rounds) AND nm.rateeid > 0",
            $params
        );
        foreach (['userid', 'undoneby'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {contribution_decision} WHERE contributionid = :c AND $field > 0",
                $params
            );
        }
        $members = [];
        foreach ($DB->get_fieldset_select('contribution_decision', 'members', 'contributionid = :c', $params) as $list) {
            foreach (json_decode((string)$list, true) ?: [] as $member) {
                $members[(int)$member] = (int)$member;
            }
        }
        unset($members[0]);
        $userlist->add_users(array_values($members));
    }

    /**
     * Exports a user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist The contexts.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (self::template_context($context)) {
                self::export_templates($context, $userid);
                continue;
            }
            if (!$context instanceof \context_module || !($contributionid = self::instance_of($context))) {
                continue;
            }
            $teams = [];
            $groupname = function (int $groupid) use (&$teams): string {
                if (!array_key_exists($groupid, $teams)) {
                    $group = groups_get_group($groupid, 'id, name');
                    $teams[$groupid] = $group ? format_string($group->name) : (string)$groupid;
                }
                return $teams[$groupid];
            };
            $data = [];
            $leads = $DB->get_records_select(
                'contribution_leads',
                'contributionid = :c AND (userid = :u OR usermodified = :m)',
                ['c' => $contributionid, 'u' => $userid, 'm' => $userid]
            );
            foreach ($leads as $row) {
                $data['leads'][] = [
                    'team' => $groupname((int)$row->groupid),
                    'yours' => transform::yesno((int)$row->userid === $userid),
                    'setbyyou' => transform::yesno((int)$row->usermodified === $userid),
                    'timemodified' => $row->timemodified ? transform::datetime($row->timemodified) : '-',
                ];
            }
            $primary = $DB->get_records_select(
                'contribution_primaryteam',
                'contributionid = :c AND (userid = :u OR usermodified = :m)',
                ['c' => $contributionid, 'u' => $userid, 'm' => $userid]
            );
            foreach ($primary as $row) {
                $data['primaryteams'][] = [
                    'team' => $groupname((int)$row->groupid),
                    'yours' => transform::yesno((int)$row->userid === $userid),
                    'chosenbyyou' => transform::yesno((int)$row->usermodified === $userid),
                    'timemodified' => transform::datetime($row->timemodified),
                ];
            }
            foreach ($DB->get_records('contribution_round', ['contributionid' => $contributionid], 'sortorder, id') as $round) {
                $entry = [];
                foreach ($DB->get_records('contribution_snapshot', ['roundid' => $round->id, 'userid' => $userid]) as $row) {
                    $entry['snapshot'][] = [
                        'team' => $groupname((int)$row->groupid),
                        'lead' => transform::yesno($row->islead),
                        'rater' => transform::yesno($row->israter),
                        'rated' => transform::yesno($row->isratee),
                        'state' => get_string('privacy:state_' . $row->state, 'mod_contribution'),
                        'movedbyteacher' => transform::yesno($row->source === snapshot::SOURCE_MANUAL),
                    ];
                }
                $rated = $DB->get_records(
                    'contribution_allocation',
                    ['roundid' => $round->id, 'raterid' => $userid],
                    'displayorder, id',
                    'id, alias, teamalias, optional'
                );
                foreach ($rated as $row) {
                    $entry['yourate'][] = [
                        'alias' => (string)$row->alias,
                        'teamalias' => (string)$row->teamalias,
                        'optional' => transform::yesno($row->optional),
                    ];
                }
                $count = $DB->count_records('contribution_allocation', ['roundid' => $round->id, 'rateeid' => $userid]);
                if ($count) {
                    $entry['ratedby'] = $count;
                }
                $entry += self::export_ratings($round, $userid, $rated);
                // The preview of a round that has not opened: how many people the user would rate and be
                // rated by, never who (as for the frozen pairs above).
                $wouldrate = $DB->count_records('contribution_preview', ['roundid' => $round->id, 'raterid' => $userid]);
                $wouldberated = $DB->count_records('contribution_preview', ['roundid' => $round->id, 'rateeid' => $userid]);
                if ($wouldrate || $wouldberated) {
                    $entry['preview'] = ['wouldrate' => $wouldrate, 'wouldberatedby' => $wouldberated];
                }
                $entry += self::export_excusals($round, $userid);
                $entry += self::export_overrides($round, $userid);
                if ($entry) {
                    $data['rounds'][] = ['round' => format_string($round->name, true, ['context' => $context])] + $entry;
                }
            }
            $statement = $DB->get_record('contribution_statement', ['contributionid' => $contributionid, 'roundid' => 0,
                'userid' => $userid]);
            $path = [get_string('privacy:path', 'mod_contribution')];
            $writer = writer::with_context($context);
            if ($statement) {
                $text = $writer->rewrite_pluginfile_urls(
                    $path,
                    'mod_contribution',
                    statement::FILEAREA,
                    (int)$statement->id,
                    (string)$statement->text
                );
                $data['statement'] = ['text' => $text, 'timemodified' => transform::datetime($statement->timemodified)];
            }
            $data += self::export_results($contributionid, $userid, $context, $groupname);
            $data += self::export_review($contributionid, $userid, $context);
            // The acknowledgement of their results, with their action plan (Section 12.4 item 5, M7).
            $ack = $DB->get_record('contribution_ack', ['contributionid' => $contributionid, 'roundid' => 0, 'userid' => $userid]);
            if ($ack) {
                $data['acknowledgement'] = ['timeack' => transform::datetime($ack->timeack),
                    'actionplan' => (string)$ack->actionplan];
            }
            // Entries made on their behalf from the command line, and how many they made or decided for others (21.11).
            $data += self::export_onbehalf($contributionid, $userid, $context);
            // The decisions that named them, and how many they made or undid (SPEC 23.8, 23.9).
            $data += self::export_decisions($contributionid, $userid);
            if ($data) {
                $contextdata = helper::get_context_data($context, $contextlist->get_user());
                helper::export_context_files($context, $contextlist->get_user());
                $writer->export_data([], $contextdata)->export_data($path, (object)$data);
                if ($statement) {
                    $writer->export_area_files($path, 'mod_contribution', statement::FILEAREA, (int)$statement->id);
                }
                // The files of the user's own requests for an extension or excusal (M5), and of their appeals (M6).
                foreach (self::own_excusal_ids($contributionid, $userid) as $excusalid) {
                    $writer->export_area_files($path, 'mod_contribution', excusals::FILEAREA, $excusalid);
                }
                $where = 'contributionid = ? AND userid = ?';
                $appeals = $DB->get_fieldset_select('contribution_appeal', 'id', $where, [$contributionid, $userid]);
                foreach ($appeals as $appealid) {
                    $writer->export_area_files($path, 'mod_contribution', self::APPEAL_FILEAREA, (int)$appealid);
                }
                // The evidence of the entries made on their behalf, and the files of their disputes (SPEC 21.11).
                $own = $DB->get_fieldset_select('contribution_onbehalf', 'id', $where, [$contributionid, $userid]);
                foreach ($own as $rowid) {
                    $writer->export_area_files($path, 'mod_contribution', onbehalf::FILEAREA_EVIDENCE, (int)$rowid);
                    $writer->export_area_files($path, 'mod_contribution', onbehalf::FILEAREA_DISPUTE, (int)$rowid);
                }
            }
        }
    }

    /**
     * The decisions on clusters, selections and teams that named a user (SPEC 23.8, 23.9): the kind, when, the teacher's
     * note and whether it was undone, never who decided or whom else it named; and how many decisions they made or undid
     * as a teacher.
     *
     * @param int $contributionid The activity.
     * @param int $userid The user.
     * @return array Entries: decisionsaboutyou (a list), decisionsmade (a count); only those that hold something.
     */
    protected static function export_decisions(int $contributionid, int $userid): array {
        global $DB;
        $out = [];
        [$members, $params] = self::subjects_sql($userid, 'members', 'member');
        $params['c'] = $contributionid;
        $rows = $DB->get_records_select('contribution_decision', "contributionid = :c AND $members", $params, 'timecreated, id');
        foreach ($rows as $row) {
            $out['decisionsaboutyou'][] = [
                'kind' => get_string('decision_kind_' . $row->kind, 'mod_contribution'),
                'timecreated' => transform::datetime($row->timecreated),
                'note' => (string)$row->note,
                'undone' => transform::yesno($row->status !== 'applied'),
            ];
        }
        $made = $DB->count_records_select(
            'contribution_decision',
            'contributionid = :c AND (userid = :u OR undoneby = :v)',
            ['c' => $contributionid, 'u' => $userid, 'v' => $userid]
        );
        if ($made) {
            $out['decisionsmade'] = $made;
        }
        return $out;
    }

    /**
     * A user's entries made on their behalf from the command line (SPEC 21.11), as the student reads them: what, when,
     * by whom (the operator's name as the site shows it to students), why, whether it changed since, the dispute and
     * the decision; and how many entries they made as an operator or decided for others (never whose).
     *
     * @param int $contributionid The activity.
     * @param int $userid The user.
     * @param \context_module $context The activity's context.
     * @return array Entries: onbehalf (a list), onbehalfentered, onbehalfdecided (counts); only those that hold something.
     */
    protected static function export_onbehalf(int $contributionid, int $userid, \context_module $context): array {
        global $DB;
        $out = [];
        $rows = $DB->get_records('contribution_onbehalf', ['contributionid' => $contributionid, 'userid' => $userid], 'id');
        foreach ($rows as $row) {
            $out['onbehalf'][] = [
                'what' => onbehalf::what_text($row, $context),
                'mark' => onbehalf::mark_text($row, true),
                'timecreated' => transform::datetime($row->timecreated),
                'reason' => (string)$row->reason,
                'changedsince' => transform::yesno(onbehalf::changed($row)),
                'state' => onbehalf::state_text($row),
                'dispute' => (string)($row->disputetext ?? ''),
                'timedisputed' => (int)$row->timedisputed ? transform::datetime($row->timedisputed) : '-',
                'decision' => (string)($row->decisionreason ?? ''),
                'timedecided' => (int)$row->timedecided ? transform::datetime($row->timedecided) : '-',
            ];
        }
        $entered = $DB->count_records_select(
            'contribution_onbehalf',
            'contributionid = :c AND userid <> :u AND operatorid = :o',
            ['c' => $contributionid, 'u' => $userid, 'o' => $userid]
        );
        if ($entered) {
            $out['onbehalfentered'] = $entered;
        }
        $decided = $DB->count_records_select(
            'contribution_onbehalf',
            'contributionid = :c AND userid <> :u AND decidedby = :d',
            ['c' => $contributionid, 'u' => $userid, 'd' => $userid]
        );
        if ($decided) {
            $out['onbehalfdecided'] = $decided;
        }
        return $out;
    }

    /**
     * The templates a user saved or imported in a course's or the system's context (M7): name, description and when.
     *
     * @param \context $context The context.
     * @param int $userid The user.
     * @return void
     */
    protected static function export_templates(\context $context, int $userid): void {
        global $DB;
        $rows = $DB->get_records('contribution_template', ['contextid' => $context->id, 'createdby' => $userid], 'id');
        if (!$rows) {
            return;
        }
        $data = ['templates' => array_values(array_map(fn($row) => ['name' => (string)$row->name,
            'description' => (string)$row->description, 'timecreated' => transform::datetime($row->timecreated)], $rows))];
        writer::with_context($context)->export_data([get_string('privacy:path_templates', 'mod_contribution')], (object)$data);
    }

    /**
     * A user's extensions and excusals in a round (Section 9.8, M5): those that name them, with the reason and the
     * teacher's note; and how many they decided for others (never whom).
     *
     * @param stdClass $round The round.
     * @param int $userid The user.
     * @return array Entries: excusals, excusalsdecided.
     */
    protected static function export_excusals(stdClass $round, int $userid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('contribution_excusal', ['roundid' => $round->id, 'userid' => $userid], 'id') as $row) {
            $out['excusals'][] = [
                'kind' => get_string('excusal_kind_' . $row->kind, 'mod_contribution'),
                'status' => get_string('excusal_status_' . $row->status, 'mod_contribution'),
                'newdue' => $row->newdue ? transform::datetime($row->newdue) : '-',
                'newcutoff' => $row->newcutoff ? transform::datetime($row->newcutoff) : '-',
                'reason' => (string)$row->reason,
                'askedbyyou' => transform::yesno((int)$row->requestedby === $userid),
                'note' => (string)($row->decisionnote ?? ''),
                'timecreated' => transform::datetime($row->timecreated),
                'timedecided' => $row->timedecided ? transform::datetime($row->timedecided) : '-',
            ];
        }
        $decided = $DB->count_records_select(
            'contribution_excusal',
            'roundid = :roundid AND (userid IS NULL OR userid <> :userid) AND (decidedby = :d OR requestedby = :r)',
            ['roundid' => $round->id, 'userid' => $userid, 'd' => $userid, 'r' => $userid]
        );
        if ($decided) {
            $out['excusalsdecided'] = $decided;
        }
        return $out;
    }

    /**
     * A user's own override of a round's dates and network address (SPEC 22.8): the dates ("as the round" when it
     * follows the round), the network address and the note; and how many overrides of others they saved last (never
     * whose). A team's override is not one person's data.
     *
     * @param stdClass $round The round.
     * @param int $userid The user.
     * @return array Entries: override, overridessaved.
     */
    protected static function export_overrides(stdClass $round, int $userid): array {
        global $DB;
        $out = [];
        $asround = get_string('override_asround', 'mod_contribution');
        $row = $DB->get_record('contribution_dateoverride', ['roundid' => $round->id, 'userid' => $userid, 'groupid' => 0]);
        if ($row) {
            $out['override'] = [
                'timeopen' => $row->timeopen ? transform::datetime($row->timeopen) : $asround,
                'timedue' => $row->timedue ? transform::datetime($row->timedue) : $asround,
                'timecutoff' => $row->timecutoff ? transform::datetime($row->timecutoff) : $asround,
                'network' => get_string('override_subnet_' . $row->subnetmode, 'mod_contribution')
                    . ($row->subnetmode === 'own' ? ': ' . (string)$row->subnet : ''),
                'reason' => (string)($row->reason ?? ''),
                'timemodified' => transform::datetime($row->timemodified),
            ];
        }
        $saved = $DB->count_records_select(
            'contribution_dateoverride',
            'roundid = :roundid AND userid <> :userid AND usermodified = :m',
            ['roundid' => $round->id, 'userid' => $userid, 'm' => $userid]
        );
        if ($saved) {
            $out['overridessaved'] = $saved;
        }
        return $out;
    }

    /**
     * The ids of the excusals that name a user in an activity (their files are the user's).
     *
     * @param int $contributionid The activity.
     * @param int $userid The user.
     * @return int[]
     */
    protected static function own_excusal_ids(int $contributionid, int $userid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT e.id FROM {contribution_excusal} e JOIN {contribution_round} r ON r.id = e.roundid
              WHERE r.contributionid = :c AND e.userid = :u',
            ['c' => $contributionid, 'u' => $userid]
        ));
    }

    /**
     * A user's part of a round's ratings: their submission, the ratings they gave (by the alias of the
     * person rated, never the name) and the comments others wrote about them, without who wrote them and
     * in no particular order (Section 18.1).
     *
     * @param stdClass $round The round.
     * @param int $userid The user.
     * @param stdClass[] $rated The pairs the user rates (id, alias, teamalias).
     * @return array Entries: submission, yourratings, commentsreceived.
     */
    protected static function export_ratings(stdClass $round, int $userid, array $rated): array {
        global $DB;
        $out = [];
        $submission = $DB->get_record('contribution_submission', ['roundid' => $round->id, 'raterid' => $userid]);
        if ($submission) {
            $out['submission'] = [
                'status' => get_string('submission_' . $submission->status, 'mod_contribution'),
                'timefirstview' => $submission->timefirstview ? transform::datetime($submission->timefirstview) : '-',
                'timesubmitted' => $submission->timesubmitted ? transform::datetime($submission->timesubmitted) : '-',
                'lateminutes' => (int)$submission->lateminutes,
                'secondsactive' => (int)$submission->secondsactive,
                'orderchanged' => transform::yesno($submission->orderchanged),
                // The quality check's reasons (Section 9.7, M5).
                'qualitycheck' => implode('; ', \mod_contribution\local\participation\quality::reasons(
                    \mod_contribution\local\participation\quality::decode($submission->qualityflags ?? null)
                )),
            ];
            $criteria = $DB->get_records_menu('contribution_criteria', ['roundid' => $round->id], '', 'id, name');
            $ratings = $DB->get_records('contribution_rating', ['submissionid' => $submission->id], 'allocationid, criterionid');
            foreach ($ratings as $rating) {
                $pair = $rated[$rating->allocationid] ?? null;
                $out['yourratings'][] = [
                    'alias' => $pair ? (string)$pair->alias : '',
                    'teamalias' => $pair ? (string)$pair->teamalias : '',
                    'criterion' => (int)$rating->criterionid ? format_string($criteria[$rating->criterionid] ?? '') : '',
                    'value' => $rating->value === null ? '-' : format_float((float)$rating->value, -1),
                    'notobserved' => transform::yesno($rating->notobserved),
                    'justification' => (string)$rating->justification,
                    'feedback' => json_decode((string)$rating->feedback, true) ?: [],
                    // The points the answers proposed, and why the rater gave others (SPEC 23.3).
                    'proposal' => $rating->proposal === null ? '-' : (int)$rating->proposal,
                    'proposalreason' => (string)($rating->proposalreason ?? ''),
                    // The texts the person rated was shown at the round's last release, when kept (SPEC 23.1).
                    'showntext' => json_decode((string)($rating->showntext ?? ''), true) ?: [],
                ];
            }
            // Why they split their points equally (SPEC 23.6), their answers about each person (by alias) and their
            // nominations (by alias; SPEC 23.3, 23.4).
            $flat = json_decode((string)($submission->flatreason ?? ''), true) ?: [];
            if ($flat) {
                $out['submission']['flatreasons'] = array_values(array_map('strval', $flat));
            }
            $answers = $DB->get_records_sql(
                "SELECT an.id, an.allocationid, an.level, q.text
                   FROM {contribution_answer} an
                   JOIN {contribution_question} q ON q.id = an.questionid
                  WHERE an.submissionid = :s
               ORDER BY an.allocationid, q.sortorder, q.id",
                ['s' => $submission->id]
            );
            foreach ($answers as $answer) {
                $pair = $rated[$answer->allocationid] ?? null;
                $out['youranswers'][] = [
                    'alias' => $pair ? (string)$pair->alias : '',
                    'question' => (string)$answer->text,
                    'answer' => \mod_contribution\local\rating\evidence::level_name((int)$answer->level),
                ];
            }
            $aliases = [];
            foreach (
                $DB->get_records(
                    'contribution_allocation',
                    ['roundid' => $round->id, 'raterid' => $userid],
                    '',
                    'id, rateeid, alias'
                ) as $pair
            ) {
                $aliases[(int)$pair->rateeid] = (string)$pair->alias;
            }
            foreach ($DB->get_records('contribution_nomination', ['submissionid' => $submission->id], 'kind') as $nomination) {
                $out['yournominations'][] = [
                    'question' => get_string('nominate_' . $nomination->kind, 'mod_contribution'),
                    'alias' => (int)$nomination->rateeid ? ($aliases[(int)$nomination->rateeid] ?? '')
                        : get_string('nominate_rathernot', 'mod_contribution'),
                ];
            }
        }
        $out += self::export_comments_received($round, $userid);
        return $out;
    }

    /**
     * The comments others wrote about a person in a round, exactly as the person rated sees them on the results page
     * (G2-8, R103-B-42; the owner's M6-D6): local\moderation\visibility::received() decides, so a round not released, a
     * feedback gate, justifications read by teachers only, the privacy minimum and comments that arrived after the
     * release hold back here what they hold back there. What is shown comes without who wrote it, in no order that
     * follows the raters; a withheld comment as the notice with the teacher's note, never its text; a round whose
     * comments the person does not see as one line saying why. The texts stay in the raters' own exports, and the site's
     * data-protection process can release them. A person's own self-rating is not a comment received: it is in their
     * ratings given.
     *
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @return array Entries: commentsreceived.
     */
    protected static function export_comments_received(stdClass $round, int $userid): array {
        global $DB;
        // Nothing to say when nobody wrote anything about the person.
        $received = $DB->get_records_sql(
            "SELECT rt.id, rt.justification, rt.feedback
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE a.roundid = :roundid AND a.rateeid = :userid AND rt.criterionid = 0 AND a.raterid <> a.rateeid",
            ['roundid' => $round->id, 'userid' => $userid]
        );
        $written = false;
        foreach ($received as $rating) {
            $written = $written || trim((string)$rating->justification) !== '' || moderation::answers((string)$rating->feedback);
        }
        if (!$written) {
            return [];
        }
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], '*', MUST_EXIST);
        $seen = visibility::received($contribution, $round, $userid);
        if ($seen->state === visibility::HIDDEN) {
            // Not shown to the person in this round, so no withheld notice either (M6-D5).
            return ['commentsreceived' => [get_string('privacy:commentsnotshown', 'mod_contribution')]];
        }
        if (in_array($seen->state, [visibility::NOTRELEASED, visibility::GATED], true)) {
            return ['commentsreceived' => [get_string('privacy:comments' . $seen->state, 'mod_contribution')]];
        }
        $comments = array_map(fn($item) => $item->text, $seen->items);
        $notices = [];
        foreach ($seen->withheld as $notice) {
            $notices[] = get_string('privacy:commentwithheld', 'mod_contribution', $notice->note);
        }
        sort($comments);
        sort($notices);
        if ($seen->state === visibility::TOOFEW) {
            array_unshift($notices, get_string('moderation_received_toofew', 'mod_contribution'));
        }
        return ($comments || $notices) ? ['commentsreceived' => array_merge($comments, $notices)] : [];
    }

    /**
     * A user's results (per round, per criterion and final, released or not), the team grades they typed
     * and how many results they calculated or changed for others.
     *
     * @param int $contributionid The activity.
     * @param int $userid The user.
     * @param \context_module $context The activity's context.
     * @param callable $groupname Gives a team's name from its id.
     * @return array Entries: results, teamgradestyped, resultscalculated.
     */
    protected static function export_results(
        int $contributionid,
        int $userid,
        \context_module $context,
        callable $groupname
    ): array {
        global $DB;
        $out = [];
        $rounds = $DB->get_records_menu('contribution_round', ['contributionid' => $contributionid], '', 'id, name');
        $criteria = $rounds ? $DB->get_records_list('contribution_criteria', 'roundid', array_keys($rounds), '', 'id, name') : [];
        $number = fn($value) => $value === null ? '-' : format_float((float)$value, 2);
        $results = $DB->get_records(
            'contribution_result',
            ['contributionid' => $contributionid, 'userid' => $userid],
            'roundid, criterionid'
        );
        foreach ($results as $row) {
            $out['results'][] = [
                'round' => (int)$row->roundid ? format_string($rounds[$row->roundid] ?? '', true, ['context' => $context])
                    : get_string('results_final', 'mod_contribution'),
                'criterion' => (int)$row->criterionid ? format_string($criteria[$row->criterionid]->name ?? '') : '',
                'team' => (int)$row->groupid ? $groupname((int)$row->groupid) : '-',
                'raters' => (int)$row->nraters,
                'factor' => $number($row->factor),
                'teamgrade' => $number($row->teamgrade),
                'gradebeforepenalties' => $number($row->rawgrade),
                'grade' => $number($row->grade),
                'state' => get_string('resultstate_' . $row->state, 'mod_contribution'),
                'timecalculated' => transform::datetime($row->timecalculated),
                'timereleased' => $row->timereleased ? transform::datetime($row->timereleased) : '-',
            ];
        }
        $typed = $DB->get_records('contribution_teamgrade', ['contributionid' => $contributionid, 'usermodified' => $userid]);
        foreach ($typed as $row) {
            $out['teamgradestyped'][] = ['team' => $groupname((int)$row->groupid), 'grade' => $number($row->grade),
                'timemodified' => transform::datetime($row->timemodified)];
        }
        $calculated = $DB->count_records_select(
            'contribution_result',
            'contributionid = ? AND usermodified = ? AND userid <> ?',
            [$contributionid, $userid, $userid]
        );
        if ($calculated) {
            $out['resultscalculated'] = $calculated;
        }
        // The record of changes to the user's result (M4.1): what changed, before and after, why and when; never
        // whose rating was left out, nor who made the change. Since M6 a row may be a proposal: each says whether the
        // change was made, waits for approval, or was rejected or withdrawn, with the note of the decision (the
        // review's results-changing-2 and privacy-backup-3).
        $contribution = $DB->get_record('contribution', ['id' => $contributionid]);
        foreach (overrides::history($contribution, $userid) as $row) {
            $out['changestoyourresult'][] = [
                'what' => overrides::describe($row, $contribution, $context, false),
                'status' => self::override_status((string)$row->status),
                'before' => (string)$row->oldvalue,
                'after' => (string)$row->newvalue,
                'reason' => (string)$row->reason,
                'decisionnote' => (string)($row->decisionnote ?? ''),
                'time' => transform::datetime($row->timecreated),
                'timedecided' => (int)($row->timedecided ?? 0) ? transform::datetime($row->timedecided) : '-',
            ];
        }
        $made = $DB->count_records_select(
            'contribution_override',
            'contributionid = ? AND (decidedby = ? OR proposedby = ?) AND userid <> ?',
            [$contributionid, $userid, $userid, $userid]
        );
        if ($made) {
            $out['changesmadetoothers'] = $made;
        }
        $leftout = $DB->count_records('contribution_override', ['contributionid' => $contributionid, 'targetref' => $userid,
            'target' => overrides::EXCLUDE, 'status' => overrides::APPLIED]);
        if ($leftout) {
            $out['yourratingsleftout'] = $leftout;
        }
        // Outcome tags are the course's settings; who last changed them is the user's data (M4.1).
        $tagged = $DB->count_records('contribution_tag', ['contributionid' => $contributionid, 'usermodified' => $userid]);
        if ($tagged) {
            $out['outcometagsyouchanged'] = $tagged;
        }
        return $out;
    }

    /**
     * A user's data of the review of M6: the integrity flags that name them (that a flag names them, its state and its
     * dates; never the check, its weight, its numbers, the others it names or the teacher's note, which would tell how
     * classmates rated), how many flags they reviewed, a teacher's own actions on flags (what, when and their note;
     * never whose), the moderation of the comments they wrote (approved or withheld, with the note, by the alias of
     * the person rated), how many comments they moderated, their appeals with the responses and what became of the
     * change an upheld appeal started, and how many appeals they took into review or answered.
     *
     * @param int $contributionid The activity.
     * @param int $userid The user.
     * @param \context_module $context The activity's context.
     * @return array Entries: integrityflags, flagsreviewed, flagactions, moderationofyourcomments, commentsmoderated,
     *     appeals, appealsanswered.
     */
    protected static function export_review(int $contributionid, int $userid, \context_module $context): array {
        global $DB;
        $out = [];
        $rounds = $DB->get_records_menu('contribution_round', ['contributionid' => $contributionid], '', 'id, name');
        $roundname = fn(int $roundid): string => format_string($rounds[$roundid] ?? '', true, ['context' => $context]);
        [$subjects, $params] = self::subjects_sql($userid, 'f.subjects');
        $flags = $DB->get_records_sql(
            "SELECT f.id, f.roundid, f.status, f.timecreated, f.timereviewed
               FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c AND $subjects ORDER BY r.sortorder, f.roundid, f.id",
            ['c' => $contributionid] + $params
        );
        foreach ($flags as $flag) {
            $out['integrityflags'][] = [
                'round' => $roundname((int)$flag->roundid),
                'flag' => get_string('privacy:flagnamesyou', 'mod_contribution'),
                'state' => self::state_string('privacy:flagstate_', (string)$flag->status),
                'timecreated' => transform::datetime($flag->timecreated),
                'timereviewed' => (int)$flag->timereviewed ? transform::datetime($flag->timereviewed) : '-',
            ];
        }
        $reviewed = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c AND f.reviewedby = :u",
            ['c' => $contributionid, 'u' => $userid]
        );
        if ($reviewed) {
            $out['flagsreviewed'] = $reviewed;
        }
        // The teacher's own actions on flags (the flag's history, M6 finish): what they did, when, and their note or
        // message; never whose flag, nor the rater or the people the action concerned.
        $acted = $DB->get_records_sql(
            "SELECT f.id, f.roundid, f.actions
               FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c AND " . $DB->sql_like('f.actions', ':acts') . "
           ORDER BY r.sortorder, f.roundid, f.id",
            ['c' => $contributionid, 'acts' => '%"userid":' . $userid . ',%']
        );
        foreach ($acted as $flag) {
            foreach (json_decode((string)$flag->actions, true) ?: [] as $entry) {
                if (!is_array($entry) || (int)($entry['userid'] ?? 0) !== $userid) {
                    continue;
                }
                $out['flagactions'][] = [
                    'round' => $roundname((int)$flag->roundid),
                    'action' => self::state_string('privacy:flagaction_', (string)($entry['action'] ?? '')),
                    'time' => transform::datetime((int)($entry['time'] ?? 0)),
                    'note' => (string)($entry['note'] ?? ''),
                ];
            }
        }
        // The rater's own comments: every step a teacher took on them, by the alias of the person rated (Section 18.1);
        // the texts are in the rater's ratings given.
        $steps = $DB->get_records_sql(
            "SELECT md.id, md.roundid, md.action, md.note, md.timecreated, a.alias, a.teamalias
               FROM {contribution_moderation} md
               JOIN {contribution_rating} rt ON rt.id = md.ratingid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE md.contributionid = :c AND s.raterid = :u
           ORDER BY md.timecreated, md.id",
            ['c' => $contributionid, 'u' => $userid]
        );
        foreach ($steps as $step) {
            $out['moderationofyourcomments'][] = [
                'round' => $roundname((int)$step->roundid),
                'alias' => (string)$step->alias,
                'teamalias' => (string)$step->teamalias,
                'action' => self::state_string('moderation_state_', [moderation::APPROVE => 'approved',
                    moderation::WITHHOLD => 'withheld'][(string)$step->action] ?? (string)$step->action),
                'note' => (string)$step->note,
                'time' => transform::datetime($step->timecreated),
            ];
        }
        $moderated = $DB->count_records('contribution_moderation', ['contributionid' => $contributionid,
            'usermodified' => $userid]);
        if ($moderated) {
            $out['commentsmoderated'] = $moderated;
        }
        $appeals = $DB->get_records('contribution_appeal', ['contributionid' => $contributionid, 'userid' => $userid], 'id');
        $contribution = $appeals ? $DB->get_record('contribution', ['id' => $contributionid]) : null;
        foreach ($appeals as $appeal) {
            // The change an upheld appeal started follows its row: made, waiting for approval, or not made.
            $change = (int)$appeal->overrideid ? $DB->get_record('contribution_override', ['id' => $appeal->overrideid,
                'contributionid' => $contributionid, 'userid' => $userid]) : false;
            $out['appeals'][] = [
                'text' => (string)$appeal->text,
                'status' => self::state_string('appeals_status_', (string)$appeal->status),
                'response' => (string)$appeal->response,
                'change' => $change ? overrides::describe($change, $contribution, $context, false) : '-',
                'changestatus' => $change ? self::override_status((string)$change->status) : '-',
                // What the student reads on their appeal: waiting, made or not made (results-changing-2).
                'outcome' => proposal::student_text($contribution, $appeal) ?: '-',
                'timecreated' => transform::datetime($appeal->timecreated),
                'timetaken' => (int)($appeal->timetaken ?? 0) ? transform::datetime($appeal->timetaken) : '-',
                'timemodified' => (int)($appeal->timemodified ?? 0) ? transform::datetime($appeal->timemodified) : '-',
                'timeresolved' => $appeal->timeresolved ? transform::datetime($appeal->timeresolved) : '-',
            ];
        }
        // Appeals they took into review or decided (results-changing-11), counted once each.
        $answered = $DB->count_records_select(
            'contribution_appeal',
            'contributionid = ? AND (respondedby = ? OR takenby = ?) AND userid <> ?',
            [$contributionid, $userid, $userid, $userid]
        );
        if ($answered) {
            $out['appealsanswered'] = $answered;
        }
        return $out;
    }

    /**
     * What became of a row of the record of changes, in words for the person: made, replaced later, waiting for a
     * teacher's approval, rejected or withdrawn (Section 13.3, M6).
     *
     * @param string $status The row's status (overrides::APPLIED and the others).
     * @return string
     */
    protected static function override_status(string $status): string {
        return self::state_string('privacy:overridestatus_', $status);
    }

    /**
     * A stored state in words: the string of the prefix and the state, or the state itself when there is none.
     *
     * @param string $prefix The prefix of the strings.
     * @param string $state The stored state.
     * @return string
     */
    protected static function state_string(string $prefix, string $state): string {
        $key = $prefix . clean_param($state, PARAM_ALPHANUMEXT);
        return get_string_manager()->string_exists($key, 'mod_contribution') ? get_string($key, 'mod_contribution') : s($state);
    }

    /**
     * Deletes everyone's data in a context.
     *
     * @param \context $context The context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if (self::template_context($context)) {
            // Templates are the course's or the site's setups, used by others: they stay, without who saved them
            // (DECISIONS M7-12).
            $DB->set_field('contribution_template', 'createdby', 0, ['contextid' => $context->id]);
            return;
        }
        if (!$context instanceof \context_module || !($contributionid = self::instance_of($context))) {
            return;
        }
        $DB->delete_records('contribution_ack', ['contributionid' => $contributionid]);
        $DB->delete_records('contribution_leads', ['contributionid' => $contributionid]);
        $DB->delete_records('contribution_primaryteam', ['contributionid' => $contributionid]);
        $rounds = 'SELECT id FROM {contribution_round} WHERE contributionid = :c';
        // The answers and nominations of the submissions (SPEC 23.3, 23.4); the questions are the rounds' settings.
        foreach (['contribution_answer', 'contribution_nomination', 'contribution_rating'] as $table) {
            $DB->delete_records_select(
                $table,
                "submissionid IN (SELECT id FROM {contribution_submission} WHERE roundid IN ($rounds))",
                ['c' => $contributionid]
            );
        }
        // The decisions on clusters, selections and teams name students and teachers (SPEC 23.8, 23.9).
        $DB->delete_records('contribution_decision', ['contributionid' => $contributionid]);
        $DB->delete_records_select('contribution_submission', "roundid IN ($rounds)", ['c' => $contributionid]);
        $DB->delete_records_select('contribution_snapshot', "roundid IN ($rounds)", ['c' => $contributionid]);
        $DB->delete_records_select('contribution_allocation', "roundid IN ($rounds)", ['c' => $contributionid]);
        self::delete_previews($contributionid);
        statement::delete((object)['id' => $contributionid], $context);
        $DB->delete_records('contribution_result', ['contributionid' => $contributionid]);
        $DB->delete_records('contribution_teamgrade', ['contributionid' => $contributionid]);
        $DB->delete_records('contribution_override', ['contributionid' => $contributionid]);
        excusals::delete_for_rounds($context, array_keys($DB->get_records(
            'contribution_round',
            ['contributionid' => $contributionid],
            '',
            'id'
        )));
        // Students' own overrides are theirs (SPEC 22.8); teams' overrides are settings of the activity and stay, without
        // who saved them.
        $DB->delete_records_select('contribution_dateoverride', "roundid IN ($rounds) AND userid > 0", ['c' => $contributionid]);
        $DB->set_field_select('contribution_dateoverride', 'usermodified', 0, "roundid IN ($rounds)", ['c' => $contributionid]);
        // M6: the flags, the moderation and the appeals with their files.
        $DB->delete_records_select('contribution_flag', "roundid IN ($rounds)", ['c' => $contributionid]);
        $DB->delete_records('contribution_moderation', ['contributionid' => $contributionid]);
        $DB->delete_records('contribution_appeal', ['contributionid' => $contributionid]);
        get_file_storage()->delete_area_files($context->id, 'mod_contribution', self::APPEAL_FILEAREA);
        // The record of entries made on a student's behalf, with the evidence and the disputes' files (SPEC 21.11).
        onbehalf::delete((object)['id' => $contributionid], $context);
        // Outcome tags are the course's settings: they stay, without who made them.
        $DB->set_field('contribution_tag', 'usermodified', 0, ['contributionid' => $contributionid]);
    }

    /**
     * Deletes the stored previews of an activity's rounds. A preview is a copy made from the course's
     * groups and is made again when next viewed, so it goes as a whole: its summary may name anyone.
     *
     * @param int $contributionid The activity.
     * @return void
     */
    protected static function delete_previews(int $contributionid): void {
        global $DB;
        $rounds = 'roundid IN (SELECT id FROM {contribution_round} WHERE contributionid = :c)';
        $DB->delete_records_select('contribution_preview', $rounds, ['c' => $contributionid]);
        $DB->delete_records_select('contribution_preview_team', $rounds, ['c' => $contributionid]);
    }

    /**
     * Deletes one user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist The contexts.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (self::template_context($context)) {
                self::forget_template_authors($context, [$userid]);
            } else if ($context instanceof \context_module && ($contributionid = self::instance_of($context))) {
                self::delete_users($context, $contributionid, [$userid]);
            }
        }
    }

    /**
     * Takes some people's names off the templates they saved in a context (M7): the templates stay for the course or the
     * site, with createdby 0.
     *
     * @param \context $context The course's or the system's context.
     * @param int[] $userids The people.
     * @return void
     */
    protected static function forget_template_authors(\context $context, array $userids): void {
        global $DB;
        foreach (array_chunk(array_map('intval', $userids), self::CHUNK) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $params['ctx'] = $context->id;
            $DB->set_field_select('contribution_template', 'createdby', 0, "contextid = :ctx AND createdby $in", $params);
        }
    }

    /**
     * Deletes the data of the approved users in a context.
     *
     * @param approved_userlist $userlist The users.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if (self::template_context($context)) {
            self::forget_template_authors($context, $userlist->get_userids());
            return;
        }
        if ($context instanceof \context_module && ($contributionid = self::instance_of($context))) {
            // A thousand people at a time, so no query names more than 65,535 parameters at the scale of SPEC 18.6.
            foreach (array_chunk(array_map('intval', $userlist->get_userids()), self::CHUNK) as $userids) {
                self::delete_users($context, $contributionid, $userids);
            }
        }
    }

    /**
     * Deletes some users' data in one activity: their lead flags, primary teams, snapshot rows, every
     * pair in which they rate or are rated with its ratings and the moderation of those comments, their
     * submissions and ratings given, their statements with the files, their results and the record of changes
     * to them (proposals included), their extensions and excusals, their appeals with the files, and their place
     * in the integrity flags (a flag about others stays for them). Primary teams and lead flags they set for others,
     * and what they calculated, proposed, approved, rejected, moderated, reviewed or answered for others, stay
     * without their name.
     *
     * @param \context_module $context The activity's context.
     * @param int $contributionid The activity.
     * @param int[] $userids The users.
     * @return void
     */
    protected static function delete_users(\context_module $context, int $contributionid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['c'] = $contributionid;
        $rounds = "roundid IN (SELECT id FROM {contribution_round} WHERE contributionid = :c)";
        [$in3, $params3] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'p');
        [$in4, $params4] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'q');
        [$in5, $params5] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 's');
        // Named parameters cannot repeat in one query: each subquery names its activity separately.
        $rounds1 = "roundid IN (SELECT id FROM {contribution_round} WHERE contributionid = :c1)";
        $rounds2 = "roundid IN (SELECT id FROM {contribution_round} WHERE contributionid = :c2)";
        $ratings = "submissionid IN (SELECT id FROM {contribution_submission} WHERE $rounds1 AND raterid $in5)
             OR allocationid IN (SELECT id FROM {contribution_allocation} WHERE $rounds2 AND (raterid $in3 OR rateeid $in4))";
        $ratingparams = ['c1' => $contributionid, 'c2' => $contributionid] + $params3 + $params4 + $params5;
        // M6: the moderation of the comments that go goes first, read through the same pairs (never a NOT IN over every
        // rating of the site, the review's privacy-backup-6).
        $DB->delete_records_select(
            'contribution_moderation',
            "contributionid = :mc AND ratingid IN (SELECT id FROM {contribution_rating} WHERE $ratings)",
            ['mc' => $contributionid] + $ratingparams
        );
        $DB->delete_records_select('contribution_rating', $ratings, $ratingparams);
        // Their answers, and the answers others gave about them, go as the ratings do (SPEC 23.3); their nominations, and
        // the nominations that named them (SPEC 23.4).
        $DB->delete_records_select('contribution_answer', $ratings, $ratingparams);
        [$in6, $params6] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'n');
        [$in7, $params7] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'o');
        $activitysubmissions = "SELECT id FROM {contribution_submission}
                                 WHERE roundid IN (SELECT id FROM {contribution_round} WHERE contributionid = :nc)";
        $DB->delete_records_select(
            'contribution_nomination',
            "submissionid IN ($activitysubmissions AND raterid $in6)",
            ['nc' => $contributionid] + $params6
        );
        $DB->delete_records_select(
            'contribution_nomination',
            "rateeid $in7 AND submissionid IN ($activitysubmissions)",
            ['nc' => $contributionid] + $params7
        );
        // The decisions they made or undid stay without their name; they leave the members a decision names.
        $DB->set_field_select('contribution_decision', 'userid', 0, "contributionid = :c AND userid $in", $params);
        $DB->set_field_select('contribution_decision', 'undoneby', 0, "contributionid = :c AND undoneby $in", $params);
        $gone = array_fill_keys(array_map('intval', $userids), true);
        foreach ($DB->get_records('contribution_decision', ['contributionid' => $contributionid], '', 'id, members') as $row) {
            $members = array_map('intval', json_decode((string)$row->members, true) ?: []);
            $kept = array_values(array_filter($members, fn($member) => !isset($gone[$member])));
            if (count($kept) !== count($members)) {
                $DB->set_field('contribution_decision', 'members', json_encode($kept), ['id' => $row->id]);
            }
        }
        $DB->delete_records_select('contribution_submission', "$rounds AND raterid $in", $params);
        statement::delete((object)['id' => $contributionid], $context, $userids);
        $DB->delete_records_select('contribution_leads', "contributionid = :c AND userid $in", $params);
        $DB->set_field_select('contribution_leads', 'usermodified', 0, "contributionid = :c AND usermodified $in", $params);
        $DB->delete_records_select('contribution_primaryteam', "contributionid = :c AND userid $in", $params);
        $DB->set_field_select(
            'contribution_primaryteam',
            'usermodified',
            0,
            "contributionid = :c AND usermodified $in",
            $params
        );
        $DB->delete_records_select('contribution_snapshot', "$rounds AND userid $in", $params);
        [$in2, $params2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'r');
        $DB->delete_records_select(
            'contribution_allocation',
            "$rounds AND (raterid $in OR rateeid $in2)",
            $params + $params2
        );
        self::delete_previews($contributionid);
        // Their results go; results and team grades they worked out or typed for others stay, without their name.
        $DB->delete_records_select('contribution_result', "contributionid = :c AND userid $in", $params);
        $DB->set_field_select('contribution_result', 'usermodified', 0, "contributionid = :c AND usermodified $in", $params);
        $DB->set_field_select('contribution_teamgrade', 'usermodified', 0, "contributionid = :c AND usermodified $in", $params);
        // The record of changes to their results goes; changes they made to others' stay, without their name, and a
        // rating of theirs left out no longer names them (their ratings are gone with their pairs).
        $DB->delete_records_select('contribution_override', "contributionid = :c AND userid $in", $params);
        foreach (['proposedby', 'decidedby'] as $field) {
            $DB->set_field_select('contribution_override', $field, 0, "contributionid = :c AND $field $in", $params);
        }
        // The rater of a rating left out or given less weight; other targets keep their reference (a void's is the
        // entry's id, never a person).
        $DB->set_field_select(
            'contribution_override',
            'targetref',
            0,
            "contributionid = :c AND target IN (:excl, :weight) AND targetref $in",
            $params + ['excl' => overrides::EXCLUDE, 'weight' => overrides::WEIGHT]
        );
        $DB->set_field_select('contribution_tag', 'usermodified', 0, "contributionid = :c AND usermodified $in", $params);
        // Their extensions and excusals go, with the files of their requests; those of a team, and those they decided
        // for others, stay without their name (M5).
        $fs = get_file_storage();
        foreach ($DB->get_records_select('contribution_excusal', "$rounds AND userid $in", $params, '', 'id') as $row) {
            $fs->delete_area_files($context->id, 'mod_contribution', excusals::FILEAREA, $row->id);
        }
        $DB->delete_records_select('contribution_excusal', "$rounds AND userid $in", $params);
        foreach (['requestedby', 'decidedby'] as $field) {
            $DB->set_field_select('contribution_excusal', $field, 0, "$rounds AND $field $in", $params);
        }
        // Their own overrides of a round's dates go; a team's override, and those they saved for others, stay without
        // their name (SPEC 22.8).
        $DB->delete_records_select('contribution_dateoverride', "$rounds AND userid $in", $params);
        $DB->set_field_select('contribution_dateoverride', 'usermodified', 0, "$rounds AND usermodified $in", $params);
        // M6: a flag keeps the other people it is about (SPEC 18.1, the review's privacy-backup-2): the deleted people
        // leave its subjects and its details, and it goes only when it was about them alone. Flags they reviewed stay
        // without their name. The moderation of their comments went with the ratings; what they moderated stays
        // without their name. Their appeals go with the files; appeals they answered stay without their name.
        self::forget_flag_subjects($contributionid, $userids);
        $DB->set_field_select('contribution_flag', 'reviewedby', 0, "$rounds AND reviewedby $in", $params);
        $DB->set_field_select('contribution_moderation', 'usermodified', 0, "contributionid = :c AND usermodified $in", $params);
        foreach ($DB->get_records_select('contribution_appeal', "contributionid = :c AND userid $in", $params, '', 'id') as $row) {
            $fs->delete_area_files($context->id, 'mod_contribution', self::APPEAL_FILEAREA, $row->id);
        }
        $DB->delete_records_select('contribution_appeal', "contributionid = :c AND userid $in", $params);
        $DB->set_field_select('contribution_appeal', 'respondedby', 0, "contributionid = :c AND respondedby $in", $params);
        $DB->set_field_select('contribution_appeal', 'takenby', 0, "contributionid = :c AND takenby $in", $params);
        // M7: their acknowledgements with their action plans.
        $DB->delete_records_select('contribution_ack', "contributionid = :c AND userid $in", $params);
        // R102-CLI (SPEC 21.11): the entries made on their behalf go with the evidence and the disputes' files; the
        // entries they made as operators, and the disputes they decided, stay for the students without their name.
        onbehalf::delete((object)['id' => $contributionid], $context, null, $userids);
        foreach (['operatorid', 'decidedby'] as $field) {
            $DB->set_field_select('contribution_onbehalf', $field, 0, "contributionid = :c AND $field $in", $params);
        }
    }

    /**
     * Takes some people out of the integrity flags of an activity (SPEC 18.1): their ids leave each flag's subjects and
     * details; a flag left about nobody goes. The others keep the flag with its state, the teacher's note and who
     * reviewed it, and its subjects stay in the form the checks write them (sorted ids), so a finding a teacher
     * dismissed is still not raised again for the people left (local\integrity\runner::store()).
     *
     * @param int $contributionid The activity.
     * @param int[] $userids The people.
     * @return void
     */
    protected static function forget_flag_subjects(int $contributionid, array $userids): void {
        global $DB;
        $gone = array_fill_keys(array_map('intval', $userids), true);
        if (!$gone) {
            return;
        }
        $drop = [];
        $changes = [];
        // Row by row, and written once the reading is done (a recordset cannot stay open under writes on every database).
        $rows = $DB->get_recordset_sql(
            "SELECT f.id, f.subjects, f.details, f.actions
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c",
            ['c' => $contributionid]
        );
        foreach ($rows as $flag) {
            $subjects = array_values(array_map('intval', json_decode((string)$flag->subjects, true) ?: []));
            $kept = array_values(array_filter($subjects, fn(int $id) => !isset($gone[$id])));
            $details = json_decode((string)$flag->details, true);
            $scrubbed = is_array($details) ? self::scrub_flag_details($details, $gone) : $details;
            // The history of teachers' actions (M6 finish): a deleted teacher, rater or person leaves it; notes stay.
            $actions = json_decode((string)($flag->actions ?? ''), true);
            $cleanactions = is_array($actions) ? self::scrub_flag_actions($actions, $gone) : $actions;
            if (count($kept) === count($subjects) && $scrubbed === $details && $cleanactions === $actions) {
                continue;
            }
            if (!$kept) {
                $drop[] = (int)$flag->id;
                continue;
            }
            sort($kept);
            $change = (object)['id' => (int)$flag->id, 'subjects' => json_encode($kept),
                'details' => is_array($scrubbed) ? json_encode($scrubbed) : $flag->details];
            if (is_array($cleanactions) && $cleanactions !== $actions) {
                $change->actions = json_encode($cleanactions);
            }
            $changes[] = $change;
        }
        $rows->close();
        foreach (array_chunk($drop, self::CHUNK) as $chunk) {
            $DB->delete_records_list('contribution_flag', 'id', $chunk);
        }
        foreach ($changes as $change) {
            $DB->update_record('contribution_flag', $change);
        }
        if ($drop || $changes) {
            // The clusters of the flags left, without the people taken out (G2-22).
            \mod_contribution\local\integrity\clusters::rebuild((object)['id' => $contributionid]);
        }
    }

    /**
     * A flag's details without some people: a single id of theirs goes, and they leave the lists and the values kept
     * by person (the keys the checks of local\integrity\check write).
     *
     * @param array $details The details, decoded.
     * @param array $gone The people, as id => true.
     * @return array
     */
    protected static function scrub_flag_details(array $details, array $gone): array {
        foreach (self::FLAG_USER_KEYS as $key) {
            if (isset($details[$key]) && is_scalar($details[$key]) && isset($gone[(int)$details[$key]])) {
                unset($details[$key]);
            }
        }
        foreach (self::FLAG_USER_LISTS as $key) {
            if (isset($details[$key]) && is_array($details[$key])) {
                $details[$key] = array_values(array_filter(
                    array_map('intval', $details[$key]),
                    fn(int $id) => !isset($gone[$id])
                ));
            }
        }
        foreach (self::FLAG_USER_MAPS as $key) {
            if (isset($details[$key]) && is_array($details[$key])) {
                $details[$key] = array_diff_key($details[$key], $gone);
            }
        }
        if (isset($details['key']) && is_string($details['key'])) {
            $details['key'] = self::scrub_flag_key($details['key'], $gone);
        }
        return $details;
    }

    /**
     * A finding's key (local\integrity\check_base::finding(): "check|team|identity as JSON", M6 finish) without some
     * people: they leave the identity's people as they leave the details, so the key holds no id of theirs and is the
     * key a later run gives the finding for the people left (a dismissed finding stays dismissed for them).
     *
     * @param string $key The key.
     * @param array $gone The people, as id => true.
     * @return string
     */
    protected static function scrub_flag_key(string $key, array $gone): string {
        $parts = explode('|', $key, 3);
        $identity = count($parts) === 3 ? json_decode($parts[2], true) : null;
        if (!is_array($identity)) {
            return $key;
        }
        foreach (self::FLAG_USER_KEYS as $name) {
            if (isset($identity[$name]) && is_scalar($identity[$name]) && isset($gone[(int)$identity[$name]])) {
                $identity[$name] = 0;
            }
        }
        foreach (array_merge(self::FLAG_USER_LISTS, ['subjects']) as $name) {
            if (isset($identity[$name]) && is_array($identity[$name])) {
                $identity[$name] = array_values(array_filter(
                    array_map('intval', $identity[$name]),
                    fn(int $id) => !isset($gone[$id])
                ));
            }
        }
        return check_base::finding($parts[0], (int)$parts[1], $identity);
    }

    /**
     * A flag's history of teachers' actions (local\integrity\flag_store, M6 finish) without some people: a deleted
     * teacher's entries stay without their id, a deleted rater is no longer named, and the people an action concerned
     * lose the deleted ones. What was done, when and the note stay, as a dismissal's note does.
     *
     * @param array $actions The history, decoded.
     * @param array $gone The people, as id => true.
     * @return array
     */
    protected static function scrub_flag_actions(array $actions, array $gone): array {
        foreach ($actions as $i => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach (['userid', 'rater'] as $name) {
                if (isset($entry[$name]) && is_scalar($entry[$name]) && isset($gone[(int)$entry[$name]])) {
                    $actions[$i][$name] = 0;
                }
            }
            if (isset($entry['people']) && is_array($entry['people'])) {
                $people = array_values(array_filter(array_map('intval', $entry['people']), fn(int $id) => !isset($gone[$id])));
                if (count($people) !== count($entry['people'])) {
                    $actions[$i]['people'] = $people;
                }
            }
        }
        return $actions;
    }

    /**
     * The activity of a module context, or 0 when it is not a Contribution 360 activity.
     *
     * @param \context_module $context The context.
     * @return int
     */
    protected static function instance_of(\context_module $context): int {
        $cm = get_coursemodule_from_id('contribution', $context->instanceid);
        return $cm ? (int)$cm->instance : 0;
    }
}
