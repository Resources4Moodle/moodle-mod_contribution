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

use html_writer;
use moodle_url;
use stdClass;

/**
 * The steps of one action on many items (SPEC 23.8, 23.11): the confirmation that names what will be done and to how
 * many, carrying the selection in hidden fields, and the summary of what was done and what was refused, with each
 * refusal's reason. Shared by the flags page's decisions and the bulk actions of the other pages.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class decision_steps {
    /**
     * The confirmation: a sentence, then a form that sends the same values again with confirm=1, or goes back.
     *
     * @param moodle_url $action Where the form goes.
     * @param string $question What will be done, in a sentence.
     * @param array $fields name => value (a value may be a list: sent as name[]), the selection and the choices.
     * @param moodle_url $cancel Where "Cancel" goes.
     * @param string $extra Fields to fill in before confirming (HTML), such as a note.
     * @return string HTML.
     */
    public static function confirm(
        moodle_url $action,
        string $question,
        array $fields,
        moodle_url $cancel,
        string $extra = ''
    ): string {
        $hidden = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
        foreach ($fields as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => is_array($value) ? $name . '[]'
                    : $name, 'value' => (string)$item]);
            }
        }
        $buttons = html_writer::tag('button', get_string('bulk_confirm', 'mod_contribution'), ['type' => 'submit',
            'class' => 'btn btn-primary me-2']) . html_writer::link(
                $cancel,
                get_string('cancel'),
                ['class' => 'btn btn-secondary']
            );
        return html_writer::div(html_writer::tag('p', s($question)), 'alert alert-warning', ['role' => 'alert'])
            . html_writer::tag('form', $hidden . $extra . $buttons, ['method' => 'post', 'action' => $action->out(false),
                'data-region' => 'mod_contribution-bulkconfirm']);
    }

    /**
     * The summary: what was done, then each refusal with its reason.
     *
     * @param string $done What was done, in a sentence.
     * @param stdClass[] $refused Items {item, reason}.
     * @param moodle_url $back Where "Continue" goes.
     * @return string HTML.
     */
    public static function result(string $done, array $refused, moodle_url $back): string {
        $out = html_writer::div(
            html_writer::tag('p', s($done), ['class' => 'mb-0']),
            'alert alert-success',
            ['data-region' => 'mod_contribution-bulkdone']
        );
        if ($refused) {
            $items = array_map(fn($r) => get_string('bulk_refused_item', 'mod_contribution', (object)['item' => $r->item,
                'reason' => $r->reason]), $refused);
            $out .= html_writer::div(
                html_writer::tag(
                    'p',
                    get_string('bulk_refused', 'mod_contribution', count($refused)),
                    ['class' => 'mb-1']
                ) . html_writer::alist(array_map('s', $items)),
                'alert alert-warning',
                ['data-region' => 'mod_contribution-bulkrefused']
            );
        }
        return $out . html_writer::link($back, get_string('continue'), ['class' => 'btn btn-primary']);
    }
}
