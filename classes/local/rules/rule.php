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

namespace mod_contribution\local\rules;

use stdClass;

/**
 * One row of a round's rule table (Section 7.1): [rater set] must / may / cannot rate [person-rated set] [scope].
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rule {
    /** @var string Pairs the rater must rate; they count towards completion. */
    const MUST = 'must';
    /** @var string Pairs offered as optional. */
    const MAY = 'may';
    /** @var string Pairs that are removed; cannot always wins. */
    const CANNOT = 'cannot';

    /** @var string[] Effects, in display order. */
    const EFFECTS = [self::MUST, self::MAY, self::CANNOT];

    /** @var string[] Rater set types offered (Section 7.1). 'cohortgroup' is in Section 4 but never defined; not offered. */
    const RATER_SETS = ['all', 'group', 'grouping', 'role', 'lead', 'nonlead'];

    /** @var string[] Person-rated set types (Section 7.1). */
    const RATEE_SETS = ['all', 'samegroup', 'othergroups_grouping', 'group', 'grouping', 'role', 'lead', 'nonlead', 'self'];

    /** @var string[] Set types whose parameter is an id: set type => kind of id. */
    const PARAM_KINDS = ['group' => 'group', 'grouping' => 'grouping', 'role' => 'role'];

    /** @var string[] Scopes (Section 7.1). */
    const SCOPES = ['all', 'randomn', 'roundrobin', 'paired'];

    /** @var string[] Person-rated sets that name the rater's own team or the rater: team scopes make no sense there. */
    const OWN_TEAM_SETS = ['samegroup', 'self'];

    /** @var int The record id, 0 for a rule not yet saved. */
    public $id = 0;
    /** @var string Who rates. */
    public $ratersettype = 'all';
    /** @var int|null Group, grouping or role id for the rater set. */
    public $raterparam = null;
    /** @var string must, may or cannot. */
    public $effect = self::MUST;
    /** @var string Who is rated. */
    public $rateesettype = 'samegroup';
    /** @var int|null Group, grouping or role id for the person-rated set. */
    public $rateeparam = null;
    /** @var string all, randomn, roundrobin or paired. */
    public $scope = 'all';
    /** @var int|null N for randomn. */
    public $scopen = null;
    /** @var bool False when a restore could not map the parameter (Section 17.1). */
    public $enabled = true;
    /** @var int Position in the table. */
    public $sortorder = 0;

    /**
     * Builds a rule from a record or array with the contribution_rule fields.
     *
     * @param array|stdClass $data The fields.
     * @return self
     */
    public static function from_record($data): self {
        $data = (object)$data;
        $rule = new self();
        $rule->id = (int)($data->id ?? 0);
        $rule->ratersettype = (string)($data->ratersettype ?? 'all');
        $rule->raterparam = empty($data->raterparam) ? null : (int)$data->raterparam;
        $rule->effect = (string)($data->effect ?? self::MUST);
        $rule->rateesettype = (string)($data->rateesettype ?? 'samegroup');
        $rule->rateeparam = empty($data->rateeparam) ? null : (int)$data->rateeparam;
        $rule->scope = (string)($data->scope ?? 'all');
        $rule->scopen = empty($data->scopen) ? null : (int)$data->scopen;
        $rule->enabled = !isset($data->enabled) || !empty($data->enabled);
        $rule->sortorder = (int)($data->sortorder ?? 0);
        if (!array_key_exists($rule->ratersettype, self::PARAM_KINDS)) {
            $rule->raterparam = null;
        }
        if (!array_key_exists($rule->rateesettype, self::PARAM_KINDS)) {
            $rule->rateeparam = null;
        }
        if ($rule->effect === self::CANNOT) {
            // Scope only chooses teams among pairs to add; a cannot row removes every pair it matches.
            $rule->scope = 'all';
        }
        if ($rule->scope !== 'randomn') {
            $rule->scopen = null;
        }
        return $rule;
    }

    /**
     * The row as a record for contribution_rule.
     *
     * @param int $roundid The round.
     * @return stdClass
     */
    public function to_record(int $roundid): stdClass {
        return (object)[
            'roundid' => $roundid,
            'sortorder' => $this->sortorder,
            'ratersettype' => $this->ratersettype,
            'raterparam' => $this->raterparam,
            'effect' => $this->effect,
            'rateesettype' => $this->rateesettype,
            'rateeparam' => $this->rateeparam,
            'scope' => $this->scope,
            'scopen' => $this->scopen,
            'enabled' => $this->enabled ? 1 : 0,
        ];
    }

    /**
     * The meaningful part of the row, for comparing with a preset.
     *
     * @return array
     */
    public function signature(): array {
        return [$this->ratersettype, (int)$this->raterparam, $this->effect, $this->rateesettype, (int)$this->rateeparam,
            $this->scope, (int)$this->scopen];
    }

    /**
     * Checks the row.
     *
     * @param bool $allowself Whether the round type lets people rate themselves (only the self type).
     * @param int $courseid The course, to check that group, grouping and role parameters belong to it.
     * @return string[] Error string identifiers (in mod_contribution) with no placeholders; empty when valid.
     */
    public function validate(bool $allowself, int $courseid): array {
        global $DB;
        $errors = [];
        if (!in_array($this->ratersettype, self::RATER_SETS, true)) {
            $errors[] = 'err_rule_raterset';
        }
        if (!in_array($this->rateesettype, self::RATEE_SETS, true)) {
            $errors[] = 'err_rule_rateeset';
        }
        if (!in_array($this->effect, self::EFFECTS, true)) {
            $errors[] = 'err_rule_effect';
        }
        if (!in_array($this->scope, self::SCOPES, true)) {
            $errors[] = 'err_rule_scope';
        }
        if ($this->rateesettype === 'self' && !$allowself) {
            $errors[] = 'err_rule_self';
        }
        if ($this->scope !== 'all' && in_array($this->rateesettype, self::OWN_TEAM_SETS, true)) {
            $errors[] = 'err_rule_scopeownteam';
        }
        if ($this->scope === 'randomn' && (int)$this->scopen < 1) {
            $errors[] = 'err_rule_scopen';
        }
        foreach (['ratersettype' => 'raterparam', 'rateesettype' => 'rateeparam'] as $typefield => $paramfield) {
            $kind = self::PARAM_KINDS[$this->$typefield] ?? null;
            if ($kind === null) {
                continue;
            }
            if (empty($this->$paramfield)) {
                $errors[] = 'err_rule_param';
                continue;
            }
            $id = (int)$this->$paramfield;
            $exists = match ($kind) {
                'group' => $DB->record_exists('groups', ['id' => $id, 'courseid' => $courseid]),
                'grouping' => $DB->record_exists('groupings', ['id' => $id, 'courseid' => $courseid]),
                default => $DB->record_exists('role', ['id' => $id]),
            };
            if (!$exists) {
                $errors[] = 'err_rule_paramgone';
            }
        }
        return array_values(array_unique($errors));
    }

    /**
     * Tells whether the row adds pairs (must or may) and is in use.
     *
     * @return bool
     */
    public function adds_pairs(): bool {
        return $this->enabled && $this->effect !== self::CANNOT;
    }

    /**
     * The row as a plain sentence, e.g. "Everyone must rate their own team".
     *
     * @param array $names Names of groups, groupings and roles, as ['group' => [id => name], 'grouping' => ..., 'role' => ...].
     * @return string
     */
    public function to_sentence(array $names = []): string {
        $a = new stdClass();
        $a->raters = self::set_label('rater', $this->ratersettype, $this->raterparam, $names);
        $a->ratees = self::set_label('ratee', $this->rateesettype, $this->rateeparam, $names);
        $a->n = (int)$this->scopen;
        $effect = get_string('ruleeffect_' . $this->effect, 'mod_contribution', $a);
        $scope = $this->scope === 'all' ? '' : get_string('rulescope_' . $this->scope . '_sentence', 'mod_contribution', $a);
        $sentence = get_string('rulesentence', 'mod_contribution', (object)[
            'raters' => $a->raters, 'effect' => $effect, 'ratees' => $a->ratees, 'scope' => $scope,
        ]);
        if (!$this->enabled) {
            $sentence = get_string('ruledisabled_sentence', 'mod_contribution', $sentence);
        }
        return $sentence;
    }

    /**
     * A set as words: "Everyone", "Members of Team 1", "their own team" ...
     *
     * @param string $side 'rater' or 'ratee'.
     * @param string $type The set type.
     * @param int|null $param The parameter id.
     * @param array $names Names by kind and id.
     * @return string
     */
    public static function set_label(string $side, string $type, ?int $param, array $names = []): string {
        $kind = self::PARAM_KINDS[$type] ?? null;
        $a = '';
        if ($kind !== null) {
            $a = $names[$kind][(int)$param] ?? get_string('unknownitem', 'mod_contribution', (int)$param);
        }
        $key = 'set_' . $side . '_' . $type;
        if (!get_string_manager()->string_exists($key, 'mod_contribution')) {
            return $type;
        }
        return get_string($key, 'mod_contribution', $a);
    }
}
