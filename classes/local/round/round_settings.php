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

namespace mod_contribution\local\round;

use mod_contribution\local\participation\policy;
use mod_contribution\rank\registry as methods;
use mod_contribution\local\rating\alias_manager;
use mod_contribution\local\rating\anonymity;
use stdClass;

/**
 * Round fields: allowed values, defaults (site, type, policy), locks and validation.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class round_settings {
    /** @var string[] Editing after submission. */
    const EDITAFTER = ['locked', 'untildue', 'untilcutoff'];
    /** @var string[] Anonymity levels. */
    const ANONYMITY = ['visible', 'anon_students', 'anon_all'];

    /**
     * @var string[] Who sees the comments about a person: shown without the rater's name (the default), not shown, or
     *     shown with the rater's name.
     */
    const COMMENTVISIBILITY = ['anonymous', 'hidden', 'named'];

    /** @var string[] The same values from the least strict: a round that has opened may only move on in this list. */
    const COMMENTSTRICTNESS = ['named', 'anonymous', 'hidden'];

    /**
     * @var int The fewest raters who submitted behind a number a student is shown where raters are hidden.
     */
    const MINRATERS_HIDDEN = 2;

    /** @var array The two fields of the minimum number of raters. */
    const LEAST_RATERS = ['minraters' => true, 'minraterspct' => true];

    /** @var string[] The values the site default may take: never with the rater's name. */
    const COMMENTVISIBILITY_SITE = ['anonymous', 'hidden'];
    /** @var string[] Justification rules. */
    const JUSTIFY = ['none', 'extremes', 'all'];
    /** @var string[] Structured feedback prompts. */
    const PROMPTS = ['strength', 'improve', 'startstopcontinue', 'freetext'];
    /** @var string[] What opens a round. */
    const OPENTRIGGERS = ['date', 'afterround', 'aftercmdue'];
    /** @var string[] Late penalty types. */
    const LATETYPES = ['none', 'perhour', 'perday'];
    /** @var string[] Missed penalty types. */
    const MISSEDTYPES = ['none', 'fixedpts', 'percent', 'proportional'];
    /** @var string[] Quality check modes. */
    const QUALITYMODES = ['flag', 'partial', 'asmissed'];
    /** @var string[] Fallbacks when a person has too few raters. */
    const FALLBACKS = ['otherrounds', 'teamgrade', 'teacher'];
    /** @var string[] What happens in a round to someone who missed an earlier round. */
    const DEP_ONMISSED = ['allow', 'allowpenalty', 'block', 'excluderesults'];
    /** @var string[] What happens to someone who was late in an earlier round. */
    const DEP_ONLATE = ['allow', 'allowpenalty'];
    /** @var string[] Reminder reference points. */
    const REMINDER_RELATIVETO = ['open', 'due', 'cutoff'];
    /** @var string[] Reminder audiences. */
    const REMINDER_AUDIENCES = ['pending', 'all', 'leadspending'];

    /**
     * @var array Round fields that have a site default, with their shipped value. duedelay and cutoffdelay are not
     *     columns: they place the default due date after opening and the cut-off after the due date.
     */
    const SITE_DEFAULTS = [
        'weight' => 1,
        'rankmethod' => methods::DEFAULT,
        'allownotobserved' => 0,
        'notobservedcap' => 0,
        'editafter' => 'locked',
        'anonymity' => 'anon_students',
        'commentvisibility' => 'anonymous',
        'aliasstyle' => 'letters',
        'justify' => 'extremes',
        'justifymin' => 30,
        'prompts' => 'strength,improve',
        'allowmutual' => 0,
        'notifynewpairs' => 0,
        'askwelldone' => 0,
        'welldonemin' => 10,
        // Release 1.0.3, part B: justifications read by teachers only, the privacy minimum of the consolidated
        // feedback, the nominations of rounds rated within the team.
        'justifyprivate' => 1,
        'feedbackmin' => 2,
        'nominations' => 1,
        'duedelay' => 7 * DAYSECS,
        'cutoffdelay' => DAYSECS,
    ];

    /**
     * @var array The limits [lowest, highest] of the round's number fields, in one place: validate() refuses values
     *     outside them, a policy preset's site value outside them falls back to the shipped value, and the site settings
     *     refuse them.
     */
    const LIMITS = [
        'weight' => [0, 999.999],
        'notobservedcap' => [0, 1000],
        'justifymin' => [0, 2000],
        'welldonemin' => [0, 2000],
        'latevalue' => [0, 100],
        'latecap' => [0, 100],
        'missedvalue' => [0, 100],
        'qualitypenalty' => [0, 100],
        'minraters' => [0, 100],
        'minraterspct' => [0, 100],
        'capfactor' => [0, 10],
        'feedbackmin' => [1, 10],
    ];

    /**
     * Whether a value of a number field lies within its limits (LIMITS); fields without limits always do.
     *
     * @param string $field The field.
     * @param mixed $value The value.
     * @return bool
     */
    public static function within_limits(string $field, $value): bool {
        if (!isset(self::LIMITS[$field])) {
            return true;
        }
        if (!is_numeric($value)) {
            return false;
        }
        [$min, $max] = self::LIMITS[$field];
        return (float)$value >= $min - 0.0000001 && (float)$value <= $max + 0.0000001;
    }

    /** @var array Reminders of a new round: [relativeto, offset in seconds, audience]. */
    const DEFAULT_REMINDERS = [
        ['open', 0, 'pending'],
        ['due', -72 * HOURSECS, 'pending'],
        ['due', -24 * HOURSECS, 'pending'],
        ['due', -2 * HOURSECS, 'pending'],
        ['due', HOURSECS, 'pending'],
    ];

    /**
     * Every round field with a site default and its shipped value.
     *
     * @return array field => value
     */
    public static function site_default_fields(): array {
        return self::SITE_DEFAULTS;
    }

    /**
     * A site default and its flags.
     *
     * @param string $field A key of site_default_fields().
     * @return stdClass {value, locked, advanced}
     */
    public static function site_default(string $field): stdClass {
        $config = get_config('mod_contribution');
        $value = $config->$field ?? (self::site_default_fields()[$field] ?? null);
        return (object)[
            'value' => $value,
            'locked' => !empty($config->{$field . '_locked'}),
            'advanced' => !empty($config->{$field . '_adv'}),
        ];
    }

    /**
     * Whether the site locked a round field to its default.
     *
     * @param string $field The field.
     * @return bool
     */
    public static function is_locked(string $field): bool {
        return array_key_exists($field, self::site_default_fields()) && self::site_default($field)->locked;
    }

    /**
     * The round fields the site locks, with their locked values: a round not yet opened takes them when it is saved and
     * the dialogue shows them.
     *
     * @return array Field => value.
     */
    public static function locked_values(): array {
        $out = [];
        foreach (array_keys(self::site_default_fields()) as $field) {
            if ($field !== 'duedelay' && $field !== 'cutoffdelay' && self::is_locked($field)) {
                $out[$field] = self::site_default($field)->value;
            }
        }
        return $out;
    }

    /**
     * The values a new round starts with.
     *
     * @param stdClass $contribution The activity.
     * @param round_base $type The round's type.
     * @param int|null $now The time to plan from (now by default).
     * @return stdClass Round fields (no id, contribution, name or variable name).
     */
    public static function defaults(stdClass $contribution, round_base $type, ?int $now = null): stdClass {
        $now = $now ?? time();
        $round = new stdClass();
        $round->enabled = 1;
        $round->countsforgrade = 1;
        // A cross-team round's reviews go into the review mark unless the teacher leaves it out.
        $round->reviewmark = 1;
        $round->groupingid = 0;
        $round->rulesmode = 'preset';
        $round->opentrigger = 'date';
        $round->opentriggerref = 0;
        $round->calibration = '';
        $round->calibrationformat = FORMAT_HTML;
        $round->timerelease = 0;
        foreach (array_keys(self::SITE_DEFAULTS) as $field) {
            if ($field !== 'duedelay' && $field !== 'cutoffdelay') {
                $round->$field = self::site_default($field)->value;
            }
        }
        // Fields that do nothing yet start off.
        $round->reliabilityweight = 0;
        $round->showposition = 0;
        // A comment's rater is never named by default: a site value that would name them is not used.
        if (!in_array($round->commentvisibility, self::COMMENTVISIBILITY_SITE, true)) {
            $round->commentvisibility = self::SITE_DEFAULTS['commentvisibility'];
        }
        // The box "Couldn't observe" needs a cap of at least 1: the cap starts at 1 unless the site locks it; with a
        // cap locked below 1 the box starts off, so a new round can always be saved.
        if (!empty($round->allownotobserved) && (int)$round->notobservedcap < 1) {
            if (!self::is_locked('notobservedcap')) {
                $round->notobservedcap = 1;
            } else if (!self::is_locked('allownotobserved')) {
                $round->allownotobserved = 0;
            }
        }
        foreach ($type->get_type_defaults() as $field => $value) {
            if (!self::is_locked($field)) {
                $round->$field = $value;
            }
        }
        foreach (self::activity_policy_values($contribution) as $field => $value) {
            $round->$field = $value;
        }

        // The lead policy with the site's defaults of its penalty multipliers.
        $round->leadpolicy = policy::encode_lead_policy(policy::lead_defaults());
        if (!methods::exists((string)$round->rankmethod)) {
            $round->rankmethod = methods::DEFAULT;
        }
        if (self::hiding_errors($type, (array)$round)) {
            // The site's defaults do not go together: a new round keeps the promise and takes a method that can keep
            // it; where the site locks the method, or none is installed that can, it hides its raters from the
            // students.
            $hiding = array_key_first(self::hiding_methods());
            if ($hiding !== null && !self::is_locked('rankmethod')) {
                $round->rankmethod = $hiding;
            } else if (!self::is_locked('anonymity')) {
                $round->anonymity = anonymity::ANON_STUDENTS;
            }
        }
        $round->rankconfig = methods::encode($round->rankmethod, null);

        // Open at 09:00 tomorrow; due and cut-off after the site's delays, at the latest at the final release.
        $round->timeopen = usergetmidnight($now) + DAYSECS + 9 * HOURSECS;
        $round->timedue = $round->timeopen + (int)self::site_default('duedelay')->value;
        $round->timecutoff = $round->timedue + (int)self::site_default('cutoffdelay')->value;
        $release = (int)($contribution->hardreleasedate ?? 0);
        if ($release && $round->timecutoff > $release) {
            if ($release > $round->timeopen + MINSECS && $round->timedue > $release) {
                $round->timedue = $release;
            }
            $round->timecutoff = max($round->timedue, $release);
        }
        return $round;
    }

    /**
     * Brings round data into the shape the round table expects; unknown option values fall back.
     *
     * @param stdClass $data Round data; changed in place.
     * @return void
     */
    public static function normalise(stdClass $data): void {
        if (isset($data->rankmethod) && !methods::exists((string)$data->rankmethod)) {
            $data->rankmethod = methods::DEFAULT;
        }
        if (isset($data->rankconfig) || isset($data->rankmethod)) {
            $data->rankconfig = methods::encode((string)($data->rankmethod ?? methods::DEFAULT), $data->rankconfig ?? null);
        }
        $choices = [
            'editafter' => self::EDITAFTER, 'anonymity' => self::ANONYMITY, 'commentvisibility' => self::COMMENTVISIBILITY,
            'aliasstyle' => alias_manager::STYLES, 'justify' => self::JUSTIFY, 'opentrigger' => self::OPENTRIGGERS,
            'latetype' => self::LATETYPES, 'missedtype' => self::MISSEDTYPES, 'qualitymode' => self::QUALITYMODES,
            'fallback' => self::FALLBACKS,
        ];
        foreach ($choices as $field => $allowed) {
            if (isset($data->$field) && !in_array($data->$field, $allowed, true)) {
                $data->$field = $allowed[0];
            }
        }
        foreach (
            ['enabled', 'countsforgrade', 'allownotobserved', 'showposition', 'reliabilityweight', 'allowmutual',
                'notifynewpairs', 'askwelldone', 'capfactorlate', 'justifyprivate', 'nominations', 'reviewmark'] as $field
        ) {
            if (isset($data->$field)) {
                $data->$field = empty($data->$field) ? 0 : 1;
            }
        }
        if (isset($data->prompts) && is_array($data->prompts)) {
            $data->prompts = implode(',', array_values(array_intersect(self::PROMPTS, $data->prompts)));
        }
        if (isset($data->opentrigger) && $data->opentrigger === 'date') {
            $data->opentriggerref = 0;
        }
        if (isset($data->subnet)) {
            // The required network address, stored trimmed and joined by ", ".
            $data->subnet = \mod_contribution\local\participation\network::normalise((string)$data->subnet);
        }
        if (isset($data->allownotobserved) && !$data->allownotobserved && !self::is_locked('notobservedcap')) {
            // Off, the cap means nothing; a cap the site locks keeps its value, so the box can be ticked later.
            $data->notobservedcap = 0;
        }
        foreach (['weight', 'latevalue', 'latecap', 'missedvalue', 'qualitypenalty', 'capfactor'] as $field) {
            if (isset($data->$field)) {
                $data->$field = $data->$field === '' ? 0 : (float)$data->$field;
            }
        }
        foreach (
            ['notobservedcap', 'justifymin', 'welldonemin', 'minraters', 'minraterspct', 'gates', 'feedbackmin',
                'groupingid', 'opentriggerref', 'timeopen', 'timedue', 'timecutoff', 'timerelease'] as $field
        ) {
            if (isset($data->$field)) {
                $data->$field = (int)$data->$field;
            }
        }
    }

    /**
     * Checks round data: the round's fields and its ranking method's settings.
     *
     * @param array $data Submitted values.
     * @param stdClass $contribution The activity.
     * @param stdClass|null $existing The round being edited, or null for a new one.
     * @return array Errors keyed by field.
     */
    public static function validate(array $data, stdClass $contribution, ?stdClass $existing = null): array {
        global $DB;
        $errors = [];

        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = get_string('required');
        }
        $varname = (string)($data['varname'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/', $varname)) {
            $errors['varname'] = get_string('err_varname', 'mod_contribution');
        } else {
            $params = ['contributionid' => $contribution->id, 'varname' => $varname, 'id' => $existing->id ?? 0];
            $select = 'contributionid = :contributionid AND varname = :varname AND id <> :id';
            if ($DB->record_exists_select('contribution_round', $select, $params)) {
                $errors['varname'] = get_string('err_varname_taken', 'mod_contribution');
            }
        }
        if (!self::within_limits('weight', $data['weight'] ?? 1)) {
            $errors['weight'] = get_string('err_weight', 'mod_contribution');
        }

        // Dates.
        $trigger = $data['opentrigger'] ?? 'date';
        $open = (int)($data['timeopen'] ?? 0);
        $due = (int)($data['timedue'] ?? 0);
        $cutoff = (int)($data['timecutoff'] ?? 0);
        if ($trigger === 'date' && !$open) {
            $errors['timeopen'] = get_string('required');
        }
        // Closing a round early moves its due date to the closing time: an opened round whose due date is left as it is
        // keeps a valid due date, even when it closed in the minute it opened.
        $kept = $existing && lifecycle::is_locked($existing)
            && intdiv($due, MINSECS) === intdiv((int)$existing->timedue, MINSECS);
        if (!$due) {
            $errors['timedue'] = get_string('required');
        } else if ($trigger === 'date' && $open && $due <= $open && !$kept) {
            $errors['timedue'] = get_string('err_due_beforeopen', 'mod_contribution');
        }
        if (!$cutoff) {
            $errors['timecutoff'] = get_string('required');
        } else if ($due && $cutoff < $due) {
            $errors['timecutoff'] = get_string('err_cutoff_beforedue', 'mod_contribution');
        } else if (!empty($contribution->hardreleasedate) && $cutoff > $contribution->hardreleasedate) {
            $errors['timecutoff'] = get_string(
                'err_cutoff_afterrelease',
                'mod_contribution',
                userdate($contribution->hardreleasedate)
            );
        }
        $release = (int)($data['timerelease'] ?? 0);
        if ($release && $cutoff && $release < $cutoff) {
            $errors['timerelease'] = get_string('err_release_beforecutoff', 'mod_contribution');
        }
        // The required network address: a list core's address_in_subnet() reads, item by item.
        if ($error = \mod_contribution\local\participation\network::refusal((string)($data['subnet'] ?? ''))) {
            $errors['subnet'] = get_string($error, 'mod_contribution');
        }
        if ($trigger === 'afterround') {
            $ref = (int)($data['opentriggerref'] ?? 0);
            $valid = $ref && $ref !== (int)($existing->id ?? 0)
                && $DB->record_exists('contribution_round', ['id' => $ref, 'contributionid' => $contribution->id]);
            if (!$valid) {
                $errors['opentriggerref'] = get_string('err_opentriggerref', 'mod_contribution');
            }
        } else if ($trigger === 'aftercmdue') {
            if (!array_key_exists((int)($data['opentriggerref'] ?? 0), self::due_activities((int)$contribution->course))) {
                $errors['opentriggerref'] = get_string('err_opentriggerref', 'mod_contribution');
            }
        }

        // Once open, the opening is fixed and due date and cut-off can only move later.
        if ($existing && lifecycle::is_locked($existing)) {
            $minute = fn($time) => intdiv((int)$time, MINSECS);
            if ($trigger !== $existing->opentrigger || ($trigger === 'date' && $minute($open) !== $minute($existing->timeopen))) {
                $errors['timeopen'] = get_string('err_locked_open', 'mod_contribution');
            }
            if ($due && $minute($due) < $minute($existing->timedue)) {
                $errors['timedue'] = get_string('err_locked_extendonly', 'mod_contribution');
            }
            if ($cutoff && $minute($cutoff) < $minute($existing->timecutoff)) {
                $errors['timecutoff'] = get_string('err_locked_extendonly', 'mod_contribution');
            }
            // A finished round's due date and cut-off no longer change: moving them reopens nothing and would judge the
            // raters by dates the round never had.
            if (\mod_contribution\local\calculation\engine::finished($existing)) {
                foreach (['timedue' => $due, 'timecutoff' => $cutoff] as $field => $value) {
                    if ($value && $minute($value) !== $minute($existing->$field)) {
                        $errors[$field] = get_string('err_finished_dates', 'mod_contribution');
                    }
                }
            }
        }

        // Ranking: the method checks its own settings.
        $methodname = (string)($data['rankmethod'] ?? methods::DEFAULT);
        if (!methods::exists($methodname)) {
            $errors['rankmethod'] = get_string('err_unknownmethod', 'mod_contribution', s($methodname));
        } else {
            $method = methods::get_method($methodname);
            if (isset($data['rankconfig'])) {
                $raw = is_string($data['rankconfig']) ? json_decode($data['rankconfig'], true) : $data['rankconfig'];
                // The settings a configuration does not name mean what they mean when it is stored.
                $config = is_array($raw) ? $raw + $method->normalise_config($raw) : $method->normalise_config([]);
            } else {
                $config = $method->config_from_formdata($data);
            }
            // The method's errors come by setting key; they are reported under the form element names, apart from the
            // round's own fields ("criteria" stays as it is).
            foreach ($method->validate_config($config, array_values((array)($data['criteria'] ?? []))) as $key => $message) {
                $errors[$key === 'criteria' ? 'criteria' : $method->element_name($key)] = $message;
            }
        }
        if (!empty($data['allownotobserved']) && (int)($data['notobservedcap'] ?? 0) < 1) {
            $errors['notobservedcap'] = get_string('err_notobservedcap', 'mod_contribution');
        } else if (!self::within_limits('notobservedcap', $data['notobservedcap'] ?? 0)) {
            $errors['notobservedcap'] = get_string('err_notobservedcap', 'mod_contribution');
        }
        foreach (['justifymin', 'welldonemin'] as $field) {
            if (!self::within_limits($field, $data[$field] ?? 0)) {
                $errors[$field] = get_string('err_justifymin', 'mod_contribution');
            }
        }
        // The privacy minimum of the consolidated feedback.
        if (!self::within_limits('feedbackmin', $data['feedbackmin'] ?? 1)) {
            $errors['feedbackmin'] = get_string('err_feedbackmin', 'mod_contribution');
        }

        // Participation.
        foreach (['latevalue', 'latecap', 'missedvalue', 'qualitypenalty', 'minraterspct'] as $field) {
            if (!self::within_limits($field, $data[$field] ?? 0)) {
                $errors[$field] = get_string('err_percent', 'mod_contribution');
            }
        }
        // The factor cap: 0 (off), or a factor above 0, at most 10.
        if (!self::within_limits('capfactor', $data['capfactor'] ?? 0)) {
            $errors['capfactor'] = get_string('err_capfactor', 'mod_contribution');
        } else if ((float)($data['capfactor'] ?? 0) > 0 && !self::calculation_uses_factor($contribution)) {
            // A formula that names no factor would ignore the cap.
            $errors['capfactor'] = get_string('err_capfactor_formula', 'mod_contribution');
        }
        if (!self::within_limits('minraters', $data['minraters'] ?? 0)) {
            $errors['minraters'] = get_string('err_minraters', 'mod_contribution');
        }
        // The stricter lead policy within its limits.
        if (isset($data['leadpolicy'])) {
            $lead = is_array($data['leadpolicy']) ? $data['leadpolicy']
                : policy::lead_policy(is_string($data['leadpolicy']) ? $data['leadpolicy'] : null);
            foreach (policy::lead_policy_errors($lead, (int)($data['justifymin'] ?? 0)) as $key => $message) {
                $errors[$key] = $message;
            }
        }
        // Reminders that can never arrive are refused.
        foreach ((array)($data['reminders'] ?? []) as $i => $reminder) {
            $reminder = (object)$reminder;
            if (($reminder->relativeto ?? '') === 'cutoff' && (int)($reminder->offsetsecs ?? 0) > 0) {
                $errors["reminders[{$i}]"] = get_string('err_reminder_aftercutoff', 'mod_contribution');
            }
        }
        if ($existing) {
            $errors += self::validate_running($data, $existing);
        }
        return $errors;
    }

    /**
     * Checks the changes to a round that has opened: an open round stays enabled and a released one too; once the round
     * has finished its quality mode stays; once it has opened, what its raters were told may only become stricter.
     *
     * @param array $data Submitted values (the stored round's values where not submitted).
     * @param stdClass $existing The round as stored.
     * @return array Errors keyed by field.
     */
    public static function validate_running(array $data, stdClass $existing): array {
        $errors = [];
        if (!lifecycle::is_locked($existing)) {
            return $errors;
        }
        $enabled = !empty($data['enabled'] ?? $existing->enabled);
        if (!$enabled && !empty($existing->enabled)) {
            if ($existing->status === lifecycle::OPEN) {
                $errors['enabled'] = get_string('err_disable_open', 'mod_contribution');
            } else if ($existing->status === lifecycle::RELEASED) {
                $errors['enabled'] = get_string('err_disable_released', 'mod_contribution');
            }
        }
        $finished = in_array($existing->status, [lifecycle::CLOSED, lifecycle::REVIEW, lifecycle::RELEASED], true);
        $mode = (string)($data['qualitymode'] ?? $existing->qualitymode);
        if ($finished && $mode !== (string)$existing->qualitymode) {
            $errors['qualitymode'] = get_string('err_qualitymode_frozen', 'mod_contribution');
        }
        return $errors + self::promise_errors($data, $existing);
    }

    /**
     * Whether a round tells its raters that the students they rate do not see who gave which rating.
     *
     * @param stdClass $round The round (anonymity).
     * @return bool
     */
    public static function hides_raters(stdClass $round): bool {
        return (string)($round->anonymity ?? '') !== \mod_contribution\local\rating\anonymity::VISIBLE;
    }

    /**
     * Whether a round that hides its raters lets a result rest on one of them, as a teacher chose it: its minimum is
     * below two.
     *
     * @param round_base $type The round's type.
     * @param stdClass $round The round, or the values given for it (anonymity, minraters).
     * @return bool
     */
    public static function rests_on_one(round_base $type, stdClass $round): bool {
        return $type->default_raters() !== 1 && self::hides_raters($round)
            && (int)($round->minraters ?? 0) < self::MINRATERS_HIDDEN;
    }

    /**
     * The ranking methods whose results keep single ratings unknown (method_base:results_hide_ratings()).
     *
     * @return string[] method => its name.
     */
    public static function hiding_methods(): array {
        return array_map(fn($method) => $method->get_name(), array_filter(
            methods::get_methods(),
            fn($method) => $method->results_hide_ratings()
        ));
    }

    /**
     * Whether a round hides its raters from the teachers too while its way of rating lets the results of the team tell
     * who gave what.
     *
     * @param stdClass $round The round, or the values given for it (roundtype, anonymity, rankmethod).
     * @return bool
     */
    public static function results_tell(stdClass $round): bool {
        return \mod_contribution\local\review\itemised::guards($round)
            && !isset(self::hiding_methods()[(string)($round->rankmethod ?? '')]);
    }

    /**
     * Why a round cannot be saved so: with the current rules "Hidden from students and teachers" needs a ranking method
     * whose results cannot tell (results_tell()).
     *
     * @param round_base $type The round's type.
     * @param array $values The values given, the stored round's where not given.
     * @param stdClass|null $existing The round as stored, or null for a new one.
     * @return string[] Nothing, or the reason under "anonymity".
     */
    public static function hiding_errors(round_base $type, array $values, ?stdClass $existing = null): array {
        $opened = $existing && lifecycle::is_locked($existing);
        if ($existing && !current_rules::has($existing)) {
            return [];
        }
        $asked = $values + (array)$existing;
        $stored = ($opened ? ['rankmethod' => $existing->rankmethod] : self::locked_values()) + $asked;
        $round = (object)['roundtype' => $type->get_type(), 'anonymity' => (string)($stored['anonymity'] ?? ''),
            'rankmethod' => (string)($stored['rankmethod'] ?? methods::DEFAULT)];
        if (!self::results_tell($round) || ($opened && self::results_tell($existing))) {
            return [];
        }
        return ['anonymity' => get_string('err_anonymity_method', 'mod_contribution', self::hiding_names($round->rankmethod))];
    }

    /**
     * What a sentence names about a round that would hide its raters from the teachers with a method whose results
     * tell: the method, and those to choose instead.
     *
     * @param string $method The round's method.
     * @return stdClass {method, hiding}
     */
    public static function hiding_names(string $method): stdClass {
        return (object)['method' => methods::exists($method) ? methods::get_method($method)->get_name() : $method,
            'hiding' => implode(', ', self::hiding_methods()) ?: '-'];
    }

    /**
     * What a change of a round that has opened would take back of what its raters were told: the anonymity level, who
     * reads the comments, the justifications read by teachers only, the privacy minimum of the feedback and, in a round
     * that hides its raters, the minimum number of raters may only become stricter.
     *
     * @param array $data The new values (the stored round's where not given).
     * @param stdClass $existing The round as stored.
     * @return array Errors keyed by field; none before the round has opened.
     */
    public static function promise_errors(array $data, stdClass $existing): array {
        $errors = [];
        if (!lifecycle::is_locked($existing)) {
            return $errors;
        }
        $value = fn(string $field) => $data[$field] ?? $existing->$field ?? null;
        foreach (['anonymity' => self::ANONYMITY, 'commentvisibility' => self::COMMENTSTRICTNESS] as $field => $levels) {
            $level = array_search((string)$value($field), $levels, true);
            $was = array_search((string)($existing->$field ?? ''), $levels, true);
            if ($level !== false && $was !== false && $level < $was) {
                $errors[$field] = get_string('err_' . $field . '_weaker', 'mod_contribution');
            }
        }
        if (!empty($existing->justifyprivate) && empty($value('justifyprivate'))) {
            $errors['justifyprivate'] = get_string('err_justifyprivate_weaker', 'mod_contribution');
        }
        $was = (int)($existing->feedbackmin ?? 0);
        if ((int)$value('feedbackmin') < $was) {
            $errors['feedbackmin'] = get_string('err_feedbackmin_weaker', 'mod_contribution', $was);
        }
        foreach (self::keep_promises(array_intersect_key($data, self::LEAST_RATERS), $existing) as $field => $least) {
            if ((float)$data[$field] < (float)$least) {
                $errors[$field] = get_string('err_' . $field . '_weaker', 'mod_contribution', (int)$least);
            }
        }
        return $errors;
    }

    /**
     * The least numbers of raters a round that has opened and hides its raters keeps: "Minimum raters" is not lowered
     * below MINRATERS_HIDDEN, one already below it not at all, and while it is below it the percentage, the only thing
     * left that protects the raters, is not lowered either.
     *
     * @param array $values Some of the fields minraters and minraterspct (others come back as they are).
     * @param stdClass $round The round as stored.
     * @return array The values, raised where they would take the promise back.
     */
    public static function keep_promises(array $values, stdClass $round): array {
        if (!lifecycle::is_locked($round) || !self::hides_raters($round)) {
            return $values;
        }
        $was = (int)($round->minraters ?? 0);
        if (isset($values['minraters'])) {
            $least = min($was, self::MINRATERS_HIDDEN);
            $values['minraters'] = (int)$values['minraters'] < $least ? $least : $values['minraters'];
        }
        if (isset($values['minraterspct']) && (int)($values['minraters'] ?? $was) < self::MINRATERS_HIDDEN) {
            $least = (int)($round->minraterspct ?? 0);
            $values['minraterspct'] = (int)$values['minraterspct'] < $least ? $least : $values['minraterspct'];
        }
        return $values;
    }

    /**
     * Who may see the comments of a round now: every choice before it opens, then only its own and the stricter ones.
     *
     * @param stdClass|null $round The round, or null for a new one.
     * @return string[] Values of COMMENTVISIBILITY, in its order.
     */
    public static function comment_choices(?stdClass $round): array {
        $was = $round && lifecycle::is_locked($round)
            ? array_search((string)$round->commentvisibility, self::COMMENTSTRICTNESS, true) : false;
        $allowed = $was === false ? self::COMMENTSTRICTNESS : array_slice(self::COMMENTSTRICTNESS, (int)$was);
        return array_values(array_intersect(self::COMMENTVISIBILITY, $allowed));
    }

    /**
     * The anonymity levels a round may take now: every level before it opens, then only its own level and the stricter
     * ones.
     *
     * @param stdClass|null $round The round, or null for a new one.
     * @return string[] Levels, from the least strict.
     */
    public static function anonymity_choices(?stdClass $round): array {
        if (!$round || !lifecycle::is_locked($round)) {
            return self::ANONYMITY;
        }
        $was = array_search((string)$round->anonymity, self::ANONYMITY, true);
        $levels = $was === false ? self::ANONYMITY : array_slice(self::ANONYMITY, (int)$was);
        // Not a level the round could not be saved with now that its method is fixed (hiding_errors()).
        $type = round_manager::get_type((string)$round->roundtype);
        return array_values(array_filter($levels, fn($level) => !self::hiding_errors($type, ['anonymity' => $level], $round)));
    }

    /**
     * The participation values a new round of an activity starts with, and the values its rounds must keep to stay
     * under the activity's policy: the values its policy filled into its rounds (those of its latest round that has not
     * closed), so a site administrator's later change to a preset applies to new activities only; the site's current
     * values of the preset when no such round exists; Standard's for a Custom activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $exclude A round to leave out (the one being compared).
     * @return array Field => value, as policy:values() gives them.
     */
    public static function activity_policy_values(stdClass $contribution, int $exclude = 0): array {
        global $DB;
        $preset = (string)($contribution->policypreset ?? '');
        $values = policy::values($preset);
        if (!isset(policy::PRESETS[$preset]) || empty($contribution->id)) {
            return $values;
        }
        $rounds = $DB->get_records_select(
            'contribution_round',
            "contributionid = :c AND id <> :x AND status IN ('draft', 'scheduled', 'open')",
            ['c' => $contribution->id, 'x' => $exclude],
            'sortorder DESC, id DESC',
            '*',
            0,
            1
        );
        $round = reset($rounds);
        return $round ? self::policy_fields_of($round, $values) : $values;
    }

    /**
     * A round's participation fields (policy:FIELDS), typed as policy:values() types them.
     *
     * @param stdClass $round The round.
     * @param array|null $types Values whose types to follow (default: the shipped Standard values).
     * @return array Field => value.
     */
    public static function policy_fields_of(stdClass $round, ?array $types = null): array {
        $types = $types ?? policy::PRESETS[policy::STANDARD];
        $out = [];
        foreach (policy::FIELDS as $field) {
            $value = $round->$field ?? null;
            if (is_string($types[$field] ?? null)) {
                $out[$field] = (string)$value;
            } else {
                $out[$field] = is_numeric($value) ? $value + 0 : 0;
            }
        }
        return $out;
    }

    /**
     * Whether the activity's calculation uses the factor a factor cap limits: always with WebPA; with a formula, when
     * it names [[factor]] or a round factor [[f_X]].
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function calculation_uses_factor(stdClass $contribution): bool {
        $name = (string)($contribution->calculator ?? '');
        if (!\mod_contribution\calc\registry::exists($name)) {
            return true;
        }
        return \mod_contribution\calc\registry::get($name)->uses_factor($contribution);
    }

    /**
     * Course activities with a due date that can open a round ("when the linked assignment is due"): the course's
     * assignments with a due date.
     *
     * @param int $courseid The course.
     * @return array cmid => name
     */
    public static function due_activities(int $courseid): array {
        global $DB;
        $modinfo = get_fast_modinfo($courseid);
        $withdue = $DB->get_records_select_menu('assign', 'course = ? AND duedate > 0', [$courseid], '', 'id, duedate');
        $out = [];
        foreach ($modinfo->get_instances_of('assign') as $assignid => $cm) {
            if (isset($withdue[$assignid]) && empty($cm->deletioninprogress)) {
                $out[$cm->id] = $cm->get_formatted_name();
            }
        }
        return $out;
    }
}
