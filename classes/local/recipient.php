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

use stdClass;

/**
 * A notice written as its recipient reads it (QA-03), as mod_assign writes its notices: the strings in the recipient's
 * language and the dates in their time zone, whoever causes the notice (a teacher who releases, or a scheduled task
 * running in the site's language). compose() forces the recipient's language while the notice is built and always puts
 * the earlier one back; date() prints a time in the recipient's time zone. Names of activities and rounds are passed
 * through format_string() inside compose(), so a name in several languages follows the recipient too.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recipient {
    /**
     * Builds something (a notice's texts) in the recipient's language, and puts the earlier language back afterwards,
     * also when the building throws.
     *
     * @param stdClass $user The recipient (a user record with lang).
     * @param callable $build What builds the notice; its result is returned.
     * @return mixed
     */
    public static function compose(stdClass $user, callable $build) {
        $previous = force_current_language((string)($user->lang ?? ''));
        try {
            return $build();
        } finally {
            force_current_language($previous);
        }
    }

    /**
     * A time as the recipient reads it: in their time zone (core_date::get_user_timezone()) and the current language.
     *
     * @param int $time The time.
     * @param stdClass $user The recipient (a user record with timezone).
     * @param string $format A strftime format, or '' for the language's full date and time.
     * @return string
     */
    public static function date(int $time, stdClass $user, string $format = ''): string {
        return userdate($time, $format, \core_date::get_user_timezone($user));
    }
}
