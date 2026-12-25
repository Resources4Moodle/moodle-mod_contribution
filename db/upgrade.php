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
        // The tables of the rating page get their shape.

        // Team leads: who set a flag, and when.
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

        // Snapshot: whether a person's team came from the groups or from a teacher's move.
        $table = new xmldb_table('contribution_snapshot');
        $field = new xmldb_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'groups', 'state');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Ratings: the size of the list a position or points belong to; the moderation fields go for now.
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

        // Submissions: the quality check's reasons go for now.
        $table = new xmldb_table('contribution_submission');
        $field = new xmldb_field('qualityflags');
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026112500, 'contribution');
    }

    if ($oldversion < 2026112600) {
        // Two round settings and the stored preview of rounds that have not opened.

        // Mutual grading between teams.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('allowmutual', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'leadpolicy');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Notices of new people to rate, off unless the teacher turns them on.
        $field = new xmldb_field('notifynewpairs', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'allowmutual');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // The preview's pairs: report builder reads SQL, so the allocator's preview is stored.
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
        // Calculation, gradebook and completion settings, the shape of the results, and team grades.

        // The activity: the calculator's formula and settings, what a missing rater counts as, and the completion
        // rules.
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

        // Results: the person's team, the grade before penalties, review flags, and a state.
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

        // Equal points are a setting of the points method, off by default.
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
        // New rounds start with "Changes after submitting" set to "Not allowed".
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('editafter', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'locked', 'calibrationformat');
        $dbman->change_field_default($table, $field);
        // The site default for new rounds: a site still holding the old shipped value ("Until the due date") gets the
        // new one; no version with the old default was published, so no site chose it.
        if (get_config('mod_contribution', 'editafter') === 'untildue') {
            set_config('editafter', 'locked', 'mod_contribution');
        }
        upgrade_mod_savepoint(true, 2026112800, 'contribution');
    }

    if ($oldversion < 2026112801) {
        // Review and adjudication.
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
        // Outcome tags of rounds and criteria, and whether students see them.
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
        // Non-participation.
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
        // When the teachers were told that the results could not be released at the final release date.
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
        // Integrity and review.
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
                // The teachers' actions on a flag, with who, when and why.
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
        // Moodle integration.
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
        // The shipped site templates, as on a new install; a template already there is left as it is.
        \mod_contribution\local\templates\shipped::install();
        // The rounds' calendar events: core's own task makes them through contribution_refresh_events(), after the
        // upgrade, so an upgrade of a large site does not wait for them.
        $task = new \core\task\refresh_mod_calendar_events_task();
        $task->set_custom_data(['plugins' => ['contribution']]);
        \core\task\manager::queue_adhoc_task($task, true);
        upgrade_mod_savepoint(true, 2026113001, 'contribution');
    }

    if ($oldversion < 2026120300) {
        // Release 1.0.0: no table changes.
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
        // The templates of courses deleted before their observer existed: rows whose context is gone.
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
        // The capability, the settings and the message provider come with the version; the files go in the activity's
        // own areas.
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

    if ($oldversion < 2026121000) {
        // The approved extensions stay rows of contribution_excusal and are read as 1.0.2 read them, so no date and no
        // status changes, and no round, pair, submission, rating or result.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('subnet', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('contribution_dateoverride');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timeopen', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timedue', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timecutoff', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('subnetmode', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'round');
            $table->add_field('subnet', XMLDB_TYPE_CHAR, '255');
            $table->add_field('reason', XMLDB_TYPE_TEXT);
            $table->add_field('opennotified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('groupid', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
            $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
            $table->add_index('roundid-userid-groupid', XMLDB_INDEX_UNIQUE, ['roundid', 'userid', 'groupid']);
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026121000, 'contribution');
    }

    if ($oldversion < 2026121001) {
        // Plain database calls only: a later change of a class cannot break this step.
        $add = function (string $tablename, xmldb_field $field) use ($dbman): void {
            $table = new xmldb_table($tablename);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        };
        $add('contribution', new xmldb_field(
            'reviewweight',
            XMLDB_TYPE_NUMBER,
            '5, 2',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'timemodified'
        ));
        $add('contribution', new xmldb_field(
            'showdistribution',
            XMLDB_TYPE_INTEGER,
            '2',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'reviewweight'
        ));
        $add('contribution_round', new xmldb_field(
            'justifyprivate',
            XMLDB_TYPE_INTEGER,
            '2',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'subnet'
        ));
        $add('contribution_round', new xmldb_field(
            'feedbackmin',
            XMLDB_TYPE_INTEGER,
            '4',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'justifyprivate'
        ));
        $add('contribution_round', new xmldb_field(
            'feedbackseed',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'feedbackmin'
        ));
        $add('contribution_round', new xmldb_field(
            'nominations',
            XMLDB_TYPE_INTEGER,
            '2',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'feedbackseed'
        ));
        $add('contribution_submission', new xmldb_field(
            'flatreason',
            XMLDB_TYPE_TEXT,
            null,
            null,
            null,
            null,
            null,
            'qualityflags'
        ));
        $add('contribution_rating', new xmldb_field('proposal', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'feedback'));
        $add('contribution_rating', new xmldb_field(
            'proposalreason',
            XMLDB_TYPE_TEXT,
            null,
            null,
            null,
            null,
            null,
            'proposal'
        ));
        $add('contribution_flag', new xmldb_field(
            'clusterid',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'actions'
        ));
        $add('contribution_flag', new xmldb_field(
            'clustersize',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'clusterid'
        ));
        $add('contribution_override', new xmldb_field(
            'decisionid',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'timedecided'
        ));
        foreach (['contribution_flag' => 'clusterid', 'contribution_override' => 'decisionid'] as $tablename => $column) {
            $table = new xmldb_table($tablename);
            $index = new xmldb_index($column, XMLDB_INDEX_NOTUNIQUE, [$column]);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        $table = new xmldb_table('contribution_question');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('text', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('anchors', XMLDB_TYPE_TEXT);
            $table->add_field('weight', XMLDB_TYPE_NUMBER, '6, 3', null, XMLDB_NOTNULL, null, '1');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
            $table->add_index('round-sortorder', XMLDB_INDEX_NOTUNIQUE, ['roundid', 'sortorder']);
            $dbman->create_table($table);
        }
        $table = new xmldb_table('contribution_answer');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('submissionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('allocationid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('questionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('level', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('submissionid', XMLDB_KEY_FOREIGN, ['submissionid'], 'contribution_submission', ['id']);
            $table->add_key('allocationid', XMLDB_KEY_FOREIGN, ['allocationid'], 'contribution_allocation', ['id']);
            $table->add_key('questionid', XMLDB_KEY_FOREIGN, ['questionid'], 'contribution_question', ['id']);
            $table->add_index('submission-allocation-question', XMLDB_INDEX_UNIQUE, ['submissionid', 'allocationid',
                'questionid']);
            $dbman->create_table($table);
        }
        $table = new xmldb_table('contribution_nomination');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('submissionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('kind', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('rateeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('submissionid', XMLDB_KEY_FOREIGN, ['submissionid'], 'contribution_submission', ['id']);
            $table->add_index('submission-kind', XMLDB_INDEX_UNIQUE, ['submissionid', 'kind']);
            $table->add_index('rateeid', XMLDB_INDEX_NOTUNIQUE, ['rateeid']);
            $dbman->create_table($table);
        }
        $table = new xmldb_table('contribution_decision');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('kind', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('members', XMLDB_TYPE_TEXT);
            $table->add_field('flags', XMLDB_TYPE_TEXT);
            $table->add_field('params', XMLDB_TYPE_TEXT);
            $table->add_field('note', XMLDB_TYPE_TEXT);
            $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'applied');
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('undoneby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timeundone', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $dbman->create_table($table);
        }

        // The points method's rules: each stored configuration keeps its meaning.
        $site = get_config('contributionrank_points');
        $legacy = [
            'total' => isset($site->total) && is_numeric($site->total) ? (int)$site->total : 100,
            'mingap' => isset($site->mingap) && is_numeric($site->mingap) ? (int)$site->mingap : 1,
            'allowequal' => !empty($site->allowequal) ? 1 : 0,
        ];
        $rows = $DB->get_recordset('contribution_round', ['rankmethod' => 'points'], 'id', 'id, rankconfig');
        foreach ($rows as $row) {
            $config = json_decode((string)$row->rankconfig, true);
            $config = is_array($config) ? $config : [];
            if (array_key_exists('equalrule', $config)) {
                continue;
            }
            $config += $legacy;
            // In the order the method writes its settings.
            $new = [
                'total' => (int)$config['total'],
                'equalrule' => !empty($config['allowequal']) ? 'allowed' : 'noties',
                'mingap' => (int)$config['mingap'],
                'minspread' => 0,
                'nearequal' => 5,
                'confirmflat' => 0,
            ];
            $DB->set_field('contribution_round', 'rankconfig', json_encode($new), ['id' => $row->id]);
        }
        $rows->close();
        // A site that locked "equal points" keeps its locked choice as the new rule; otherwise new rounds take the
        // frozen default "ties allowed, but not everyone equal".
        if (!empty($site->allowequal_locked)) {
            set_config('equalrule', !empty($site->allowequal) ? 'allowed' : 'noties', 'contributionrank_points');
            set_config('equalrule_locked', 1, 'contributionrank_points');
        }
        upgrade_mod_savepoint(true, 2026121001, 'contribution');
    }

    if ($oldversion < 2026121002) {
        // Plain database calls.
        $table = new xmldb_table('contribution');
        $fields = [
            new xmldb_field('reviewpool', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'team', 'showdistribution'),
            new xmldb_field('reviewmin', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '3', 'reviewpool'),
            new xmldb_field('reviewsdk', XMLDB_TYPE_NUMBER, '5, 2', null, XMLDB_NOTNULL, null, '1', 'reviewmin'),
            new xmldb_field('reviewfloor', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'reviewsdk'),
            new xmldb_field('reviewfloormark', XMLDB_TYPE_NUMBER, '10, 5', null, XMLDB_NOTNULL, null, '0', 'reviewfloor'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_mod_savepoint(true, 2026121002, 'contribution');
    }

    if ($oldversion < 2026121003) {
        // Release 1.0.3, part B, the acceptance reviews' fixes: each round's switch "Used for the review mark", on for
        // every round (only cross-team rounds have reviews), which keeps every review mark as it was.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('reviewmark', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'nominations');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The favour check measures in shares of an equal share, without the rater's own spread: its old threshold
        // goes, and a least difference still at its old default takes the new one.
        unset_config('integrity_favour_min', 'mod_contribution');
        if ((string)get_config('mod_contribution', 'integrity_favour_residual') === '0.15') {
            set_config('integrity_favour_residual', 0.4, 'mod_contribution');
        }
        upgrade_mod_savepoint(true, 2026121003, 'contribution');
    }

    if ($oldversion < 2026121004) {
        // Release 1.0.3, part B, the second fixes: the comment texts each person was shown at the round's last release,
        // kept per rating, so a comment edited or written after the release waits for the next one while the shown text
        // stays.
        $table = new xmldb_table('contribution_rating');
        $field = new xmldb_field('showntext', XMLDB_TYPE_TEXT, null, null, null, null, null, 'proposalreason');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $rows = $DB->get_recordset_sql(
            "SELECT rt.id, rt.justification, rt.feedback
               FROM {contribution_rating} rt
               JOIN {contribution_submission} s ON s.id = rt.submissionid
               JOIN {contribution_round} r ON r.id = s.roundid
              WHERE r.status = :released AND r.feedbackseed > 0 AND r.releasedtime > 0 AND rt.criterionid = 0
                    AND s.status IN ('submitted', 'late') AND s.timesubmitted <= r.releasedtime"
            . " AND rt.showntext IS NULL",
            ['released' => 'released']
        );
        foreach ($rows as $row) {
            $DB->set_field('contribution_rating', 'showntext', json_encode(['justification' => (string)$row->justification,
                'feedback' => (string)$row->feedback], JSON_UNESCAPED_UNICODE), ['id' => $row->id]);
        }
        $rows->close();
        upgrade_mod_savepoint(true, 2026121004, 'contribution');
    }

    if ($oldversion < 2026122200) {
        // Release 1.0.5.
        $table = new xmldb_table('contribution_round');
        $field = new xmldb_field('salt', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'reviewmark');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The minimum number of raters counts only those who really submitted, in every round but the ones whose
        // results students have seen: released now, or once and withdrawn since (the seed of the consolidated feedback
        // and the texts kept at a release stay, since release 1.0.3).
        $field = new xmldb_field('minreal', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1', 'salt');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $DB->execute(
                "UPDATE {contribution_round}
                    SET minreal = 0
                  WHERE status = 'released' OR releasedtime > 0 OR feedbackseed <> 0
                        OR id IN (SELECT rs.roundid FROM {contribution_result} rs WHERE rs.state IN ('released', 'adjudicated'))
                        OR id IN (SELECT s.roundid
                                    FROM {contribution_submission} s
                                    JOIN {contribution_rating} rt ON rt.submissionid = s.id
                                   WHERE rt.showntext IS NOT NULL)"
            );
        }
        // The raters who really submitted, empty for the results stored before (worked out when it is needed).
        $table = new xmldb_table('contribution_result');
        $field = new xmldb_field('nreal', XMLDB_TYPE_INTEGER, '4', null, null, null, null, 'pending');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The hold at release, off for every activity, and the teams it holds.
        $table = new xmldb_table('contribution');
        $field = new xmldb_field('holdflagged', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'reviewfloormark');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('contribution_hold');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('contributionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('contributionid', XMLDB_KEY_FOREIGN, ['contributionid'], 'contribution', ['id']);
            $table->add_key('roundid', XMLDB_KEY_FOREIGN, ['roundid'], 'contribution_round', ['id']);
            $table->add_key('groupid', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
            $table->add_index('round-group', XMLDB_INDEX_UNIQUE, ['roundid', 'groupid']);
            $dbman->create_table($table);
        }
        // A stored configuration that names a scale's steps and no rule means level ratings are allowed, one that names
        // a minimum spread and not of what means one of the total.
        foreach (['scale' => ['steps', 5, []], 'points' => ['minspread', 0, ['allowequal']]] as $name => $of) {
            [$key, $shipped, $older] = $of;
            $site = get_config('contributionrank_' . $name, $key);
            $rows = $DB->get_recordset('contribution_round', ['rankmethod' => $name], 'id', 'id, rankconfig');
            foreach ($rows as $row) {
                $config = json_decode((string)$row->rankconfig, true);
                $config = is_array($config) ? $config : [];
                if (!array_intersect_key($config, array_flip(array_merge([$key], $older)))) {
                    $config[$key] = is_numeric($site) ? (int)$site : $shipped;
                    $DB->set_field('contribution_round', 'rankconfig', json_encode($config), ['id' => $row->id]);
                }
            }
            $rows->close();
        }
        // New points rounds start with a small minimum spread of an equal share.
        $spread = get_config('contributionrank_points', 'minspread');
        $locked = !empty(get_config('contributionrank_points', 'minspread_locked'));
        if (get_config('contributionrank_points', 'minspreadof') === false) {
            if (!$locked && ($spread === false || (string)$spread === '' || (float)$spread == 0)) {
                set_config('minspread', 30, 'contributionrank_points');
                set_config('minspreadof', 'share', 'contributionrank_points');
            } else {
                set_config('minspreadof', 'total', 'contributionrank_points');
            }
        }
        // The three recommended set-ups join the templates the plugin ships.
        \mod_contribution\local\templates\shipped::install();

        upgrade_mod_savepoint(true, 2026122200, 'contribution');
    }

    return true;
}
