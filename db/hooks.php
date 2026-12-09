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
 * Hook callbacks of mod_contribution (M4.1). The Curriculum Store is optional: Moodle keeps a callback for a
 * hook whose class is not installed without loading anything, so this file is harmless without the store.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        // The Curriculum Store asks whether a syllabus record is in use before it retires or deletes it.
        'hook' => \tool_curriculumstore\hook\record_usage::class,
        'callback' => [\mod_contribution\local\curriculum\hook_callbacks::class, 'record_usage'],
    ],
];
