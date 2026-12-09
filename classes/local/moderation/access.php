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

namespace mod_contribution\local\moderation;

use context_module;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\features;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Who reaches the moderation of comments (owner's decision D29, docs/FEATURES.md): the conditions of the features
 * "moderation" (the queue, moderation.php) and "moderate" (approve, withhold, approve the comments waiting), which
 * local\features::refusal() asks here.
 *
 * Both need mod/contribution:moderate and everyone's results (viewreports or managerounds), as the review's actions do
 * (audit item #35), and a finished round: comments are moderated once their round has closed. A teacher limited to
 * their own groups reaches them and sees, and acts on, the comments about their teams' people only (M51-D4, M6-D3).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /** @var string[] The features of the moderation of comments. */
    const FEATURES = ['moderation', 'moderate'];

    /** @var string The capability of both. */
    const CAPABILITY = 'mod/contribution:moderate';

    /**
     * Why someone cannot reach a feature of the moderation now, or null when they can. local\features::refusal()
     * checks first that they reach the activity at all.
     *
     * @param string $feature moderation or moderate.
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @return string|null An error string identifier of mod_contribution, or null.
     */
    public static function refusal(string $feature, stdClass $contribution, $cm, context_module $context, int $userid): ?string {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new \coding_exception('Not a feature of the moderation: ' . $feature);
        }
        if (!has_capability(self::CAPABILITY, $context, $userid) || !features::can_see_all_results($context, $userid)) {
            return 'err_feature_capability';
        }
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (engine::finished($round)) {
                return null;
            }
        }
        return 'err_feature_state';
    }
}
