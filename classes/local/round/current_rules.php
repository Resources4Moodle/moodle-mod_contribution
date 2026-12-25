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

use mod_contribution\local\refused;
use mod_contribution\rank\registry;
use stdClass;

/**
 * Which rounds have the rules of release 1.0.5, and how a round made before takes them.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class current_rules {
    /**
     * Whether a round has the rules of release 1.0.5: made since, or given them by a teacher.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function has(stdClass $round): bool {
        return salt::of($round) !== '';
    }

    /**
     * Whether a round may take the current rules: made before release 1.0.5, and never opened.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function offered(stdClass $round): bool {
        return !self::has($round) && !lifecycle::is_locked($round);
    }

    /**
     * The newer rules a round does not have, in words; none for a round that has the current rules.
     *
     * @param stdClass $round The round.
     * @return string[] rule => what it does.
     */
    public static function missing(stdClass $round): array {
        if (self::has($round)) {
            return [];
        }
        $out = ['secret' => get_string('newrules_secret', 'mod_contribution')];

        if (round_settings::results_tell($round)) {
            // Hidden from the teachers too, with a method whose results tell.
            $out['hiding'] = get_string('newrules_hiding', 'mod_contribution', round_settings::hiding_names(
                (string)$round->rankmethod
            ));
        }
        if (!(int)($round->minreal ?? 1)) {
            $out['count'] = get_string('newrules_count', 'mod_contribution');
        }
        foreach (self::method_rules($round) as $key => $rule) {
            $out[$key] = $rule->text;
        }
        $out['checks'] = get_string('newrules_checks', 'mod_contribution');
        return $out;
    }

    /**
     * The newer rules of the round's ranking method it does not have.
     *
     * @param stdClass $round The round.
     * @return stdClass[] key => {set, text}
     */
    protected static function method_rules(stdClass $round): array {
        return registry::get_method((string)$round->rankmethod)
            ->newer_rules(registry::config((string)$round->rankmethod, $round->rankconfig));
    }

    /**
     * Gives a round made before release 1.0.5 the current rules: its secret, the rules its method lacks, and a minimum
     * that counts only the raters who really submit.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused, since
     *     a round's settings act on every team.
     * @return stdClass The round.
     * @throws refused err_groupslimited, err_newrules
     */
    public static function take(stdClass $contribution, stdClass $round, ?array $allowed = null): stdClass {
        global $DB;
        \mod_contribution\local\group_access::require_whole($allowed);
        $round = \mod_contribution\local\round\activity_lock::run($contribution, function () use ($contribution, $round): stdClass {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if (!self::offered($round)) {
                throw new refused('err_newrules');
            }
            $rules = array_keys(self::missing($round));
            $config = registry::config((string)$round->rankmethod, $round->rankconfig);
            foreach (self::method_rules($round) as $rule) {
                $config = $rule->set + $config;
            }
            $update = (object)['id' => $round->id, salt::SECRET => salt::draw(), 'minreal' => 1, 'timemodified' => time(),
                'rankconfig' => registry::encode((string)$round->rankmethod, $config)];

            if (in_array('hiding', $rules, true)) {
                $update->anonymity = \mod_contribution\local\rating\anonymity::ANON_STUDENTS;
            }
            $DB->update_record('contribution_round', $update);
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            \mod_contribution\event\round_rules_taken::create_from_round(
                $round,
                round_manager::get_context($contribution),
                ['rules' => $rules]
            )->trigger();
            return $round;
        });
        return $round;
    }
}
