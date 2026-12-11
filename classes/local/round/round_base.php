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

use mod_contribution\local\rules\allocation;
use MoodleQuickForm;
use stdClass;

/**
 * Base of a round type (Section 3's contract, kept as plain classes: docs/DECISIONS.md, R1-02).
 *
 * The four types live in local\round\type and are listed by local\round\type\registry. The core
 * module owns rounds, rules and allocation; a type says which presets fit it, what its rounds
 * default to, who in it is expected to be rated, how many raters its default rules give a person,
 * and what extra warnings its allocation can raise. The value stored in contribution_round.roundtype
 * is the type's NAME.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class round_base {
    /** @var string The type's name, as stored in contribution_round.roundtype; each type sets it. */
    const NAME = '';

    /**
     * The type's name, e.g. "inteam".
     *
     * @return string
     */
    public function get_type(): string {
        return static::NAME;
    }

    /**
     * The type's display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('roundtype_' . $this->get_type(), 'mod_contribution');
    }

    /**
     * One sentence describing the type, for the round form and the help.
     *
     * @return string
     */
    public function get_description(): string {
        return get_string('roundtype_' . $this->get_type() . '_desc', 'mod_contribution');
    }

    /**
     * The rule preset a new round of this type starts with (Section 6.1).
     *
     * @return string A preset key.
     */
    abstract public function get_default_preset(): string;

    /**
     * The built-in presets this type may use (site presets name their types themselves).
     *
     * @return string[] Preset keys.
     */
    abstract public function get_allowed_presets(): array;

    /**
     * Whether rounds of this type are feedback only by default (they do not count for the grade).
     *
     * @return bool
     */
    public function is_feedback_only_default(): bool {
        return false;
    }

    /**
     * The variable name suggested for a round of this type in formulas: rounds A (within team),
     * B (cross-team), C (self) and D (lead) of the specification (Section 2).
     *
     * @return string
     */
    abstract public function get_variable_name(): string;

    /**
     * How many raters the type's default rules give each person rated, when that number is fixed
     * by the type (self and lead rounds: one). The minimum number of raters that applies to a round is
     * the lower of this and the participation policy's minimum (finding C10); null means the policy
     * alone decides.
     *
     * @return int|null
     */
    public function default_raters(): ?int {
        return null;
    }

    /**
     * Whether the type's raters come from the person's own team, so that a team of one leaves its
     * member without a rater (the "team of one" check). True except for cross-team rounds.
     *
     * @return bool
     */
    public function rates_own_team(): bool {
        return true;
    }

    /**
     * Whether people rate members of other teams in this type's rounds, so that two teams could rate each
     * other both ways and the round shows the mutual grading switch (D24). False for the types whose
     * raters come from their own team; such a round still shows the switch when its rules name other teams.
     *
     * @return bool
     */
    public function rates_other_teams(): bool {
        return false;
    }

    /**
     * Adds the type's own fields to the round form (none by default).
     *
     * @param MoodleQuickForm $mform The form.
     * @return void
     */
    public function extend_settings_form(MoodleQuickForm $mform): void {
    }

    /**
     * Extra warnings for an allocation of this type (Section 7.4); none by default.
     *
     * @param allocation $a The allocation, with its round and membership.
     * @return \mod_contribution\local\rules\warning[]
     */
    public function validate_allocation(allocation $a): array {
        return [];
    }

    /**
     * Whether raters see the contribution statements of the people they rate (Sections 6.1 and 8.5:
     * cross-team rounds, where raters do not see the team's work from inside).
     *
     * @return bool
     */
    public function shows_statements(): bool {
        return false;
    }

    /**
     * Whether people may rate themselves in this type (only the self type).
     *
     * @return bool
     */
    public function allows_self(): bool {
        return false;
    }

    /**
     * Whether a participant is expected to receive ratings in a round of this type; the
     * "no raters" and "below minimum" warnings consider only these people.
     *
     * @param stdClass $participant {userid, groupid, islead}
     * @return bool
     */
    public function is_expected_ratee(stdClass $participant): bool {
        return true;
    }

    /**
     * Field values a new round of this type starts with, on top of the site defaults. The preset is the type's own
     * default when the site offers it, else the first one it offers for the type, else Custom (audit item #52).
     *
     * @return array Field => value.
     */
    public function get_type_defaults(): array {
        $defaults = [
            'countsforgrade' => $this->is_feedback_only_default() ? 0 : 1,
            'preset' => \mod_contribution\local\rules\presets::default_for($this),
        ];
        if (!$this->asks_evidence()) {
            // The two nominations are about team-mates (SPEC 23.4): other types start without them.
            $defaults['nominations'] = 0;
        }
        return $defaults;
    }

    /**
     * Whether a new round of this type starts with the site's evidence questions and the nominations (SPEC 23.3,
     * 23.4, DECISIONS R103-B-05): the questions are about team-mates, so only the within-team round does.
     *
     * @return bool
     */
    public function asks_evidence(): bool {
        return false;
    }
}
