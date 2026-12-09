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
 * Upgrade steps for mod_contribution.
 *
 * Version 2026112301 (order R1) is the schema baseline: no step reaches below it. From milestone M3
 * on, every schema change is a step here (docs/DECISIONS.md, M3-01), written with XMLDB and DML
 * only, never with the plugin's own classes, so that a step means the same whatever the code
 * around it becomes.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps between the installed version and this one.
 *
 * @param int $oldversion The version installed before this upgrade.
 * @return bool True on success.
 */
function xmldb_contribution_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026112500) {
        // M3: the tables of the rating page get their shape, and two audit findings their columns.

        // Team leads: who set a flag, and when (finding C16).
        $table = new xmldb_table('contribution_leads');
        $field = new xmldb_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'userid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'usermodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        if (!$dbman->index_exists($table, new xmldb_index('usermodified', XMLDB_INDEX_NOTUNIQUE, ['usermodified']))) {
            $dbman->add_key($table, new xmldb_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']));
        }

        // Snapshot: whether a person's team came from the groups or from a teacher's move (finding C14).
        $table = new xmldb_table('contribution_snapshot');
        $field = new xmldb_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'groups', 'state');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Ratings: the size of the list a position or points belong to; moderation comes back in M6.
        $table = new xmldb_table('contribution_rating');
        $field = new xmldb_field('outof', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'value');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        foreach (['moderation', 'moderatedtext', 'moderatorid'] as $name) {
            $field = new xmldb_field($name);
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
        }

        // Submissions: the quality check's reasons come back in M5.
        $table = new xmldb_table('contribution_submission');
        $field = new xmldb_field('qualityflags');
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026112500, 'contribution');
    }

    if ($oldversion < 2026112600) {
        // M3.1: two round settings and the stored preview of rounds that have not opened.

        // Mutual grading between teams (D24). Rounds made before the switch keep rating both ways,
        // so the column comes with 1 for every existing round; new rounds take the site default.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('allowmutual', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'leadpolicy');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Notices of new people to rate (D23), off unless the teacher turns them on.
        $field = new xmldb_field('notifynewpairs', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'allowmutual');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // The preview's pairs (D21): report builder reads SQL, so the allocator's preview is stored.
        $table = new xmldb_table('contribution_preview');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('raterid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('ratergroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('rateeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('rateegroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('optional', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('fingerprint', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
        $table->add_key('raterid', XMLDB_KEY_FOREIGN, ['raterid'], 'user', ['id']);
        $table->add_key('rateeid', XMLDB_KEY_FOREIGN, ['rateeid'], 'user', ['id']);
        $table->add_index('round-rater-ratee', XMLDB_INDEX_UNIQUE, ['roundid', 'raterid', 'rateeid']);
        $table->add_index('round-ratee', XMLDB_INDEX_NOTUNIQUE, ['roundid', 'rateeid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // The preview per team, and with team 0 for the round as a whole.
        $table = new xmldb_table('contribution_preview_team');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('members', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('fewestraters', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mostraters', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('warnings', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('checks', XMLDB_TYPE_TEXT);
        $table->add_field('fingerprint', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
        $table->add_index('round-group', XMLDB_INDEX_UNIQUE, ['roundid', 'groupid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026112600, 'contribution');
    }

    if ($oldversion < 2026112605) {
        // M4: calculation, gradebook and completion settings, the shape of the results, and team grades.

        // The activity: the calculator's formula and settings, what a missing rater counts as, and the
        // completion rules of Section 15.1 (brought forward from M7; the acknowledgement waits for M6).
        $table = new xmldb_table('contribution');
        $fields = [
            new xmldb_field('calcformula', XMLDB_TYPE_TEXT, null, null, null, null, null, 'calculator'),
            new xmldb_field('calcconfig', XMLDB_TYPE_TEXT, null, null, null, null, null, 'calcformula'),
            new xmldb_field('missingrater', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'leaveout', 'calcconfig'),
            new xmldb_field('completionsubmitall', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'hardreleasedate'),
            new xmldb_field('completionontime', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'completionsubmitall'),
            new xmldb_field('completionstatement', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'completionontime'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Rounds: the second prompt on what each person did well, and when the round was released.
        $table = new xmldb_table('contribution_round');
        $fields = [
            new xmldb_field('askwelldone', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'notifynewpairs'),
            new xmldb_field('welldonemin', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '10', 'askwelldone'),
            new xmldb_field('releasedtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'snapshotack'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Results: the person's team, the grade before penalties, review flags, and a state that M4.1
        // extends (reviewed, adjudicated) without reshaping the table. Nothing wrote results before M4.
        $table = new xmldb_table('contribution_result');
        $fields = [
            new xmldb_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'userid'),
            new xmldb_field('rawgrade', XMLDB_TYPE_NUMBER, '10, 5', null, null, null, null, 'teamgrade'),
            new xmldb_field('flags', XMLDB_TYPE_TEXT, null, null, null, null, null, 'breakdown'),
            new xmldb_field('state', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'calculated', 'isfinal'),
            new xmldb_field('timereleased', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'state'),
            new xmldb_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timereleased'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Team grades typed in the activity (team grade source "manual").
        $table = new xmldb_table('contribution_teamgrade');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('grade', XMLDB_TYPE_NUMBER, '10, 5', null, XMLDB_NOTNULL);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
        $table->add_key('groupid', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('contribution-group', XMLDB_INDEX_UNIQUE, ['contributionid', 'groupid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Equal points (D27) are a setting of the points method, off by default. Rounds ranked by points
        // before the setting existed keep refusing equal points even if the site's default changes later,
        // so the setting is written into their stored configuration.
        $rounds = $DB->get_recordset('contribution_round', ['rankmethod' => 'points'], 'id', 'id, rankconfig');
        foreach ($rounds as $round) {
            $config = json_decode((string)$round->rankconfig, true);
            $config = is_array($config) ? $config : [];
            if (!array_key_exists('allowequal', $config)) {
                $config['allowequal'] = 0;
                $DB->set_field('contribution_round', 'rankconfig', json_encode($config), ['id' => $round->id]);
            }
        }
        $rounds->close();

        upgrade_mod_savepoint(true, 2026112605, 'contribution');
    }

    if ($oldversion < 2026112800) {
        // M4.1: new rounds start with "Changes after submitting" set to "Not allowed" (the owner's answer to
        // M4-OI-5). Existing rounds keep the value they hold: only the column's default changes.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('editafter', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'locked', 'calibrationformat');
        $dbman->change_field_default($table, $field);
        // The site default for new rounds: a site still holding the old shipped value ("Until the due date")
        // gets the new one; no version with the old default was published, so no site chose it. A site that
        // chose "Until the cut-off" keeps it.
        if (get_config('mod_contribution', 'editafter') === 'untildue') {
            set_config('editafter', 'locked', 'mod_contribution');
        }
        upgrade_mod_savepoint(true, 2026112800, 'contribution');
    }

    if ($oldversion < 2026112801) {
        // M4.1: review and adjudication. The activity's review threshold (a combined factor before the limits
        // below it is flagged) and the days after release before a result can be adjudicated; results keep
        // what a calculation gave for an adjudicated result when it differs. contribution_override gets its
        // first writer (the record of changes) without a change of shape.
        $table = new xmldb_table('contribution');
        $fields = [
            new xmldb_field('reviewbelow', XMLDB_TYPE_NUMBER, '5, 2', null, XMLDB_NOTNULL, null, '0.75', 'hardreleasedate'),
            new xmldb_field('appealdays', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'reviewbelow'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $table = new xmldb_table('contribution_result');
        $field = new xmldb_field('pending', XMLDB_TYPE_TEXT, null, null, null, null, null, 'usermodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026112801, 'contribution');
    }

    if ($oldversion < 2026112802) {
        // M4.1: outcome tags of rounds and criteria (CS1 to CS7), and whether students see them.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('showoutcomes', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'welldonemin');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('contribution_tag');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('criterionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('entrykey', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('entrylevel', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('recordrevisionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('fwrevisionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('share', XMLDB_TYPE_NUMBER, '6, 2', null, XMLDB_NOTNULL, null, '100');
        $table->add_field('label', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'ok');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
        $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('round-criterion-entry', XMLDB_INDEX_UNIQUE, ['roundid', 'criterionid', 'entrykey']);
        $table->add_index('entrykey', XMLDB_INDEX_NOTUNIQUE, ['entrykey']);
        $table->add_index('recordrevisionid', XMLDB_INDEX_NOTUNIQUE, ['recordrevisionid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026112802, 'contribution');
    }

    if ($oldversion < 2026112803) {
        // M5: non-participation. The factor cap of P12 and the lead's extra reminder on rounds; the quality check's
        // reasons on submissions (back from M3); when a reminder went (back from R1); the teacher's note and the
        // time of the last change on excusals; the partial quality penalty and the factor cap on results. Every
        // new column holds its default for the rows there are: nothing changes for existing rounds until they are
        // worked out again.
        $additions = [
            'contribution_round' => [
                new xmldb_field('capfactor', XMLDB_TYPE_NUMBER, '6, 3', null, XMLDB_NOTNULL, null, '0', 'showoutcomes'),
                new xmldb_field('capfactorlate', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'capfactor'),
                new xmldb_field('leadremindersent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'capfactorlate'),
            ],
            'contribution_submission' => [
                new xmldb_field('qualityflags', XMLDB_TYPE_TEXT, null, null, null, null, null, 'lateminutes'),
            ],
            'contribution_reminder' => [
                new xmldb_field('timesent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'sent'),
            ],
            'contribution_excusal' => [
                new xmldb_field('decisionnote', XMLDB_TYPE_TEXT, null, null, null, null, null, 'decidedby'),
                new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timedecided'),
            ],
            'contribution_result' => [
                new xmldb_field('qualitypenalty', XMLDB_TYPE_NUMBER, '10, 5', null, XMLDB_NOTNULL, null, '0', 'missedpenalty'),
                new xmldb_field('factorcap', XMLDB_TYPE_NUMBER, '10, 5', null, null, null, null, 'totalpenalty'),
            ],
        ];
        foreach ($additions as $tablename => $fields) {
            $table = new xmldb_table($tablename);
            foreach ($fields as $field) {
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                }
            }
        }
        upgrade_mod_savepoint(true, 2026112803, 'contribution');
    }

    if ($oldversion < 2026112900) {
        // M5.1: when the teachers were told that the results could not be released at the final release date
        // (DECISIONS M5.1-01). "Weight raters by reliability" and "Show position with comments" have no effect before
        // M6 (audit item #51): they are no longer offered, and stored values go back to off, so nothing starts
        // weighting when M6 switches them on; their site defaults and flags go. The "Locked" and "Advanced" flags of
        // the two delays never did anything (#50): they go too.
        $table = new xmldb_table('contribution');
        $field = new xmldb_field('releasenotice', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'appealdays');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $DB->set_field_select('contribution_round', 'reliabilityweight', 0, 'reliabilityweight <> 0');
        $DB->set_field_select('contribution_round', 'showposition', 0, 'showposition <> 0');
        foreach (['reliabilityweight', 'showposition', 'duedelay', 'cutoffdelay'] as $name) {
            foreach (['_locked', '_adv'] as $flag) {
                unset_config($name . $flag, 'mod_contribution');
            }
        }
        unset_config('reliabilityweight', 'mod_contribution');
        unset_config('showposition', 'mod_contribution');
        upgrade_mod_savepoint(true, 2026112900, 'contribution');
    }

    if ($oldversion < 2026113000) {
        // M6: integrity and review. The results page's sections (12.4); who sees the comments about a person, without
        // the rater's name unless a round says otherwise (M6-D1); an appeal's team and the override it started (13.4);
        // the moderation history of the comments (12.2 as the owner changed it, M6-D2). Every new column holds its
        // default for the rows there are.
        $additions = [
            'contribution' => [
                new xmldb_field('showbreakdown', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'releasenotice'),
                new xmldb_field('positionshow', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'band', 'showbreakdown'),
                new xmldb_field('show360', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'positionshow'),
            ],
            'contribution_round' => [
                new xmldb_field(
                    'commentvisibility',
                    XMLDB_TYPE_CHAR,
                    '20',
                    null,
                    XMLDB_NOTNULL,
                    null,
                    'anonymous',
                    'leadremindersent'
                ),
            ],
            'contribution_appeal' => [
                new xmldb_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timeresolved'),
                new xmldb_field('overrideid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'groupid'),
                new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'overrideid'),
                // Who took an appeal into review and when, apart from who decided it (the review's finding 11).
                new xmldb_field('takenby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timemodified'),
                new xmldb_field('timetaken', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'takenby'),
            ],
            'contribution_flag' => [
                new xmldb_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timereviewed'),
                // The teachers' actions on a flag, with who, when and why (Section 11's actions, M6 finish).
                new xmldb_field('actions', XMLDB_TYPE_TEXT, null, null, null, null, null, 'groupid'),
            ],
        ];
        foreach ($additions as $tablename => $fields) {
            $table = new xmldb_table($tablename);
            foreach ($fields as $field) {
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                }
            }
        }
        $table = new xmldb_table('contribution_moderation');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('ratingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('field', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
            $table->add_field('action', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('note', XMLDB_TYPE_TEXT);
            $table->add_field('noteformat', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
            $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
            $table->add_key('ratingid', XMLDB_KEY_FOREIGN, ['ratingid'], 'contribution_rating', ['id']);
            $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
            $table->add_index('rating-field', XMLDB_INDEX_NOTUNIQUE, ['ratingid', 'field']);
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026113000, 'contribution');
    }

    if ($oldversion < 2026113001) {
        // M7: Moodle integration. The acknowledgement of released results (12.4 item 5) with its completion rule (15.1),
        // both off for the activities there are; the templates of an activity's setup (17.2) with the three the plugin
        // ships; the calendar events of the rounds (15.3), made by core's refresh task after the upgrade.
        $additions = [
            new xmldb_field('askack', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'show360'),
            new xmldb_field('completionack', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'completionstatement'),
        ];
        $table = new xmldb_table('contribution');
        foreach ($additions as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $table = new xmldb_table('contribution_template');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('contextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('name', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('description', XMLDB_TYPE_TEXT);
            $table->add_field('data', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('shipkey', XMLDB_TYPE_CHAR, '50');
            $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('contextid', XMLDB_KEY_FOREIGN, ['contextid'], 'context', ['id']);
            $table->add_key('createdby', XMLDB_KEY_FOREIGN, ['createdby'], 'user', ['id']);
            $table->add_index('shipkey', XMLDB_INDEX_NOTUNIQUE, ['shipkey']);
            $dbman->create_table($table);
        }
        // The shipped site templates (Section 17.2), as on a new install; a template already there is left as it is.
        \mod_contribution\local\templates\shipped::install();
        // The rounds' calendar events: core's own task makes them through contribution_refresh_events(), after the
        // upgrade, so an upgrade of a large site does not wait for them.
        $task = new \core\task\refresh_mod_calendar_events_task();
        $task->set_custom_data(['plugins' => ['contribution']]);
        \core\task\manager::queue_adhoc_task($task, true);
        upgrade_mod_savepoint(true, 2026113001, 'contribution');
    }

    if ($oldversion < 2026120300) {
        // Release 1.0.0 (order QA1): no table changes. QA-05: the completion's "Expect completed on" date of every
        // activity that has one gets its calendar event, as core's activities make it when they are saved.
        $sql = "SELECT cm.id AS cmid, cm.instance, cm.completionexpected
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :name
                  JOIN {contribution} c ON c.id = cm.instance
                 WHERE cm.completionexpected > 0";
        $rows = $DB->get_recordset_sql($sql, ['name' => 'contribution']);
        foreach ($rows as $row) {
            \core_completion\api::update_completion_date_event(
                (int)$row->cmid,
                'contribution',
                (int)$row->instance,
                (int)$row->completionexpected
            );
        }
        $rows->close();
        upgrade_mod_savepoint(true, 2026120300, 'contribution');
    }

    if ($oldversion < 2026120310) {
        // QA-16: the templates of courses deleted before their observer existed: rows whose context is gone. The
        // site's templates (the system context) are never touched.
        $system = (int)$DB->get_field('context', 'id', ['contextlevel' => CONTEXT_SYSTEM]);
        $orphans = $DB->get_fieldset_sql(
            "SELECT t.id
               FROM {contribution_template} t
          LEFT JOIN {context} c ON c.id = t.contextid
              WHERE c.id IS NULL AND t.contextid <> :system",
            ['system' => $system]
        );
        if ($orphans) {
            $DB->delete_records_list('contribution_template', 'id', $orphans);
        }
        upgrade_mod_savepoint(true, 2026120310, 'contribution');
    }

    if ($oldversion < 2026120803) {
        // Release 1.0.2, order R102-CLI (SPEC 21.6): the record of entries made on a student's behalf from the command
        // line. The capability, the settings and the message provider come with the version; the files go in the
        // activity's own areas.
        $table = new xmldb_table('contribution_onbehalf');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('kind', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('entryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('operatorid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('sysuser', XMLDB_TYPE_CHAR, '100');
            $table->add_field('host', XMLDB_TYPE_CHAR, '255');
            $table->add_field('reason', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('entryhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
            $table->add_field('disputestate', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'none');
            $table->add_field('disputetext', XMLDB_TYPE_TEXT);
            $table->add_field('timedisputed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('decidedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('decisionreason', XMLDB_TYPE_TEXT);
            $table->add_field('timedecided', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('overrideid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('operatorid', XMLDB_KEY_FOREIGN, ['operatorid'], 'user', ['id']);
            $table->add_index('kind-entry', XMLDB_INDEX_NOTUNIQUE, ['kind', 'entryid']);
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026120803, 'contribution');
    }

    return true;
}
