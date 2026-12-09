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

namespace mod_contribution\cli;

use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\templates\templates as store;

/**
 * Templates from the command line (cli/templates.php, M7; Section 17.2): the templates an activity's course offers, saving
 * the activity's setup as a template, using a template for an activity without rounds, export to and import from a .json
 * file, renaming, deleting and sharing with the site. Each action calls the class the page templates.php calls and needs
 * what the page needs (local\features: templates, template_save, template_apply; the template's level in the class).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class templates extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'templates';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'list' => ['cmid!'],
            'save' => ['cmid!', 'level!', 'name!', 'description', 'withname'],
            'apply' => ['cmid!', 'templateid!', 'confirm'],
            'export' => ['cmid!', 'templateid!'],
            'import' => ['cmid!', 'level!', 'file!', 'name'],
            'rename' => ['cmid!', 'templateid!', 'name!', 'description'],
            'delete' => ['cmid!', 'templateid!', 'confirm'],
            'share' => ['cmid!', 'templateid!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        $feature = ['apply' => 'template_apply', 'save' => 'template_save'][$action] ?? 'templates';
        return \mod_contribution\local\features::CAPABILITIES[$feature];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed The result.
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $actor = (int)$this->user->id;
        $courseid = (int)$cm->course;
        $feature = ['apply' => 'template_apply', 'save' => 'template_save'][$action] ?? 'templates';
        features::require_feature($feature, $contribution, $cm, $context, $actor);
        $template = null;
        if (isset($options['templateid'])) {
            $template = store::get_if_offered((int)$options['templateid'], $courseid);
            if (!$template) {
                throw new refused('err_template_missing');
            }
        }
        switch ($action) {
            case 'list':
                return array_values(array_map(fn($row) => ['id' => (int)$row->id, 'name' => (string)$row->name,
                    'level' => store::level($row), 'description' => (string)$row->description,
                    'manage' => store::can_manage($row, $courseid, $actor)], store::for_course($courseid)));
            case 'save':
                $saved = store::save_from_activity(
                    $contribution,
                    (string)$options['level'],
                    (string)$options['name'],
                    (string)($options['description'] ?? ''),
                    !empty($options['withname']),
                    $actor
                );
                return ['id' => (int)$saved->id, 'name' => (string)$saved->name, 'level' => store::level($saved)];
            case 'apply':
                self::require_confirm($options);
                $contribution = store::apply_settings($contribution, $template);
                return (array)store::apply_rounds($contribution, $template);
            case 'export':
                return json_decode(store::export($template), true);
            case 'import':
                $file = (string)$options['file'];
                if (!is_readable($file)) {
                    throw new refused('err_cli_value', 'file');
                }
                $json = (string)file_get_contents($file);
                $name = (string)($options['name'] ?? '');
                $imported = store::import((string)$options['level'], $courseid, $json, $actor, $name);
                return ['id' => (int)$imported->id, 'name' => (string)$imported->name, 'level' => store::level($imported)];
            case 'rename':
                $description = (string)($options['description'] ?? $template->description);
                $renamed = store::rename($template, $courseid, (string)$options['name'], $description, $actor);
                return ['id' => (int)$renamed->id, 'name' => (string)$renamed->name];
            case 'delete':
                self::require_confirm($options);
                store::delete($template, $courseid, $actor);
                return ['deleted' => (int)$template->id];
            case 'share':
                $shared = store::share($template, $courseid, $actor);
                return ['id' => (int)$shared->id, 'name' => (string)$shared->name, 'level' => store::level($shared)];
        }
        return null;
    }
}
