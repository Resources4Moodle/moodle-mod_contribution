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

use mod_contribution\local\bulk\provider;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * The list of a page's bulk actions (SPEC 23.11, template mod_contribution/bulk_page): the filters, the items that match
 * them with a check box each (a page of PERPAGE), "every item that matches the filters", the action with its note and
 * value, and the button that leads to the confirmation.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bulk_page implements renderable, templatable {
    /** @var int Items on a page of the list. */
    const PERPAGE = 100;

    /** @var provider The page's items and actions. */
    protected $provider;
    /** @var int The page of the list. */
    protected $page;

    /**
     * Sets the list up.
     *
     * @param provider $provider The page's items and actions.
     * @param int $page The page of the list.
     */
    public function __construct(provider $provider, int $page = 0) {
        $this->provider = $provider;
        $this->page = max(0, $page);
    }

    /**
     * The button that leads from a page to its bulk actions.
     *
     * @param moodle_url $url The page's address with do=bulk.
     * @param string $label The button's words, a string of mod_contribution ("Act on several at once" by default).
     * @return string HTML.
     */
    public static function link(moodle_url $url, string $label = 'bulk_link'): string {
        return \html_writer::div(\html_writer::link(
            $url,
            get_string($label, 'mod_contribution'),
            ['class' => 'btn btn-secondary']
        ), 'mb-3', ['data-region' => 'mod_contribution-bulklink']);
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output The renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $url = $this->provider->bulk_url();
        $filters = $this->provider->get_filters();
        $choices = $this->provider->filter_choices();
        $selects = [];
        $hidden = [];
        foreach ($url->params() as $name => $value) {
            if (!isset($choices[$name])) {
                $hidden[] = ['name' => $name, 'value' => $value];
            }
        }
        foreach ($choices as $name => $options) {
            $selects[] = ['name' => $name, 'id' => 'mod_contribution-bulkfilter-' . $name,
                'label' => get_string('bulk_filter_' . $name, 'mod_contribution'),
                'options' => array_map(fn($value, $label) => ['value' => $value, 'label' => $label,
                    'selected' => (string)$value === (string)($filters[$name] ?? '')], array_keys($options), $options)];
        }
        $items = $this->provider->items();
        $total = count($items);
        $shown = array_slice($items, $this->page * self::PERPAGE, self::PERPAGE, true);
        $rows = [];
        foreach ($shown as $id => $label) {
            $rows[] = ['id' => (string)$id, 'label' => $label, 'inputid' => 'mod_contribution-bulkitem-' . $id];
        }
        $actions = [];
        $hasvalue = false;
        foreach ($this->provider->actions() as $action => $info) {
            $actions[] = ['value' => $action, 'label' => $info->label];
            $hasvalue = $hasvalue || !empty($info->value);
        }
        $paging = $total > self::PERPAGE ? $output->render(new \paging_bar($total, $this->page, self::PERPAGE, $url)) : '';
        return [
            'filteraction' => $url->out_omit_querystring(),
            'hidden' => $hidden,
            'filters' => $selects,
            'hasfilters' => !empty($selects),
            'found' => get_string('bulk_found', 'mod_contribution', $total),
            'items' => $rows,
            'hasitems' => !empty($rows),
            'paging' => $paging,
            'postaction' => $url->out(false),
            'sesskey' => sesskey(),
            'actions' => $actions,
            'hasactions' => !empty($actions),
            'hasvalue' => $hasvalue,
            'back' => $this->provider->page_url()->out(false),
            'page' => $this->provider->get_name(),
            'selectclass' => theme_classes::select(),
        ];
    }
}
