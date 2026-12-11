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

namespace mod_contribution\local\bulk;

use context_module;
use mod_contribution\local\refused;
use moodle_url;
use stdClass;

/**
 * The items of one page that a teacher acts on many at a time (SPEC 23.11, the owner's "a bulk action (check boxes,
 * filters) will speed up the administration of courses"): what the page lists with its filters, the actions the teacher
 * may take, each item's own check (capability, group limits, state) and the action on one item through the page's own
 * single action, so every item logs its own event and nothing a single action would refuse is done.
 *
 * Each page has its provider in this namespace; local\bulk\runner runs an action over a selection.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class provider {
    /** @var string[] The pages with bulk actions, in the order of the activity's navigation. */
    const PAGES = ['review', 'excusals', 'overrides', 'overrides_add', 'moderation', 'appeals', 'allocation'];

    /** @var string[] The names of the page's filters. */
    const FILTERS = [];

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The teacher. */
    protected $viewer;
    /** @var int[]|null The teacher's groups when limited to them, or null. */
    protected $allowed;
    /** @var array The filters, cleaned. */
    protected $filters;

    /**
     * Sets the provider up.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param array $filters The filters asked for.
     */
    public function __construct(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $viewer,
        ?array $allowed,
        array $filters = []
    ) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->viewer = $viewer;
        $this->allowed = $allowed;
        $this->filters = $this->clean_filters($filters);
    }

    /**
     * The provider of a page.
     *
     * @param string $page One of PAGES.
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param array $filters The filters asked for.
     * @return self
     * @throws refused For an unknown page.
     */
    public static function for_page(
        string $page,
        stdClass $contribution,
        $cm,
        context_module $context,
        int $viewer,
        ?array $allowed,
        array $filters = []
    ): self {
        if (!in_array($page, self::PAGES, true)) {
            throw new refused('err_bulk_page');
        }
        $class = __NAMESPACE__ . '\\' . $page;
        return new $class($contribution, $cm, $context, $viewer, $allowed, $filters);
    }

    /**
     * The page's key, one of PAGES.
     *
     * @return string
     */
    abstract public function get_name(): string;

    /**
     * The feature a person needs to reach the page's bulk actions at all (local\features).
     *
     * @return string
     */
    abstract public function feature(): string;

    /**
     * The page the bulk actions belong to, for "Back" and "Cancel".
     *
     * @return moodle_url
     */
    abstract public function page_url(): moodle_url;

    /**
     * The page's bulk actions with the filters in force: the page with do=bulk.
     *
     * @param array $extra More parameters.
     * @return moodle_url
     */
    public function bulk_url(array $extra = []): moodle_url {
        $filters = array_filter($this->filters, fn($value) => $value !== '' && $value !== 0);
        return new moodle_url($this->page_url(), ['do' => 'bulk'] + $this->url_params() + $filters + $extra);
    }

    /**
     * Parameters the page's bulk address needs besides do=bulk and the filters.
     *
     * @return array
     */
    protected function url_params(): array {
        return [];
    }

    /**
     * The form an action asks its values in, holding the selection, or null when a note and a value are all it needs.
     *
     * @param string $action The action.
     * @param string[] $ids The items selected.
     * @return \moodleform|null
     */
    public function form(string $action, array $ids): ?\moodleform {
        return null;
    }

    /**
     * The filters' choices: name => [value => label]; the first choice ('' or 0) is "all".
     *
     * @return array
     */
    abstract public function filter_choices(): array;

    /**
     * The filters with only valid values.
     *
     * @param array $filters The filters asked for.
     * @return array name => value
     */
    protected function clean_filters(array $filters): array {
        $out = [];
        foreach ($this->filter_names() as $name) {
            $value = $filters[$name] ?? '';
            $out[$name] = is_numeric($value) ? (int)$value : clean_param((string)$value, PARAM_ALPHANUMEXT);
        }
        return $out;
    }

    /**
     * The names of the page's filters.
     *
     * @return string[]
     */
    protected function filter_names(): array {
        return static::FILTERS;
    }

    /**
     * The provider with the filters the request names.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @return static
     */
    public static function from_request(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $viewer,
        ?array $allowed
    ): self {
        return new static($contribution, $cm, $context, $viewer, $allowed, request::filters(static::FILTERS));
    }

    /**
     * The filters in force.
     *
     * @return array
     */
    public function get_filters(): array {
        return $this->filters;
    }

    /**
     * Every item that matches the filters, in the page's order: id => label.
     *
     * @return string[]
     */
    abstract public function items(): array;

    /**
     * The actions the teacher may take here: action => {label, fields} (fields among note, value, dates, roundid).
     *
     * @return stdClass[]
     */
    abstract public function actions(): array;

    /**
     * Why an action's values are refused before any item is touched (a note or a value missing or out of range), or null.
     *
     * @param string $action The action.
     * @param array $params note, value and the values of the action's form.
     * @return string|null An error string identifier of mod_contribution.
     */
    public function check_params(string $action, array $params): ?string {
        return null;
    }

    /**
     * Why an item cannot take an action now, or null.
     *
     * @param string $id The item.
     * @param string $action The action.
     * @return string|null An error string identifier of mod_contribution.
     */
    abstract public function check(string $id, string $action): ?string;

    /**
     * Takes an action on one item, through the page's own single action.
     *
     * @param string $id The item.
     * @param string $action The action.
     * @param array $params note, value, timeopen, timedue, timecutoff, roundid.
     * @return void
     * @throws refused When the single action refuses.
     */
    abstract public function run(string $id, string $action, array $params): void;
}
