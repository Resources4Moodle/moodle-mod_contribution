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

namespace mod_contribution\local;

use mod_contribution\calc\registry as calculators;
use mod_contribution\local\calculation\team_grades;
use stdClass;

/**
 * Activity-wide settings: allowed values, defaults, normalisation and validation (Section 5.1).
 *
 * The activity form and the add/update callbacks both go through this class, so the rules hold
 * whatever path the data takes (form, web service, generator, restore).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity_settings {
    /** @var string Team grade entered in this activity. */
    const TEAMGRADE_MANUAL = 'manual';
    /** @var string Team grade: the median of the team's grades in a linked activity (local\calculation\team_grades). */
    const TEAMGRADE_ASSIGN = 'assign';

    /** @var string Lead flags set by hand in the activity. */
    const LEADS_MANUAL = 'manual';
    /** @var string Lead flags copied from a course role. */
    const LEADS_ROLE = 'role';

    /** @var string Results released round by round. */
    const RELEASE_PERROUND = 'perround';
    /** @var string All results released at the final release. */
    const RELEASE_FINAL = 'final';

    /** @var string[] Participation policy presets (Section 9.2); 'custom' once a round field is edited. */
    const POLICY_PRESETS = ['gentle', 'standard', 'strict', 'custom'];

    /** @var string Default participation policy (D6). */
    const POLICY_DEFAULT = 'standard';

    /** @var string Default calculator subplugin. */
    const CALCULATOR_DEFAULT = 'webpa';

    /** @var float Default minimum contribution factor. */
    const FACTOR_MIN_DEFAULT = 0.85;
    /**
     * @var float Default maximum contribution factor, and the shipped site default for new activities (SPEC 23.2, the
     *     owner's A2 as corrected on 10 December 2026, R103-B-04): 1.15 as in 1.0.2, so new activities behave as before.
     */
    const FACTOR_MAX_DEFAULT = 1.15;
    /** @var float Default total penalty cap, percent of the contribution grade. */
    const PENALTY_CAP_DEFAULT = 30.0;
    /** @var float Default review threshold: a combined factor before the limits below it is flagged (M4.1). */
    const REVIEWBELOW_DEFAULT = 0.75;
    /** @var int The most days a released result may wait before it can be adjudicated (M4.1). */
    const APPEALDAYS_MAX = 365;

    /** @var string[] What a rater who does not submit counts as: left out (the default) or equal shares. */
    const MISSINGRATER = ['leaveout', 'equal'];

    /**
     * @var string[] How the results page shows a student's position in a round (Section 12.4): not at all, as a
     *     band (top third, middle, bottom third; the default) or as the exact rank with the relative score.
     */
    const POSITIONSHOW = ['band', 'rank', 'off'];
    /** @var string[] The results page's sections a teacher turns on or off, each on by default (Section 12.4). */
    const RESULTS_SECTIONS = ['showbreakdown', 'show360'];

    /** @var string[] The activity's own completion rules (Section 15.1), as stored in its columns, in their order. */
    const COMPLETION_RULES = ['completionsubmitall', 'completionontime', 'completionstatement', 'completionack'];

    /**
     * @var string[] The settings that change how results are worked out. Once results are released, saving a
     *     change to one of them asks for confirmation, then every result is worked out again and students whose
     *     released grade changes are told (DECISIONS M5.1-02, audit item #2).
     */
    const CALCULATION_FIELDS = ['teamgrouping', 'teamgradesource', 'linkedcmid', 'grade', 'calculator', 'calcformula',
        'calcconfig', 'missingrater', 'factorcapmin', 'factorcapmax', 'gradefloor', 'totalpenaltycap', 'reviewweight', 'reviewpool',
        'reviewmin', 'reviewsdk', 'reviewfloor', 'reviewfloormark'];

    /**
     * @var array The activity form's fields that have a site default (QA-01), with their shipped values, as the
     *     round's fields have theirs (round\round_settings::SITE_DEFAULTS). Each is a setting "activity_<field>" of
     *     the plugin with the flags "Locked" and "Advanced", except policypreset (Advanced only: a round's own
     *     participation fields can make an activity's policy "custom", so it cannot be locked) and finalreleasedays,
     *     which is no form field: it places the default final release date of a new activity.
     */
    const SITE_DEFAULTS = [
        'teamgradesource' => self::TEAMGRADE_MANUAL,
        'calculator' => self::CALCULATOR_DEFAULT,
        'missingrater' => 'leaveout',
        'factorcapmin' => self::FACTOR_MIN_DEFAULT,
        'factorcapmax' => self::FACTOR_MAX_DEFAULT,
        'gradefloor' => 0.0,
        'reviewbelow' => self::REVIEWBELOW_DEFAULT,
        'policypreset' => self::POLICY_DEFAULT,
        'totalpenaltycap' => self::PENALTY_CAP_DEFAULT,
        'releasemode' => self::RELEASE_PERROUND,
        'appealdays' => 7,
        'showbreakdown' => 1,
        'positionshow' => 'band',
        'show360' => 1,
        'askack' => 0,
        'finalreleasedays' => 28,
    ];

    /** @var string[] The site defaults that carry no "Locked" flag (see SITE_DEFAULTS). */
    const NOT_LOCKABLE = ['policypreset', 'finalreleasedays'];

    /** @var array The limits [lowest, highest] of the number fields' site values. */
    const SITE_LIMITS = [
        'factorcapmin' => [0, 0.99],
        'factorcapmax' => [1, 10],
        'gradefloor' => [0, 100],
        'reviewbelow' => [0, 1],
        'totalpenaltycap' => [0, 100],
        'appealdays' => [0, self::APPEALDAYS_MAX],
        'finalreleasedays' => [1, 3650],
    ];

    /**
     * The name of the plugin setting that holds a field's site default.
     *
     * @param string $field A key of SITE_DEFAULTS.
     * @return string
     */
    public static function setting_name(string $field): string {
        return 'activity_' . $field;
    }

    /**
     * A site default of the activity form and its flags, as round_settings::site_default() gives a round's.
     *
     * @param string $field A key of SITE_DEFAULTS.
     * @return stdClass {value, locked, advanced}
     */
    public static function site_default(string $field): stdClass {
        $config = get_config('mod_contribution');
        $name = self::setting_name($field);
        $shipped = self::SITE_DEFAULTS[$field] ?? null;
        $value = $config->$name ?? $shipped;
        // The setting is stored as text: the value takes the shipped value's type (a number stays a number).
        if (is_float($shipped) && is_numeric($value)) {
            $value = (float)$value;
        } else if (is_int($shipped) && is_numeric($value)) {
            $value = (int)$value;
        }
        return (object)[
            'value' => $value,
            'locked' => !in_array($field, self::NOT_LOCKABLE, true) && !empty($config->{$name . '_locked'}),
            'advanced' => !empty($config->{$name . '_adv'}),
        ];
    }

    /**
     * Whether the site locked a field of the activity form to its default.
     *
     * @param string $field The field.
     * @return bool
     */
    public static function is_locked(string $field): bool {
        return array_key_exists($field, self::SITE_DEFAULTS) && self::site_default($field)->locked;
    }

    /**
     * The activity form's fields the site locks, with their locked values: a new activity takes them, an existing one
     * keeps its own, whatever sends the data (QA-01).
     *
     * @return array Field => value.
     */
    public static function locked_values(): array {
        $out = [];
        foreach (array_keys(self::SITE_DEFAULTS) as $field) {
            if (self::is_locked($field)) {
                $out[$field] = self::site_default($field)->value;
            }
        }
        return $out;
    }

    /**
     * The default final release date of a new activity: today's midnight plus the site's days, plus a day, less a
     * minute (the end of the last day).
     *
     * @param int|null $now The time.
     * @return int
     */
    public static function default_final_release(?int $now = null): int {
        $days = (int)self::site_default('finalreleasedays')->value;
        [$min, $max] = self::SITE_LIMITS['finalreleasedays'];
        $days = $days < $min || $days > $max ? self::SITE_DEFAULTS['finalreleasedays'] : $days;
        return usergetmidnight($now ?? time()) + ($days + 1) * DAYSECS - MINSECS;
    }

    /**
     * Applies the locked fields to activity data where the data is written (QA-01): a new activity takes the site's
     * values, an existing one keeps its stored values, whatever sends the data (the form, a template, the command
     * line, a web service).
     *
     * @param stdClass $data The activity data; changed in place.
     * @param stdClass|null $stored The stored activity when updating, or null for a new one.
     * @return void
     */
    public static function apply_locks(stdClass $data, ?stdClass $stored = null): void {
        foreach (self::locked_values() as $field => $value) {
            if ($stored) {
                if (property_exists($stored, $field)) {
                    $data->$field = $stored->$field;
                }
            } else {
                $data->$field = $value;
            }
        }
    }

    /**
     * Whether an activity has results that students see (released or adjudicated).
     *
     * @param int $instanceid The activity.
     * @return bool
     */
    public static function has_released_results(int $instanceid): bool {
        global $DB;
        if (!$instanceid) {
            return false;
        }
        [$in, $params] = $DB->get_in_or_equal(calculation\result_store::VISIBLE, SQL_PARAMS_NAMED);
        $params['c'] = $instanceid;
        return $DB->record_exists_select('contribution_result', "contributionid = :c AND state $in", $params);
    }

    /**
     * The calculation settings a form submission changes, compared with the stored activity (CALCULATION_FIELDS).
     *
     * @param array $data Submitted values.
     * @param stdClass $stored The activity as stored.
     * @return string[] The fields that change.
     */
    public static function changed_calculation_fields(array $data, stdClass $stored): array {
        $new = (object)$data;
        self::normalise($new);
        $changed = [];
        foreach (self::CALCULATION_FIELDS as $field) {
            if (!property_exists($new, $field) && !array_key_exists($field, $data)) {
                continue;
            }
            $a = $stored->$field ?? null;
            $b = $new->$field ?? null;
            if ($field === 'calcconfig') {
                // The calculator's settings as JSON: the same settings in another key order are the same.
                $same = json_decode((string)$a, true) == json_decode((string)$b, true);
            } else if (is_numeric($a) && is_numeric($b)) {
                $same = abs((float)$a - (float)$b) < 0.000005;
            } else {
                $same = (string)$a === (string)$b;
            }
            if (!$same) {
                $changed[] = $field;
            }
        }
        return $changed;
    }

    /**
     * Brings submitted settings into the shape the contribution table expects.
     *
     * Clears values that do not apply to the chosen options, so stale ids are never stored.
     *
     * @param stdClass $data Activity data; changed in place.
     * @return void
     */
    public static function normalise(stdClass $data): void {
        if (empty($data->teamgradesource) || !in_array($data->teamgradesource, team_grades::SOURCES, true)) {
            $data->teamgradesource = self::TEAMGRADE_MANUAL;
        }
        if (team_grades::is_linked($data->teamgradesource)) {
            $data->linkedcmid = empty($data->linkedcmid) ? null : (int)$data->linkedcmid;
        } else {
            $data->linkedcmid = null;
        }

        if (empty($data->leadsource) || $data->leadsource !== self::LEADS_ROLE) {
            $data->leadsource = self::LEADS_MANUAL;
            $data->leadroleid = null;
        } else {
            $data->leadroleid = empty($data->leadroleid) ? null : (int)$data->leadroleid;
        }

        if (empty($data->releasemode) || !in_array($data->releasemode, [self::RELEASE_PERROUND, self::RELEASE_FINAL])) {
            $data->releasemode = self::RELEASE_PERROUND;
        }
        if (empty($data->policypreset) || !in_array($data->policypreset, self::POLICY_PRESETS)) {
            $data->policypreset = self::POLICY_DEFAULT;
        }
        if (empty($data->calculator) || !calculators::exists((string)$data->calculator)) {
            $data->calculator = self::CALCULATOR_DEFAULT;
        }
        // The calculator's settings, from the form's fields or as given (calcconfig, JSON or an array).
        foreach (calculators::get((string)$data->calculator)->to_record((array)$data) as $field => $value) {
            $data->$field = $value;
        }
        // A rater who does not submit is left out (Section 10.1) unless the teacher chose to count them as
        // having given equal shares (open item M4-OI-1).
        if (empty($data->missingrater) || !in_array($data->missingrater, self::MISSINGRATER, true)) {
            $data->missingrater = self::MISSINGRATER[0];
        }
        foreach (['calcformula', 'calcconfig'] as $field) {
            if (isset($data->$field) && trim((string)$data->$field) === '') {
                $data->$field = null;
            }
        }
        foreach (self::COMPLETION_RULES as $field) {
            $data->$field = empty($data->$field) ? 0 : 1;
        }
        // The rule "on time" sharpens "submit every round" (DECISIONS M4-24): without it, it means nothing.
        $data->completionontime = $data->completionsubmitall ? $data->completionontime : 0;

        $data->teamgrouping = empty($data->teamgrouping) ? 0 : (int)$data->teamgrouping;

        // Number fields are NOT NULL; an emptied form field arrives as null or ''. The grade to pass
        // is not among them: core keeps it on the grade item (finding C3).
        $numbers = [
            'factorcapmin' => self::FACTOR_MIN_DEFAULT,
            'factorcapmax' => self::FACTOR_MAX_DEFAULT,
            'gradefloor' => 0.0,
            'totalpenaltycap' => self::PENALTY_CAP_DEFAULT,
            'reviewbelow' => self::REVIEWBELOW_DEFAULT,
        ];
        foreach ($numbers as $field => $default) {
            $data->$field = (!isset($data->$field) || $data->$field === '') ? $default : (float)$data->$field;
        }
        $data->appealdays = max(0, min(self::APPEALDAYS_MAX, (int)($data->appealdays ?? 0)));

        // The results page's sections (Section 12.4): on unless turned off; the position as a band by default.
        foreach (self::RESULTS_SECTIONS as $field) {
            $data->$field = (!isset($data->$field) || !empty($data->$field)) ? 1 : 0;
        }
        if (!in_array($data->positionshow ?? null, self::POSITIONSHOW, true)) {
            $data->positionshow = self::POSITIONSHOW[0];
        }
        // The acknowledgement (12.4 item 5, M7): off unless the teacher asks for it; its completion rule needs it on.
        $data->askack = empty($data->askack) ? 0 : 1;
        $data->completionack = $data->askack ? $data->completionack : 0;
        // The review weighting (SPEC 23.9) from 0 to 100 per cent, 0 when not given; the students' distribution (23.10)
        // off unless asked for.
        $data->reviewweight = max(0.0, min(100.0, (float)($data->reviewweight ?? 0)));
        $data->showdistribution = empty($data->showdistribution) ? 0 : 1;
        // The review mark's settings (RB-11b, calculation\review_mark): the shipped values for anything not given.
        $data->reviewpool = in_array($data->reviewpool ?? '', calculation\review_mark::POOLS, true) ? $data->reviewpool
            : calculation\review_mark::POOL_TEAM;
        $review = calculation\review_mark::class;
        $data->reviewmin = max(1, min($review::MIN_MAX, (int)($data->reviewmin ?? $review::MIN_DEFAULT)));
        $data->reviewsdk = max(0.0, min($review::K_MAX, (float)($data->reviewsdk ?? $review::K_DEFAULT)));
        $data->reviewfloor = empty($data->reviewfloor) ? 0 : 1;
        $data->reviewfloormark = $data->reviewfloor ? max(0.0, (float)($data->reviewfloormark ?? 0)) : 0.0;
    }

    /**
     * Checks activity settings (Section 5.1, Validation).
     *
     * @param array $data Submitted values, as the form passes them to validation().
     * @param int $courseid The course the activity belongs to.
     * @param int $instanceid The instance id when editing, 0 when adding.
     * @return array Errors keyed by form element name; empty when the settings are valid.
     */
    public static function validate(array $data, int $courseid, int $instanceid = 0): array {
        global $DB;
        $errors = [];

        // The team grouping has no default: a grouping of this course must be chosen (C6, D13).
        $grouping = (int)($data['teamgrouping'] ?? 0);
        if (!$grouping || !$DB->record_exists('groupings', ['id' => $grouping, 'courseid' => $courseid])) {
            $errors['teamgrouping'] = get_string('err_teamgrouping_required', 'mod_contribution');
        }

        $min = (float)($data['factorcapmin'] ?? self::FACTOR_MIN_DEFAULT);
        $max = (float)($data['factorcapmax'] ?? self::FACTOR_MAX_DEFAULT);
        if ($min < 0 || $min > 1) {
            $errors['factorcapmin'] = get_string('err_factorcapmin', 'mod_contribution');
        }
        if ($max < 1 || $max > 10) {
            $errors['factorcapmax'] = get_string('err_factorcapmax', 'mod_contribution');
        } else if (!isset($errors['factorcapmin']) && $min >= $max) {
            // Equal limits would give everyone the same factor; reversed ones are a typing slip (D30).
            $errors['factorcapmax'] = get_string('err_factorlimits', 'mod_contribution');
        }

        foreach (['gradefloor', 'totalpenaltycap', 'reviewweight'] as $field) {
            $value = (float)($data[$field] ?? 0);
            if ($value < 0 || $value > 100) {
                $errors[$field] = get_string('err_percent', 'mod_contribution');
            }
        }
        // The review mark (RB-11b): a minimum of reviews from 1, a weight of the spread from 0 to K_MAX, and with the floor
        // on, the teacher's floor mark, from 0 to the maximum grade.
        $review = calculation\review_mark::class;
        $reviewmin = $data['reviewmin'] ?? $review::MIN_DEFAULT;
        if (!is_numeric($reviewmin) || (int)$reviewmin != $reviewmin || $reviewmin < 1 || $reviewmin > $review::MIN_MAX) {
            $errors['reviewmin'] = get_string('err_reviewmin', 'mod_contribution', $review::MIN_MAX);
        }
        $reviewsdk = $data['reviewsdk'] ?? $review::K_DEFAULT;
        if (!is_numeric($reviewsdk) || $reviewsdk < 0 || $reviewsdk > $review::K_MAX) {
            $errors['reviewsdk'] = get_string('err_reviewsdk', 'mod_contribution', format_float($review::K_MAX, -1));
        }
        if (!empty($data['reviewfloor'])) {
            $grademax = (float)($data['grade'] ?? 100);
            $floormark = $data['reviewfloormark'] ?? '';
            if (!is_numeric($floormark) || $floormark < 0 || ($grademax > 0 && $floormark > $grademax)) {
                $most = format_float(max(0, $grademax), -1);
                $errors['reviewfloormark'] = get_string('err_reviewfloormark', 'mod_contribution', $most);
            }
        }
        // The class pool compares people of teams of different sizes: only rounds that rate each person on their own
        // (R103-B-36).
        if (($data['reviewpool'] ?? '') === $review::POOL_CLASS && $instanceid) {
            $lists = $review::class_pool_refusals(round\round_manager::get_rounds($instanceid));
            if ($lists) {
                $errors['reviewpool'] = get_string('err_reviewpool_class', 'mod_contribution', implode(', ', array_map(
                    fn($name) => format_string($name),
                    $lists
                )));
            }
        }
        $reviewbelow = (float)($data['reviewbelow'] ?? self::REVIEWBELOW_DEFAULT);
        if ($reviewbelow < 0 || $reviewbelow > 1) {
            $errors['reviewbelow'] = get_string('err_reviewbelow', 'mod_contribution');
        }
        $appealdays = $data['appealdays'] ?? 0;
        if (!is_numeric($appealdays) || (int)$appealdays != $appealdays || $appealdays < 0 || $appealdays > self::APPEALDAYS_MAX) {
            $errors['appealdays'] = get_string('err_appealdays', 'mod_contribution');
        }
        if (isset($data['positionshow']) && !in_array($data['positionshow'], self::POSITIONSHOW, true)) {
            $errors['positionshow'] = get_string('err_positionshow', 'mod_contribution');
        }

        if (team_grades::is_linked((string)($data['teamgradesource'] ?? ''))) {
            if (empty($data['linkedcmid'])) {
                $errors['linkedcmid'] = get_string('err_linkedcmid_required', 'mod_contribution');
            } else if (!array_key_exists((int)$data['linkedcmid'], gradebook::graded_activities($courseid))) {
                $errors['linkedcmid'] = get_string('err_linkedcmid_nogrades', 'mod_contribution');
            }
        }

        // The calculator checks its own settings; a formula may name the variables of the activity's rounds.
        $calculator = (string)($data['calculator'] ?? self::CALCULATOR_DEFAULT);
        if (!calculators::exists($calculator)) {
            $errors['calculator'] = get_string('err_unknowncalculator', 'mod_contribution', s($calculator));
        } else {
            $varnames = $instanceid ? $DB->get_fieldset_select(
                'contribution_round',
                'varname',
                'contributionid = ?',
                [$instanceid]
            ) : [];
            $errors += calculators::get($calculator)->validate($data, $varnames);
            // A formula that names no factor would ignore the factor caps of the activity's rounds (audit item #5).
            $probe = (object)['calculator' => $calculator, 'calcformula' => (string)($data['calcformula'] ?? '')];
            if (
                $instanceid && !isset($errors['calcformula']) && !round\round_settings::calculation_uses_factor($probe)
                    && $DB->record_exists_select('contribution_round', 'contributionid = ? AND capfactor > 0', [$instanceid])
            ) {
                $errors['calcformula'] = get_string('err_formula_nofactor', 'mod_contribution');
            }
        }
        if (isset($data['missingrater']) && !in_array($data['missingrater'], self::MISSINGRATER, true)) {
            $errors['missingrater'] = get_string('err_rank_option', 'mod_contribution');
        }

        if (($data['leadsource'] ?? '') === self::LEADS_ROLE && empty($data['leadroleid'])) {
            $errors['leadroleid'] = get_string('err_leadroleid_required', 'mod_contribution');
        }

        if (empty($data['hardreleasedate'])) {
            $errors['hardreleasedate'] = get_string('err_hardreleasedate_required', 'mod_contribution');
        } else if (!$instanceid && (int)$data['hardreleasedate'] < time()) {
            // A new activity with a final release date in the past would open every gate at once and give its
            // rounds dates they cannot have (audit item #10).
            $errors['hardreleasedate'] = get_string('err_hardreleasedate_past', 'mod_contribution');
        } else if ($instanceid) {
            // The latest cut-off of the enabled rounds, as the same form's section "Round dates" sets it (SPEC 22.5), and
            // of their overrides (22.1: no override's cut-off after the final release date).
            $latest = 0;
            foreach ($DB->get_records('contribution_round', ['contributionid' => $instanceid, 'enabled' => 1]) as $round) {
                $element = round_dates::element('cutoff', (int)$round->id);
                $latest = max($latest, isset($data[$element]) ? (int)$data[$element] : (int)$round->timecutoff);
            }
            $latest = max($latest, (int)$DB->get_field_sql(
                'SELECT MAX(o.timecutoff)
                   FROM {contribution_dateoverride} o
                   JOIN {contribution_round} r ON r.id = o.roundid
                  WHERE r.contributionid = ? AND r.enabled = 1',
                [$instanceid]
            ));
            if ($latest && (int)$data['hardreleasedate'] < $latest) {
                $errors['hardreleasedate'] = get_string(
                    'err_hardreleasedate_beforecutoff',
                    'mod_contribution',
                    userdate($latest)
                );
            }
        }

        $stored = $instanceid ? $DB->get_record('contribution', ['id' => $instanceid]) : null;
        if ($stored) {
            $errors += self::validate_changes($data, $stored);
        }
        return $errors;
    }

    /**
     * Checks the changes an edit makes to a running activity (M5.1): the release mode stays while results are
     * released (audit item #1); the team grouping stays while a round that takes its teams from it is open (#2,
     * the lock of M2-10 carried over to the activity); and once results are released a change to a calculation
     * setting needs the confirmation tick (DECISIONS M5.1-02).
     *
     * @param array $data Submitted values.
     * @param stdClass $stored The activity as stored.
     * @return array Errors keyed by form element name.
     */
    public static function validate_changes(array $data, stdClass $stored): array {
        global $DB;
        $errors = [];
        $released = $DB->record_exists('contribution_round', ['contributionid' => $stored->id, 'status' => 'released']);
        if (isset($data['releasemode']) && $data['releasemode'] !== $stored->releasemode && $released) {
            $errors['releasemode'] = get_string('err_releasemode_released', 'mod_contribution');
        }
        $grouping = (int)($data['teamgrouping'] ?? $stored->teamgrouping);
        if (
            $grouping !== (int)$stored->teamgrouping
                && $DB->record_exists('contribution_round', ['contributionid' => $stored->id, 'status' => 'open',
                    'groupingid' => 0])
        ) {
            $errors['teamgrouping'] = get_string('err_teamgrouping_open', 'mod_contribution');
        }
        if (
            empty($data['confirmrecalculate']) && self::has_released_results((int)$stored->id)
                && self::changed_calculation_fields($data, $stored)
        ) {
            $errors['confirmrecalculate'] = get_string('err_confirmrecalculate', 'mod_contribution');
        }
        return $errors;
    }
}
