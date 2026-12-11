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

use moodle_url;
use Throwable;

/**
 * A plain page instead of an error page, for a page someone may not use or an address that leads nowhere (LK-01).
 *
 * A refusal is not a fault. Every page of the activity calls start() right after Moodle's setup, so that a refusal
 * (the exception refused, thrown by local\features or by the code a page calls), an unknown action, an id from the
 * address that is not of this activity, a missing part of the address, an expired form or a missing capability shows
 * the activity's own page frame with the heading "This page is not available to you", the reason and one button back.
 * The page is the same on every debugging level and is sent with HTTP 200, like core's notice(): a 403 or 404 could be
 * replaced by the web server's own error page.
 *
 * Every other exception is a fault and goes on, unchanged, to Moodle's own handler (with the developer's page where
 * debugging asks for it). Web services, the command line and tests never call start(): there a refusal stays an
 * exception, as local\features::require_feature() throws it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_guard {
    /** Error codes of an address that leads nowhere: an unknown action, a missing parameter, an unknown activity. */
    const ADDRESS_ERRORS = ['invalidaction', 'missingparam', 'invalidcoursemodule', 'invalidcoursemoduleid', 'invalidcourseid'];

    /** @var callable|null Moodle's handler, for every exception that is a fault. */
    protected static $next = null;

    /**
     * Takes over the page's uncaught exceptions; called by each page right after config.php and lib.php.
     *
     * @param bool|null $web Whether this is a web page; by default worked out (not the command line, an AJAX or web
     *     service request, or a unit test). Given only by a unit test.
     * @return void
     */
    public static function start(?bool $web = null): void {
        if ($web !== null && (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST)) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        $service = defined('WS_SERVER') && WS_SERVER;
        $web = $web ?? !(CLI_SCRIPT || AJAX_SCRIPT || $service || (defined('PHPUNIT_TEST') && PHPUNIT_TEST));
        if (!$web) {
            return;
        }
        $previous = set_exception_handler([self::class, 'handle']);
        self::$next = $previous ?: 'default_exception_handler';
    }

    /**
     * Shows the plain page for a refusal or an address that leads nowhere; passes everything else on to Moodle.
     *
     * @param Throwable $e The uncaught exception.
     * @return void
     */
    public static function handle(Throwable $e): void {
        global $PAGE, $OUTPUT;
        $plain = null;
        try {
            $plain = self::plain($e);
        } catch (Throwable $ignored) {
            $plain = null;
        }
        if ($plain === null) {
            call_user_func(self::$next ?: 'default_exception_handler', $e);
            return;
        }
        // A missing record may be damaged data, not only a wrong address: leave a trace as core's handler does (QA-15).
        self::log_missing($e);
        try {
            // As Moodle's own handler does first: nothing half-written stays in the database.
            abort_all_db_transactions();
            if (!$PAGE->headerprinted) {
                // Sets the system context only when require_login() has not set one (core's way for error pages).
                $PAGE->set_context(null);
                if (!$PAGE->has_set_url()) {
                    $PAGE->set_url(self::home());
                }
                if ($PAGE->cm) {
                    $PAGE->set_pagelayout('incourse');
                    $PAGE->activityheader->disable();
                }
                $PAGE->set_title(get_string('page_unavailable', 'mod_contribution'));
                if ((int)$PAGE->course->id > SITEID) {
                    $PAGE->set_heading(format_string($PAGE->course->fullname));
                }
                echo $OUTPUT->header();
            } else {
                echo $OUTPUT->container_end_all(false);
            }
            echo self::content($plain->reason, $plain->back);
            echo $OUTPUT->footer();
        } catch (Throwable $fault) {
            // The plain page itself failed: Moodle's handler shows the original exception.
            call_user_func(self::$next ?: 'default_exception_handler', $e);
        }
    }

    /**
     * Writes a missing record behind a page to the PHP error log (QA-15), as Moodle's default_exception_handler() writes
     * the exceptions it handles: only for a dml_missing_record_exception (an id that is not there, or damaged data;
     * never for a refusal, a missing capability, an expired form or an unknown action), and only when debugging is at
     * least minimal. One entry: the page's address without its query string, the exception's message and debug
     * information, and the backtrace as core formats it. The page shown stays the same.
     *
     * @param Throwable $e The exception.
     * @return string|null The entry written, or null when none was.
     */
    public static function log_missing(Throwable $e): ?string {
        global $PAGE, $FULLME;
        if (!($e instanceof \dml_missing_record_exception) || !debugging('', DEBUG_MINIMAL)) {
            return null;
        }
        $info = get_exception_info($e);
        $address = $PAGE->has_set_url() ? $PAGE->url->out_omit_querystring() : strtok((string)($FULLME ?? ''), '?');
        $entry = 'Contribution 360 page ' . $address . ': ' . $info->message . ' Debug: ' . $info->debuginfo . "\n"
            . format_backtrace($info->backtrace, true);
        // The PHP error log, where Moodle's default_exception_handler() writes the exceptions it handles (QA-15).
        // phpcs:ignore -- debugging() would not reach the log at minimal debugging, which is the condition here.
        error_log($entry);
        return $entry;
    }

    /**
     * Whether an exception gets the plain page, and with which reason and way back; null for a fault.
     *
     * @param Throwable $e The exception.
     * @return \stdClass|null Object with reason (text) and back (moodle_url), or null.
     */
    public static function plain(Throwable $e): ?\stdClass {
        global $PAGE;
        if ($e instanceof refused) {
            $back = $e->link !== '' ? new moodle_url($e->link) : self::home();
            return (object)['reason' => $e->getMessage(), 'back' => $back];
        }
        if ($e instanceof \required_capability_exception) {
            // A guest's missing capability is Moodle's to handle: it offers the login page.
            if (!isloggedin() || isguestuser()) {
                return null;
            }
            $toactivity = $PAGE->cm && ($e->a ?? '') !== get_capability_string('mod/contribution:view');
            return (object)[
                'reason' => get_string('err_feature_capability', 'mod_contribution'),
                'back' => $toactivity ? self::activity() : self::course(),
            ];
        }
        if ($e instanceof \dml_missing_record_exception) {
            return (object)['reason' => get_string('err_page_address', 'mod_contribution'), 'back' => self::home()];
        }
        // Moodle's plain exception only (its subclasses, such as a coding error, are faults); named either way since 4.5.
        if (in_array(get_class($e), ['moodle_exception', 'core\exception\moodle_exception'], true)) {
            if ($e->errorcode === 'invalidsesskey') {
                return (object)['reason' => get_string('err_page_expired', 'mod_contribution'), 'back' => self::home()];
            }
            if (in_array($e->errorcode, self::ADDRESS_ERRORS, true)) {
                return (object)['reason' => get_string('err_page_address', 'mod_contribution'), 'back' => self::home()];
            }
        }
        return null;
    }

    /**
     * The page's content: the heading, the reason and the button back.
     *
     * @param string $reason The reason, as plain text.
     * @param moodle_url $back Where the button leads.
     * @return string HTML.
     */
    public static function content(string $reason, moodle_url $back): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template('mod_contribution/page_unavailable', [
            'heading' => get_string('page_unavailable', 'mod_contribution'),
            'reason' => $reason,
            'backurl' => $back->out(false),
            'backlabel' => self::back_label($back),
        ]);
    }

    /**
     * The button's words for where it leads.
     *
     * @param moodle_url $back Where the button leads.
     * @return string
     */
    public static function back_label(moodle_url $back): string {
        $path = $back->get_path(false);
        if (substr($path, -strlen('/course/view.php')) === '/course/view.php') {
            return get_string('page_back_course', 'mod_contribution');
        }
        if (substr($path, -strlen('/mod/contribution/view.php')) === '/mod/contribution/view.php' && !$back->get_param('action')) {
            return get_string('page_back_activity', 'mod_contribution');
        }
        if ($back->compare(new moodle_url('/'), URL_MATCH_BASE)) {
            return get_string('page_back_site', 'mod_contribution');
        }
        return get_string('back');
    }

    /**
     * The nearest way back the page knows: the activity, else the course, else the site's home.
     *
     * @return moodle_url
     */
    protected static function home(): moodle_url {
        global $PAGE;
        return $PAGE->cm ? self::activity() : self::course();
    }

    /**
     * The activity's main page, or the course's when the page knows no activity.
     *
     * @return moodle_url
     */
    protected static function activity(): moodle_url {
        global $PAGE;
        return $PAGE->cm ? new moodle_url('/mod/contribution/view.php', ['id' => (int)$PAGE->cm->id]) : self::course();
    }

    /**
     * The course's page, or the site's home when the page knows no course.
     *
     * @return moodle_url
     */
    protected static function course(): moodle_url {
        global $PAGE;
        $courseid = $PAGE->cm ? (int)$PAGE->cm->course : (int)$PAGE->course->id;
        return $courseid > SITEID ? new moodle_url('/course/view.php', ['id' => $courseid]) : new moodle_url('/');
    }
}
