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

use moodle_exception;

/**
 * An operation the plugin refused, with a translated reason (a string of mod_contribution).
 *
 * Pages and command-line commands catch this exception, and only this one, to show the reason; any
 * other exception is a fault and reaches Moodle's error handling (finding C8).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class refused extends moodle_exception {
    /**
     * Makes the refusal.
     *
     * @param string $errorcode A string identifier of mod_contribution.
     * @param mixed $a Values for the string.
     * @param \moodle_url|string $link Where the error page's Continue leads: the activity, for a page refused (audit
     *     item #61); empty for Moodle's default.
     */
    public function __construct(string $errorcode, $a = null, $link = '') {
        parent::__construct($errorcode, 'mod_contribution', $link instanceof \moodle_url ? $link->out(false) : (string)$link, $a);
    }
}
