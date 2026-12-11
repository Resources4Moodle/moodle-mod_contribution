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

namespace mod_contribution\local\integrity;

/**
 * The integrity and collusion checks of Section 11: which there are, whether each is used, and their thresholds.
 *
 * Each check is a class in this namespace extending check_base. Whether a check runs and its thresholds are site
 * settings (Site administration > Plugins > Activity modules > Contribution 360 > Integrity checks); every check is on
 * by default with the SPEC's thresholds. A check only writes flags for a teacher: it never changes a grade (D12).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checks {
    /** @var string[] The checks, in the order of Section 11: the switch's key is "integrity_" and the name. */
    const NAMES = ['reciprocity', 'identical', 'consensus', 'insideoutside', 'timing', 'textsimilarity', 'flatshares',
        'favour', 'blocs', 'scapegoat', 'evidence', 'patterns'];

    /** @var array The shipped site defaults: each check's switch, then its thresholds (Section 11, SPEC 23.7). */
    const DEFAULTS = [
        'integrity_reciprocity' => 1,
        'integrity_reciprocity_rounds' => 2,
        'integrity_identical' => 1,
        'integrity_identical_raters' => 3,
        'integrity_consensus' => 1,
        'integrity_consensus_tau' => -0.2,
        'integrity_consensus_w' => 0.2,
        'integrity_insideoutside' => 1,
        'integrity_insideoutside_rho' => 0.0,
        'integrity_insideoutside_gap' => 0.5,
        'integrity_timing' => 1,
        'integrity_timing_seconds' => 120,
        'integrity_timing_members' => 3,
        'integrity_textsimilarity' => 1,
        'integrity_textsimilarity_min' => 0.8,
        // Release 1.0.3, part B (SPEC 23.7, the owner's E1 to E5).
        'integrity_flatshares' => 1,
        'integrity_flatshares_spread' => 5.0,
        'integrity_flatshares_team' => 60,
        'integrity_favour' => 1,
        'integrity_favour_residual' => 0.4,
        'integrity_blocs' => 1,
        'integrity_blocs_tolerance' => 0.05,
        'integrity_blocs_share' => 25,
        'integrity_scapegoat' => 1,
        'integrity_scapegoat_gap' => 0.4,
        'integrity_evidence' => 1,
        'integrity_patterns' => 1,
        'integrity_patterns_rounds' => 2,
    ];

    /** @var array The thresholds' limits and types: [lowest, highest, PARAM type]. */
    const LIMITS = [
        'integrity_reciprocity_rounds' => [1, 100, PARAM_INT],
        'integrity_identical_raters' => [2, 1000, PARAM_INT],
        'integrity_consensus_tau' => [-1, 1, PARAM_FLOAT],
        'integrity_consensus_w' => [0, 1, PARAM_FLOAT],
        'integrity_insideoutside_rho' => [-1, 1, PARAM_FLOAT],
        'integrity_insideoutside_gap' => [0, 1, PARAM_FLOAT],
        'integrity_timing_seconds' => [1, 86400, PARAM_INT],
        'integrity_timing_members' => [2, 1000, PARAM_INT],
        'integrity_textsimilarity_min' => [0, 1, PARAM_FLOAT],
        'integrity_flatshares_spread' => [0, 100, PARAM_FLOAT],
        'integrity_flatshares_team' => [1, 100, PARAM_INT],
        'integrity_favour_residual' => [0, 5, PARAM_FLOAT],
        'integrity_blocs_tolerance' => [0, 1, PARAM_FLOAT],
        'integrity_blocs_share' => [1, 100, PARAM_INT],
        'integrity_scapegoat_gap' => [0.05, 5, PARAM_FLOAT],
        'integrity_patterns_rounds' => [2, 100, PARAM_INT],
    ];

    /**
     * A setting's value: the site's, or the shipped default when the site has none.
     *
     * @param string $name A key of DEFAULTS.
     * @return float
     */
    public static function setting(string $name): float {
        $value = get_config('mod_contribution', $name);
        return $value === false || $value === null || $value === '' ? (float)self::DEFAULTS[$name] : (float)$value;
    }

    /**
     * Whether a check is used on this site.
     *
     * @param string $name One of NAMES.
     * @return bool
     */
    public static function enabled(string $name): bool {
        return self::setting('integrity_' . $name) > 0;
    }

    /**
     * The checks the site uses.
     *
     * @return string[]
     */
    public static function enabled_names(): array {
        return array_values(array_filter(self::NAMES, [self::class, 'enabled']));
    }
}
