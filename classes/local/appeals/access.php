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

namespace mod_contribution\local\appeals;

use context_module;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use stdClass;

/**
 * Who reaches the appeals (Section 13.4), as three conditions that local\features gives as its features `appeals`
 * (the page), `appeal_make` (a student appeals) and `appeal_decide` (a teacher takes an appeal into review, upholds
 * or rejects it), so one condition decides both a link and its page (D29, docs/FEATURES.md). The messages and the
 * outputs of the appeals ask the same methods.
 *
 * The teachers who decide hold mod/contribution:approveoverride, as an upheld appeal changes the result through the
 * review's overrides (M4.1), and see everyone's results (viewreports or managerounds) as the review does; a teacher
 * limited to their own groups decides the appeals of their groups' people. A student holds mod/contribution:appeal.
 * Each condition first needs the activity itself (local\features::reaches_activity()).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /**
     * Whether someone decides appeals in the activity (in their groups when limited to them).
     *
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @return bool
     */
    public static function may_decide(context_module $context, int $userid): bool {
        return has_capability('mod/contribution:approveoverride', $context, $userid)
            && features::can_see_all_results($context, $userid);
    }

    /**
     * Why someone cannot open the appeals page, or null: a teacher who decides appeals (the queue of their groups);
     * a student with appeals of their own, or who may appeal now.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function page_refusal(stdClass $contribution, $cm, context_module $context, int $userid): ?string {
        if (!features::reaches_activity($cm, $userid)) {
            return 'err_feature_noaccess';
        }
        if (self::may_decide($context, $userid)) {
            return null;
        }
        if (!has_capability('mod/contribution:appeal', $context, $userid)) {
            return 'err_feature_capability';
        }
        if (appeals::of_person($contribution, $userid)) {
            return null;
        }
        return window::refusal($contribution, $userid);
    }

    /**
     * Why someone cannot appeal now, or null.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function make_refusal(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        ?int $now = null
    ): ?string {
        if (!features::reaches_activity($cm, $userid)) {
            return 'err_feature_noaccess';
        }
        if (!has_capability('mod/contribution:appeal', $context, $userid)) {
            return 'err_feature_capability';
        }
        return window::refusal($contribution, $userid, $now);
    }

    /**
     * Why someone cannot decide a person's appeal now, or null: they decide appeals, the person has an appeal waiting,
     * and its team is one of theirs when they are limited to their groups.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The teacher.
     * @param int $subjectid The person who appealed.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function decide_refusal(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        int $subjectid
    ): ?string {
        if (!features::reaches_activity($cm, $userid)) {
            return 'err_feature_noaccess';
        }
        if (!self::may_decide($context, $userid)) {
            return 'err_feature_capability';
        }
        $appeal = appeals::waiting($contribution, $subjectid);
        if (!$appeal) {
            return 'err_feature_state';
        }
        return appeals::in_groups($appeal, group_access::allowed_groups($cm, $userid)) ? null : 'appeals_err_groups';
    }
}
