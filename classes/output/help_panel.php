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

namespace mod_contribution\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;

/**
 * The collapsible "About this page" panel shown at the top of every page of the activity: what the page is for, who
 * uses it, and the next step.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class help_panel implements renderable, templatable {
    /** @var string The page's key, e.g. "rounds". */
    protected $page;

    /**
     * Sets up the panel.
     *
     * @param string $page The page's key.
     */
    public function __construct(string $page) {
        $this->page = $page;
    }

    /**
     * The paragraphs of a page's help.
     *
     * @param string $page The page's key.
     * @return string[]
     */
    public static function paragraphs(string $page): array {
        $manager = get_string_manager();
        $out = [];
        for ($i = 1; $manager->string_exists("help_{$page}_{$i}", 'mod_contribution'); $i++) {
            $out[] = get_string("help_{$page}_{$i}", 'mod_contribution');
        }
        return $out;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/help_panel: id, title, paragraphs, links (the pages of the activity's
     *     help).
     */
    public function export_for_template(renderer_base $output): array {
        global $PAGE;
        return [
            'id' => 'mod_contribution-help-' . $this->page,
            'title' => get_string('aboutthispage', 'mod_contribution'),
            'paragraphs' => array_map(fn($text) => ['text' => $text], self::paragraphs($this->page)),
            'links' => $PAGE->cm ? self::links((int)$PAGE->cm->id) : [],
        ];
    }

    /**
     * The links to the activity's help pages, for the panel and for the pages that show an example.
     *
     * @param int $cmid The course module.
     * @return array [{url, text}]
     */
    public static function links(int $cmid): array {
        $links = [];
        foreach (['marks' => 'howmarks', 'words' => 'glossary'] as $topic => $string) {
            $links[] = ['url' => (new \moodle_url('/mod/contribution/help.php', ['id' => $cmid, 'topic' => $topic]))->out(false),
                'text' => get_string($string, 'mod_contribution')];
        }
        return $links;
    }
}
