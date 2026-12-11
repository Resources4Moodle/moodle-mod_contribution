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
 * Site settings of mod_contribution: round defaults with "locked" and "advanced" flags (Section 17.3,
 * brought forward to M2 at the owner's request), rule presets (Section 7.3) and the allocation limit
 * (Section 7.4).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_contribution\local\rating\alias_manager;
use mod_contribution\local\round\round_settings;
use mod_contribution\local\rules\presets;
use mod_contribution\local\rules\validator;

if ($ADMIN->fulltree) {
    $component = 'mod_contribution';
    $flag = function (admin_setting $setting) use ($settings): void {
        $setting->set_advanced_flag_options(admin_setting_flag::ENABLED, false);
        $setting->set_locked_flag_options(admin_setting_flag::ENABLED, false);
        $settings->add($setting);
    };
    $options = function (string $field, array $values) use ($component): array {
        $out = [];
        foreach ($values as $value) {
            $out[$value] = new lang_string($field . '_' . $value, $component);
        }
        return $out;
    };
    $defaults = round_settings::SITE_DEFAULTS;
    // A number setting within the limits a round can be saved with (round_settings::LIMITS; audit items #46, #47).
    $number = function (string $name, $label, $help, $default, string $type, array $limits) {
        $setting = new \mod_contribution\admin\setting_rankvalue($name, $label, $help, $default, $type, 6);
        $setting->set_limits($limits[0], $limits[1]);
        return $setting;
    };

    // Defaults for new activities (QA-01): the activity form's fields, each with "Locked" and "Advanced" as the
    // rounds' have them; the participation policy "Advanced" only (a round's own fields can make it "custom"); the
    // days to the final release date of a new activity, which is no field of its own, no flag.
    $activity = \mod_contribution\local\activity_settings::class;
    $adefaults = $activity::SITE_DEFAULTS;
    $aname = fn(string $field): string => 'mod_contribution/' . $activity::setting_name($field);
    $settings->add(new admin_setting_heading(
        'mod_contribution/activitydefaults',
        new lang_string('settings_activitydefaults', $component),
        new lang_string('settings_activitydefaults_desc', $component)
    ));
    $sources = [];
    foreach (\mod_contribution\local\calculation\team_grades::SOURCES as $source) {
        $sources[$source] = new lang_string('teamgradesource_' . $source, $component);
    }
    $flag(new admin_setting_configselect(
        $aname('teamgradesource'),
        new lang_string('teamgradesource', $component),
        new lang_string('teamgradesource_help', $component),
        $adefaults['teamgradesource'],
        $sources
    ));
    $flag(new admin_setting_configselect(
        $aname('calculator'),
        new lang_string('calculator', $component),
        new lang_string('calculator_help', $component),
        $adefaults['calculator'],
        \mod_contribution\calc\registry::options()
    ));
    $flag(new admin_setting_configselect(
        $aname('missingrater'),
        new lang_string('missingrater', $component),
        new lang_string('missingrater_help', $component),
        $adefaults['missingrater'],
        $options('missingrater', $activity::MISSINGRATER)
    ));
    foreach (['factorcapmin', 'factorcapmax', 'gradefloor', 'reviewbelow'] as $field) {
        $flag($number(
            $aname($field),
            new lang_string($field, $component),
            new lang_string($field . '_help', $component),
            $adefaults[$field],
            PARAM_FLOAT,
            $activity::SITE_LIMITS[$field]
        ));
    }
    $policy = new admin_setting_configselect(
        $aname('policypreset'),
        new lang_string('policypreset', $component),
        new lang_string('policypreset_help', $component),
        $adefaults['policypreset'],
        $options('policy', array_diff($activity::POLICY_PRESETS, ['custom']))
    );
    $policy->set_advanced_flag_options(admin_setting_flag::ENABLED, false);
    $settings->add($policy);
    $flag($number(
        $aname('totalpenaltycap'),
        new lang_string('totalpenaltycap', $component),
        new lang_string('totalpenaltycap_help', $component),
        $adefaults['totalpenaltycap'],
        PARAM_FLOAT,
        $activity::SITE_LIMITS['totalpenaltycap']
    ));
    $flag(new admin_setting_configselect(
        $aname('releasemode'),
        new lang_string('releasemode', $component),
        new lang_string('releasemode_help', $component),
        $adefaults['releasemode'],
        $options('releasemode', [$activity::RELEASE_PERROUND, $activity::RELEASE_FINAL])
    ));
    $flag($number(
        $aname('appealdays'),
        new lang_string('appealdays', $component),
        new lang_string('appealdays_help', $component),
        $adefaults['appealdays'],
        PARAM_INT,
        $activity::SITE_LIMITS['appealdays']
    ));
    $flag(new admin_setting_configcheckbox(
        $aname('showbreakdown'),
        new lang_string('showbreakdown', $component),
        new lang_string('showbreakdown_help', $component),
        $adefaults['showbreakdown']
    ));
    $flag(new admin_setting_configselect(
        $aname('positionshow'),
        new lang_string('positionshow', $component),
        new lang_string('positionshow_help', $component),
        $adefaults['positionshow'],
        $options('positionshow', $activity::POSITIONSHOW)
    ));
    foreach (['show360', 'askack'] as $field) {
        $flag(new admin_setting_configcheckbox(
            $aname($field),
            new lang_string($field, $component),
            new lang_string($field . '_help', $component),
            $adefaults[$field]
        ));
    }
    $settings->add($number(
        $aname('finalreleasedays'),
        new lang_string('settings_finalreleasedays', $component),
        new lang_string('settings_finalreleasedays_desc', $component),
        $adefaults['finalreleasedays'],
        PARAM_INT,
        $activity::SITE_LIMITS['finalreleasedays']
    ));

    $settings->add(new admin_setting_heading(
        'mod_contribution/rounddefaults',
        new lang_string('settings_rounddefaults', $component),
        new lang_string('settings_rounddefaults_desc', $component)
    ));

    $flag($number(
        'mod_contribution/weight',
        new lang_string('roundweight', $component),
        new lang_string('roundweight_help', $component),
        $defaults['weight'],
        PARAM_FLOAT,
        round_settings::LIMITS['weight']
    ));
    // Ranking methods are subplugins (contributionrank); each one's settings have their site defaults in
    // its own configuration, with the method's limits (docs/DECISIONS.md, R1-18).
    $methodnames = [];
    foreach (\mod_contribution\rank\registry::get_methods() as $type => $method) {
        $methodnames[$type] = $method->get_name();
    }
    $flag(new admin_setting_configselect(
        'mod_contribution/rankmethod',
        new lang_string('rankmethod', $component),
        get_string('rankmethod_help', $component) . \mod_contribution\rank\registry::descriptions_html(),
        $defaults['rankmethod'],
        $methodnames
    ));
    foreach (\mod_contribution\rank\registry::get_methods() as $method) {
        foreach ($method->get_admin_settings() as $setting) {
            $settings->add($setting);
        }
    }
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/allownotobserved',
        new lang_string('allownotobserved', $component),
        new lang_string('allownotobserved_help', $component),
        $defaults['allownotobserved']
    ));
    $flag($number(
        'mod_contribution/notobservedcap',
        new lang_string('notobservedcap', $component),
        new lang_string('notobservedcap_help', $component),
        $defaults['notobservedcap'],
        PARAM_INT,
        round_settings::LIMITS['notobservedcap']
    ));
    $flag(new admin_setting_configselect(
        'mod_contribution/editafter',
        new lang_string('editafter', $component),
        new lang_string('editafter_help', $component),
        $defaults['editafter'],
        $options('editafter', round_settings::EDITAFTER)
    ));
    $flag(new admin_setting_configselect(
        'mod_contribution/anonymity',
        new lang_string('anonymity', $component),
        new lang_string('anonymity_help', $component),
        $defaults['anonymity'],
        $options('anonymity', round_settings::ANONYMITY)
    ));
    // Never "with the rater's name" as the site default (the owner's M6-D1); a round may still choose it.
    $flag(new admin_setting_configselect(
        'mod_contribution/commentvisibility',
        new lang_string('commentvisibility', $component),
        new lang_string('commentvisibility_sitehelp', $component),
        $defaults['commentvisibility'],
        $options('commentvisibility', round_settings::COMMENTVISIBILITY_SITE)
    ));
    $flag(new admin_setting_configselect(
        'mod_contribution/aliasstyle',
        new lang_string('aliasstyle', $component),
        new lang_string('aliasstyle_help', $component),
        $defaults['aliasstyle'],
        $options('aliasstyle', alias_manager::STYLES)
    ));
    $flag(new admin_setting_configselect(
        'mod_contribution/justify',
        new lang_string('justify', $component),
        new lang_string('justify_help', $component),
        $defaults['justify'],
        $options('justify', round_settings::JUSTIFY)
    ));
    $flag($number(
        'mod_contribution/justifymin',
        new lang_string('justifymin', $component),
        new lang_string('justifymin_help', $component),
        $defaults['justifymin'],
        PARAM_INT,
        round_settings::LIMITS['justifymin']
    ));
    $flag(new admin_setting_configmulticheckbox(
        'mod_contribution/prompts',
        new lang_string('prompts', $component),
        new lang_string('prompts_help', $component),
        array_fill_keys(explode(',', $defaults['prompts']), 1),
        $options('prompt', round_settings::PROMPTS)
    ));
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/askwelldone',
        new lang_string('askwelldone', $component),
        new lang_string('askwelldone_help', $component),
        $defaults['askwelldone']
    ));
    $flag($number(
        'mod_contribution/welldonemin',
        new lang_string('welldonemin', $component),
        new lang_string('welldonemin_help', $component),
        $defaults['welldonemin'],
        PARAM_INT,
        round_settings::LIMITS['welldonemin']
    ));
    // Release 1.0.3, part B (SPEC 23.1, 23.4): justifications private to teachers, the privacy minimum of the
    // consolidated feedback, the nominations of within-team rounds; each for new rounds only.
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/justifyprivate',
        new lang_string('justifyprivate', $component),
        new lang_string('justifyprivate_help', $component),
        $defaults['justifyprivate']
    ));
    $flag($number(
        'mod_contribution/feedbackmin',
        new lang_string('feedbackmin', $component),
        new lang_string('feedbackmin_help', $component),
        $defaults['feedbackmin'],
        PARAM_INT,
        round_settings::LIMITS['feedbackmin']
    ));
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/nominations',
        new lang_string('nominations', $component),
        new lang_string('nominations_help', $component),
        $defaults['nominations']
    ));
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/allowmutual',
        new lang_string('allowmutual', $component),
        new lang_string('allowmutual_help', $component),
        $defaults['allowmutual']
    ));
    $flag(new admin_setting_configcheckbox(
        'mod_contribution/notifynewpairs',
        new lang_string('notifynewpairs', $component),
        new lang_string('notifynewpairs_help', $component),
        $defaults['notifynewpairs']
    ));
    // The lead policy's penalty multipliers (Section 9.6): from 0 to 10, a penalty remaining the teacher's decision,
    // with the flags of the round's own fields (the owner's answer, DECISIONS M5.1-10).
    foreach (\mod_contribution\local\participation\policy::LEAD_SITE_DEFAULTS as $key) {
        $flag($number(
            'mod_contribution/lead_' . $key,
            new lang_string('lead_' . $key, $component),
            new lang_string('lead_' . $key . '_help', $component),
            \mod_contribution\local\participation\policy::LEAD_DEFAULTS[$key],
            PARAM_FLOAT,
            \mod_contribution\local\participation\policy::LEAD_LIMITS[$key]
        ));
    }
    // The delays place a new round's dates; they have no field of their own in the round dialogue, so they carry
    // no "Locked" or "Advanced" flag (audit item #50).
    $settings->add(new admin_setting_configduration(
        'mod_contribution/duedelay',
        new lang_string('settings_duedelay', $component),
        new lang_string('settings_duedelay_desc', $component),
        $defaults['duedelay'],
        DAYSECS
    ));
    $settings->add(new admin_setting_configduration(
        'mod_contribution/cutoffdelay',
        new lang_string('settings_cutoffdelay', $component),
        new lang_string('settings_cutoffdelay_desc', $component),
        $defaults['cutoffdelay'],
        DAYSECS
    ));

    $settings->add(new admin_setting_heading(
        'mod_contribution/presetsheading',
        new lang_string('settings_presets', $component),
        new lang_string('settings_presets_desc', $component)
    ));
    $presetnames = [];
    foreach (array_keys(presets::BUILTIN) as $key) {
        $presetnames[$key] = new lang_string('preset_' . $key, $component);
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'mod_contribution/presetsenabled',
        new lang_string('settings_presetsenabled', $component),
        new lang_string('settings_presetsenabled_desc', $component),
        array_fill_keys(array_keys(presets::BUILTIN), 1),
        $presetnames
    ));
    $settings->add(new \mod_contribution\admin\setting_custompresets(
        'mod_contribution/custompresets',
        new lang_string('settings_custompresets', $component),
        new lang_string('settings_custompresets_desc', $component),
        '',
        PARAM_RAW,
        60,
        8
    ));
    // At least one rating per rater, and a statement of at least one character, 0 giving the shipped length
    // (audit item #31).
    $settings->add($number(
        'mod_contribution/maxratingsperrater',
        new lang_string('settings_maxratingsperrater', $component),
        new lang_string('settings_maxratingsperrater_desc', $component),
        validator::MAX_RATINGS_DEFAULT,
        PARAM_INT,
        [1, 10000]
    ));
    $settings->add($number(
        'mod_contribution/statementmaxchars',
        new lang_string('settings_statementmaxchars', $component),
        new lang_string('settings_statementmaxchars_desc', $component),
        \mod_contribution\local\rating\statement::MAXCHARS,
        PARAM_INT,
        [0, 100000]
    ));
    // The largest file a request for an extension or excusal may carry (audit item #13). Its choices always hold the
    // default and the stored value, also on the command line, so installing and upgrading store it (R102-01).
    $settings->add(new \mod_contribution\admin\setting_maxbytes(
        'mod_contribution/excusalmaxbytes',
        new lang_string('settings_excusalmaxbytes', $component),
        new lang_string('settings_excusalmaxbytes_desc', $component),
        \mod_contribution\local\participation\excusals::MAXBYTES
    ));
    // Ratings saved as drafts and never submitted count for nothing; the daily task deletes them this many days after
    // their round's release (Section 15.5, cleanup_drafts); 0 keeps them.
    $settings->add($number(
        'mod_contribution/cleanupdraftsdays',
        new lang_string('settings_cleanupdraftsdays', $component),
        new lang_string('settings_cleanupdraftsdays_desc', $component),
        \mod_contribution\local\rating\drafts::DAYS,
        PARAM_INT,
        [0, 3650]
    ));

    // Participation policies (Section 9.2): the values each preset copies into a round. The shipped values are
    // the defaults; changing them here changes what choosing the preset fills in from now on, not rounds made.
    $settings->add(new admin_setting_heading(
        'mod_contribution/policiesheading',
        new lang_string('settings_policies', $component),
        new lang_string('settings_policies_desc', $component)
    ));
    $gatenames = [];
    foreach (\mod_contribution\local\participation\gates::BITS as $gate => $bit) {
        $gatenames[$gate] = new lang_string('gate_' . $gate, $component);
    }
    $choices = ['latetype' => round_settings::LATETYPES, 'missedtype' => round_settings::MISSEDTYPES,
        'qualitymode' => round_settings::QUALITYMODES, 'fallback' => round_settings::FALLBACKS];
    foreach (\mod_contribution\local\participation\policy::PRESETS as $preset => $values) {
        $settings->add(new admin_setting_heading(
            'mod_contribution/policy_' . $preset . 'heading',
            new lang_string('policy_' . $preset, $component),
            new lang_string('settings_policy_' . $preset . '_desc', $component)
        ));
        foreach ($values as $field => $shipped) {
            $name = 'mod_contribution/' . \mod_contribution\local\participation\policy::setting_name($preset, $field);
            $label = new lang_string($field === 'gates' ? 'gates' : $field, $component);
            $help = new lang_string(($field === 'gates' ? 'gates' : $field) . '_help', $component);
            if ($field === 'gates') {
                $default = [];
                foreach (\mod_contribution\local\participation\gates::BITS as $gate => $bit) {
                    if ($shipped & $bit) {
                        $default[$gate] = 1;
                    }
                }
                $settings->add(new admin_setting_configmulticheckbox($name, $label, $help, $default, $gatenames));
            } else if (isset($choices[$field])) {
                $settings->add(new admin_setting_configselect($name, $label, $help, $shipped, $options($field, $choices[$field])));
            } else if ($field === 'capfactorlate') {
                $settings->add(new admin_setting_configcheckbox($name, $label, $help, $shipped));
            } else {
                // Within the round's limits, so a preset never fills a round with a value it cannot hold (#46).
                $type = in_array($field, ['minraters', 'minraterspct'], true) ? PARAM_INT : PARAM_FLOAT;
                $settings->add($number($name, $label, $help, $shipped, $type, round_settings::LIMITS[$field]));
            }
        }
    }

    // Give to get (Section 9.3): at the final release date every grade gate opens (D11); the feedback and
    // results gates open then too unless the site keeps them closed.
    $settings->add(new admin_setting_heading(
        'mod_contribution/gatesheading',
        new lang_string('settings_gates', $component),
        new lang_string('settings_gates_desc', $component)
    ));
    $settings->add(new admin_setting_configcheckbox(
        'mod_contribution/gatesafterrelease',
        new lang_string('settings_gatesafterrelease', $component),
        new lang_string('settings_gatesafterrelease_desc', $component),
        0
    ));

    // The quality check (Section 9.7): each rule on or off, and its threshold.
    $settings->add(new admin_setting_heading(
        'mod_contribution/qualityheading',
        new lang_string('settings_quality', $component),
        new lang_string('settings_quality_desc', $component)
    ));
    foreach (\mod_contribution\local\participation\quality::DEFAULTS as $key => $default) {
        $name = 'mod_contribution/' . $key;
        $label = new lang_string('settings_' . $key, $component);
        $help = new lang_string('settings_' . $key . '_desc', $component);
        if (in_array($key, ['quality_unchanged', 'quality_toofast', 'quality_copypaste', 'quality_repeatpattern'], true)) {
            $settings->add(new admin_setting_configcheckbox($name, $label, $help, $default));
        } else {
            // Similarity from 0 to 1, counts and seconds at least 0 (audit item #48).
            $similarity = $key === 'quality_similarity';
            $settings->add($number(
                $name,
                $label,
                $help,
                $default,
                $similarity ? PARAM_FLOAT : PARAM_INT,
                $similarity ? [0, 1] : [0, 100000]
            ));
        }
    }

    // Changes of results (Section 13.3): the four-eyes rule, off by default as changes worked from M4.1 (M6-D4).
    $settings->add(new admin_setting_heading(
        'mod_contribution/reviewheading',
        new lang_string('settings_review', $component),
        new lang_string('settings_review_desc', $component)
    ));
    $settings->add(new admin_setting_configcheckbox(
        'mod_contribution/foureyes',
        new lang_string('settings_foureyes', $component),
        new lang_string('settings_foureyes_desc', $component),
        0
    ));

    // Entries on a student's behalf from the command line (SPEC 21.2, 21.5, 21.8): off by default; the evidence file
    // required by default; the operator's name shown to the student and to staff by default.
    $settings->add(new admin_setting_heading(
        'mod_contribution/onbehalfheading',
        new lang_string('settings_onbehalf', $component),
        new lang_string('settings_onbehalf_desc', $component)
    ));
    $settings->add(new admin_setting_configcheckbox(
        'mod_contribution/onbehalfenabled',
        new lang_string('settings_onbehalfenabled', $component),
        new lang_string('settings_onbehalfenabled_desc', $component),
        0
    ));
    $entries = \mod_contribution\local\onbehalf\entries::class;
    $settings->add(new admin_setting_configselect(
        'mod_contribution/onbehalfevidence',
        new lang_string('settings_onbehalfevidence', $component),
        new lang_string('settings_onbehalfevidence_desc', $component),
        $entries::EVIDENCE_REQUIRED,
        [
            $entries::EVIDENCE_REQUIRED => new lang_string('onbehalf_evidence_required', $component),
            $entries::EVIDENCE_OPTIONAL => new lang_string('onbehalf_evidence_optional', $component),
        ]
    ));
    $settings->add(new admin_setting_configselect(
        'mod_contribution/onbehalfshowname',
        new lang_string('settings_onbehalfshowname', $component),
        new lang_string('settings_onbehalfshowname_desc', $component),
        $entries::SHOWNAME_ALL,
        [
            $entries::SHOWNAME_ALL => new lang_string('onbehalf_showname_all', $component),
            $entries::SHOWNAME_STAFF => new lang_string('onbehalf_showname_staff', $component),
        ]
    ));

    // Evidence first (SPEC 23.3): the weight of each of the six questions a new within-team round starts with (0 leaves
    // it out; the words are language strings), the tolerance of the proposed split, and the class size below which
    // students do not see the distribution (SPEC 23.10).
    $settings->add(new admin_setting_heading(
        'mod_contribution/evidenceheading',
        new lang_string('settings_evidence', $component),
        new lang_string('settings_evidence_desc', $component)
    ));
    for ($i = 1; $i <= \mod_contribution\local\rating\evidence::DEFAULT_COUNT; $i++) {
        $settings->add($number(
            'mod_contribution/evidence_q' . $i,
            get_string('settings_evidence_q', $component, get_string('evidence_q' . $i, $component)),
            new lang_string('settings_evidence_q_desc', $component),
            1,
            PARAM_FLOAT,
            [0, 999]
        ));
    }
    $settings->add($number(
        'mod_contribution/evidence_tolerance',
        new lang_string('settings_evidence_tolerance', $component),
        new lang_string('settings_evidence_tolerance_desc', $component),
        \mod_contribution\local\rating\evidence::TOLERANCE_DEFAULT,
        PARAM_INT,
        [0, 100]
    ));
    $settings->add($number(
        'mod_contribution/distribution_min',
        new lang_string('settings_distribution_min', $component),
        new lang_string('settings_distribution_min_desc', $component),
        10,
        PARAM_INT,
        [2, 1000]
    ));

    // The integrity and collusion checks (Section 11): each on or off, and its thresholds. Flags only (D12).
    $settings->add(new admin_setting_heading(
        'mod_contribution/integrityheading',
        new lang_string('settings_integrity', $component),
        new lang_string('settings_integrity_desc', $component)
    ));
    foreach (\mod_contribution\local\integrity\checks::DEFAULTS as $key => $default) {
        $name = 'mod_contribution/' . $key;
        $label = new lang_string('settings_' . $key, $component);
        $help = new lang_string('settings_' . $key . '_desc', $component);
        $limits = \mod_contribution\local\integrity\checks::LIMITS[$key] ?? null;
        if ($limits === null) {
            $settings->add(new admin_setting_configcheckbox($name, $label, $help, $default));
        } else {
            $settings->add($number($name, $label, $help, $default, $limits[2], [$limits[0], $limits[1]]));
        }
    }

    // Moderation (Section 12.2): the words that mark a comment for a teacher's look.
    $settings->add(new admin_setting_heading(
        'mod_contribution/moderationheading',
        new lang_string('settings_moderation', $component),
        new lang_string('settings_moderation_desc', $component)
    ));
    $settings->add(new admin_setting_configtextarea(
        'mod_contribution/moderationwords',
        new lang_string('settings_moderationwords', $component),
        new lang_string('settings_moderationwords_desc', $component),
        '',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new admin_setting_configcheckbox(
        'mod_contribution/moderationcensor',
        new lang_string('settings_moderationcensor', $component),
        new lang_string('settings_moderationcensor_desc', $component),
        1
    ));

    // Moodle 5.0+ core grade penalties (Section 9.4): where the site has them on for this activity, the late part
    // goes to core and the rounds' own late penalty is not used.
    if (\mod_contribution\local\participation\core_penalty::supported()) {
        $settings->add(new admin_setting_heading(
            'mod_contribution/corepenaltyheading',
            new lang_string('settings_corepenalty', $component),
            new lang_string(
                \mod_contribution\local\participation\core_penalty::enabled_on_site() ? 'settings_corepenalty_on'
                    : 'settings_corepenalty_off',
                $component
            )
        ));
    }
}
