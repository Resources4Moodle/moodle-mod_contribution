# Contribution 360 (`mod_contribution`)

A Moodle activity module in which students rank each other's contribution to group work. The
rankings adjust each person's share of a team grade, and the activity produces 360° feedback.
Rankings are forced (no ties, unless a round ranked by points allows equal points), who rates whom
is set by a rule table, and rounds are independent.

## Status

**Stable: release 1.0.4.** It is tested on Moodle 4.5 with PHP 8.1, and on Moodle 5.2 and 5.3 with PHP 8.4, each
with PostgreSQL and MySQL; Moodle 5.0 and 5.1 lie within the supported range but were not tested. The main pages pass
Moodle's automated accessibility checks. Release 1.0.4 fixes dragging with the mouse or a finger: reordering rounds on
the rounds page, and ranking people on the rating page.

Not yet in this release (planned for a later version): web services for the Moodle app (the app opens the activity in
its browser), teacher reports, and a full accessibility review beyond the automated checks.

The activity can be added, edited, duplicated, backed up, restored and deleted. Teachers add rounds
of four types, decide who rates whom with rules and presets, preview the allocation in tables that
filter, sort and download at any class size, open, close and reopen rounds, answer membership
changes, see each rater's status and the round's progress at a glance, tell raters of new people to rate, decide
whether teams may rate each other both ways, set team leads, and create teams from the activity form; administrators
set site defaults for new activities and for rounds, each lockable. Students rate on the rating page (by order,
points, order per criterion or a scale per criterion), save drafts and submit, and write
contribution statements. When a round closes, the activity works out each person's grade from the
ratings and the team grade; teachers review the results and release them, and only released grades
reach the gradebook. Students who rate late, carelessly or not at all lose part of their own grade, as
each round's policy says, never harming the people they rate; teachers give a student or a team other dates or another
network address in a round (overrides) and excuse students, and students ask for more time or to be excused. The
rounds' dates are in the activity's Settings too. Every page has a help panel, and the form fields have help.

## Requirements

- Moodle 4.5 LTS or later (`$plugin->supported = [405, 503]`; tested on 4.5, 5.2 and 5.3).
- PHP 8.1 or later, as the Moodle version requires (tested on 8.1 to 8.4).
- PostgreSQL or MySQL.
- Optional: the Curriculum Store plugin (`tool_curriculumstore`), for outcome tags. Without it the activity works in
  full, without tags.

## Features

- **Rounds** of four types (within the team, across teams, self, lead), each optional and
  standalone, with dependencies between rounds.
- **A rule table** with presets decides who rates whom, with a preview before a round opens.
  The allocation page works at any class size: Pairs and Teams tables with filters, sorting,
  paging and download, and a matrix of everyone or of one team. A round switch decides
  whether two teams may rate each other both ways; people and teams are chosen by typing,
  and raters can be told when a teacher gives them new people to rate.
- **Forced ranking** by order, by points, by order for each criterion, or on a scale for each criterion, with drafts
  and contribution statements. Ranking methods are subplugins (`contributionrank`), so a method can be added without
  changing the module. A round ranked by points may allow equal points (off by default). Within their own team raters
  see names; across teams and in feedback they see aliases.
- **Calculation**: WebPA relative scores, factor limits, a grade floor and a formula engine that
  combines rounds; grades reach the gradebook only on release. Calculators are subplugins
  (`contributioncalc`: WebPA and Formula); team grades are typed in the activity, read from any graded
  activity (its median, or each member's own grade) or full marks, so the activity can grade the
  peer part alone; a rater who does not submit is left out or counted as giving equal shares.
  A Results page shows everyone's results per activity and round to teachers, and each student their
  own once released; release is round by round or all at once, can be withdrawn, and tells the
  students. The gradebook gets points, a scale's nearest item or nothing (grade type None), and
  honours locked items, locked and overridden grades, rescaling and outcomes.
- **Review, overrides and adjudication**: a review list of the results that ask for a
  look (below a review threshold, raters missing, a gradebook override, the calculation's flags) and a
  page per person with the ratings received; teachers adjust a factor, set a grade or leave a rating
  out, each with a reason and recorded, mark results as reviewed and adjudicate them; an adjudicated
  result is frozen and its grade locked in the gradebook, and only a separate permission reopens it.
  Students are told in plain words what a teacher changed, never who rated them.
- **Outcome tags and evidence**: with the optional Curriculum Store, a round or each of its criteria is tagged with
  the course's outcomes and other levels of its syllabus record, each with a share; tags keep the revision they were
  made under, lock once results are released, move to a newer curriculum only when a teacher asks, and travel with
  backups. Released results are offered as evidence to reporting plugins through the read-only class
  `\mod_contribution\outcome_evidence`; students see the outcomes only when the round shows them.
- **Non-participation**: rater statuses (missed, excused, not required, failed the quality
  check), policy presets an administrator can change, give-to-get gates (feedback, results, grade) that
  open at the final release date at the latest, late, missed, quality and dependency penalties with a
  total cap, a factor cap for those who do not rate, Moodle's own grade penalties on 5.0 and
  later for the late part, a stricter lead policy, a quality check, overrides of a round's dates and network address
  for a student or a team, excusals, students' requests, reminders, backup raters and dependencies between rounds.
- **Integrity and review**: six integrity and collusion checks after each round closes, which only
  flag for a teacher and never change a grade; the moderation of comments, in which a teacher
  approves a comment or withholds it with a note and never edits it, and each round says whether the
  person rated sees the comments without the rater's name (the default), not at all or with the name; the
  student's results page with the grade worked out line by line, the place in each round as a band or the
  exact place, and a 360° comparison, each behind its gate and the teacher's setting; proposals of changes
  that a second teacher approves, with a four-eyes rule a site can turn on (off by default); appeals within
  the days after the release, decided with a response, an upheld appeal changing the result through the
  same rules. Every page follows the teacher's groups, and nothing blocks the release.
- **Completion**: Moodle's view, grade and passing-grade conditions, and the activity's own:
  submit every round one rates in, none of them late, write a contribution statement, acknowledge the
  released results with an optional action plan; later activities can be restricted on it.
- **Moodle integration**: each round's opening, due date and cut-off in the calendar and the timeline
  ("Rate your team" until the student submits), a student's own dates with an override, the activity's dates
  on the course page and the course's Activities page of Moodle 5; templates of an activity's setup for the course
  or the site, used from the activity form or an activity's page, exported and imported as .json, three shipped;
  backup and restore with or without the run's data (every person, group and round mapped, files with their rows);
  notices; a daily clean-up of old drafts; privacy, course reset and events for all of it.

## Dates, overrides and reopening

**Where the dates are.** Each round has an opening (when it opens on a date; a round may also open after another
round or at an assignment's due date), a due date (ratings after it are late) and a cut-off (after it the round takes
no ratings and closes by itself). A teacher who manages rounds changes them in three places:

- the activity's **Settings**, section "Round dates" right after General: every round with its type and state, its
  dates and its required network address, how many overrides it has, and a link to all its settings. Saving the
  activity saves the rounds' changed dates with the same checks as the round's own settings; an error in one round
  shows at its field and nothing is saved until it is put right. On a new activity the section says that rounds come
  after saving, or from a template;
- the **Rounds** page: each round's "Edit" button (or its dates) opens its settings, "Overrides (n)" its overrides;
- the activity's **main page**: "Change dates" beside each round's dates, and "Overrides (n)" for a round that has
  any.

Once a round has opened, its opening stays, and its due date and cut-off can only move later: to end it sooner, use
"Close now" on the Rounds page; for one student or team, give them an override. Once it has finished, its dates are
shown, not changed: to give everyone who has not submitted more time, reopen it with new dates ("Reopen ... with new
dates" beside its dates); for one student or team, give them an override.

**Overrides**, as in Moodle's quizzes. On the page "Overrides" (in the activity's navigation) a teacher holding
`mod/contribution:manageoverrides` gives one student, or one team of the round, their own opening, due date and
cut-off, each earlier or later than the round's, and their own network address; a date left out follows the round.
A student's own override comes first, date by date; for a date it leaves out, the most lenient of their teams'
overrides counts (the earliest opening, the latest due date, the latest cut-off); otherwise the round's date. The
checks are made on the dates the student or team ends up with: the opening before the due date, the cut-off not
before the due date and not after the activity's final release date. What they change:

- a round that opens on a date opens as a whole at the earliest opening of the round and its overrides; each student
  rates from their own opening, and until then sees "opens for you on" with their date (also when their opening comes
  after the round has closed for the others), and is told when it comes;
- each student's due date and cut-off count everywhere: the rating page, late minutes and the late penalty, missed,
  the quality check, completion, reminders, the next steps, the status chips, the teachers' pages and the calendar
  (each student sees their own dates);
- the round closes at its own cut-off; a student with a later cut-off goes on rating after it and misses the round
  only when theirs passes; a student with an earlier cut-off misses it when theirs passes, while the round is still
  open for the others.

A teacher who sees only their own groups gives and changes the overrides of their students and teams only.

**Requests for more time and extensions.** A student asks for more time on the page of extensions and excusals.
Approving the request (which needs `mod/contribution:manageoverrides` as well) gives the student at least the dates
approved, on top of any override: it never takes time away and never changes the override; an approval that would
move none of the student's dates is refused. Revoking it gives back exactly the dates the student had. The Overrides
page lists the approved requests under each round. The extensions given before 1.0.3 work as they did, so upgrading
changes nobody's dates. Excusals ("not required to rate") stay on the page of extensions and excusals.

**Required network address.** A round may require that ratings come from certain network addresses (empty by
default): a comma-separated list of full addresses, partial addresses, ranges and subnets, as in a quiz's "Require
network address". A rater outside it can open the activity but cannot see the round's rating form, save, submit or
write a statement while they can rate in a cross-team round that needs one; a plain message names the round, and the
addresses are never shown on the activity's pages (a student's export of their own data holds their own override). Teachers and the command line are not restricted. An override's network address follows the
round, lifts the restriction, or gives the student or team their own list; among team overrides no restriction comes
before a list, and two lists are joined. The address is read the way Moodle reads it (`getremoteaddr()`), so a site
behind a proxy sets Moodle's own setting for that.

**Reopening a closed round** asks for the new due date and cut-off in the same step (by default now plus one hour),
names who will be able to rate again (those who have not submitted, "missed" going back to "not submitted" for them;
"Check who rates again with these dates" works it out for the dates chosen),
and refuses a cut-off that has passed, since the round would close again within minutes. A student whose own cut-off
(an override) has passed stays missed. The command line does the same: `lifecycle.php --action=reopen --timedue=...
--timecutoff=...` (Unix times).

## Honest ratings, clusters and bulk actions

Release 1.0.3 adds what makes ratings say who did what, and lets teachers act on many items at once (SPEC 23).

- **The rating page** says who sees what; it can ask six evidence questions about each team-mate and propose a split of
  the points from the answers, ask two confidential nominations, show the split as a bar chart, explain with a worked
  example how points become marks, and ask a line when everyone gets (nearly) the same. The round dialogue's section
  "Evidence" sets the questions and the nominations; the points method's settings set the rule for equal shares.
- **The integrity flags** come in clusters of linked students, each with its evidence (a dismissed flag links nobody);
  one decision acts on a cluster or a selection, each cluster on its own, and is undone as one step from the list of
  recent decisions, all or nothing, by a teacher who may make its changes directly (under the four-eyes rule, or for a
  teacher who may only propose, each change is proposed back on the review page; a decision that only proposed is
  withdrawn by its proposer). Favour is a rater who put a person far above the other raters' view and singled them out
  (0.4 of an equal share for points, two steps on a scale of five, two places in an order), also between two teams that
  review each other. A rater is named only when two independent voices back it (identical even splits are one voice, and
  so are one reviewing team's copies); where the ratings cannot tell who is out of line (a team of three, an order in a
  team of four, three of five marking someone down) the card gets one note that names nobody. A test matrix of 719 cases
  proves it (docs/REGISTER-R103B.md).
- **The review page** offers the decisions for one team (the cross-team review mark decides its grades, less weight
  for those who split equally, a teacher mark for each member), the nominations and how often a team said "I would
  rather not say", the distribution of the factors (of their groups' results for a teacher limited to groups), and
  "Act on several at once". The comments a person reads are those shown at the round's last release: a comment written or
  edited after it waits for the next release; the review list says how many.
- **The cross-team review mark** (activity settings under the factor limits; weight 0 by default, so nothing changes
  until a teacher sets it): with a weight w, each grade before penalties is (1 - w) x the contribution mark (the team
  grade and the person's factor) + w x the review mark. The review mark takes each reviewer's habit out (each score
  compared with the reviewer's own mean and spread, put back on the pool's), averages each review's criteria by their
  weights, takes the mean m and spread s of each person's n reviews (no mark below the activity's minimum, 3 by default),
  ranks by r = m - k x s / sqrt(n) (k, the weight of disagreement, 1 by default), and scales r to the best of the pool
  (each team in each round, or the whole class), with an optional floor mark. n counts reviewers; people withdrawn from
  or excluded from a round neither review nor are reviewed there; a teacher's "less weight" counts; only the cross-team
  rounds whose switch "Used for the review mark" is on (the default) count, whether or not they count for the factor;
  the whole class can be compared only when those rounds use the scale. The contribution mark is taken after a factor
  cap and after a formula's own penalties, and the penalties for not taking part come off every part of the grade once. The page "How the marks are calculated"
  (on the results page, the review list and under the settings) gives the steps, why each is there, and a complete
  worked example.
- **Bulk actions** ("Act on several at once") on the review, extensions and excusals, overrides, moderation, appeals
  and allocation pages: tick the items or every item that matches the filters, choose the action, confirm; the summary
  lists what was done and what was not, with the reason.
- **Site settings** under "Evidence first" (the questions' weights, the tolerance, the smallest class that sees the
  distribution) and under the integrity checks (each new check's switch and thresholds); new round defaults for private
  justifications, the privacy minimum and the nominations.

## Installation

**From a ZIP**

1. Site administration > *Plugins* > *Install plugins*.
2. Upload the ZIP (its single top-level folder is `contribution`) and follow the upgrade prompt.

**Manually**

1. Put this folder at `mod/contribution` (`public/mod/contribution` on Moodle 5.1 and later).
2. Visit Site administration > *Notifications* to complete the install.

Installing or upgrading from the command line (`admin/cli/upgrade.php`) works the same way and stores every site
setting's default.

## Site settings

Site administration > *Plugins* > *Activity modules* > *Contribution 360*:

- **Defaults for new activities**: the team grade source, the calculator, missing raters, the factor limits, the
  grade floor, the review threshold, the participation policy, the total penalty cap, the release mode, the days for
  appeals, the results page's sections and the acknowledgement, each with "Locked" and "Advanced" (the participation
  policy with "Advanced" only); and the days to a new activity's final release date.
- **Round defaults**: the defaults of a new round (weight, ranking method and each method's own settings, not
  observed, editing after submission, anonymity, comments, aliases, justification, prompts, the mutual switch,
  notices of new people to rate, the lead's penalty multipliers), most with "Locked" and "Advanced", and the delays
  that place a new round's dates.
- **Rule presets**: which shipped presets teachers may choose, and the site's own presets.
- The most ratings per rater, the longest statement, **the largest file of a request** for an extension or excusal
  (10 MB unless changed; the site's and the course's upload limits still apply; "Site upload limit" sets no size of
  the activity's own, as Moodle's own activities do), and the days after which
  unsubmitted drafts are deleted.
- **Participation policies**: the values each policy preset fills into a round.
- **Give to get**, **Quality check**, **Changes of results** (the four-eyes rule), **Integrity checks** and
  **Moderation of comments**: each rule on or off, with its thresholds.
- **Moodle's grade penalties** (Moodle 5.0 and later): whether the site uses them for this activity.
- **Entries on a student's behalf**: whether the command line may enter ratings and statements for students (off by
  default), whether the evidence file is required (the default) or optional, and who sees the name of the person who
  entered it (the student and staff by default, or staff only). See below.

## The command line

The folder `cli` holds scripts for site administrators, each run as `php mod/contribution/cli/<script>.php --help`
(with `public/` before `mod` on Moodle 5.1 and later), which lists its actions and options. Each script acts as a
named user (`--asuser`), and needs the same capabilities and groups as the page it stands for.

Every script also needs `--operator`: the id or username of the person running it, an active account that holds a
capability the action needs in the activity (in the course, for `teams.php`). It is checked before anything of the
activity is read or written. The script then works through Moodle's own "log in as": every event it causes is logged
with `--asuser` as the user and the operator as the real user, and the event "Command-line script run" records the
script, the action, both people, the system account and host it ran under, and the outcome. An operator who acts as
themselves gives the same id to both options.

| script | what it does |
|---|---|
| `rounds.php` | list, show, create, update, copy, move, reorder and delete rounds, or apply a preset |
| `lifecycle.php` | open, close or reopen a round (reopening with the new due date and cut-off) |
| `allocation.php` | preview who rates whom, answer membership changes, edit single pairs, choose a primary team |
| `leads.php` | list, set or unset team leads |
| `teams.php` | create teams (a grouping and its groups) at random, from a list or empty |
| `status.php` | the status chips and the next step of an activity or a round |
| `rating.php` | on a student's behalf: show their task, or submit ratings for them (see below) |
| `statement.php` | on a student's behalf: show their contribution statement, or write it for them (see below) |
| `calculate.php` | calculate results (a dry run, or stored), queue the calculation, type team grades, release |
| `review.php` | review results, change them, mark them as reviewed, adjudicate and reopen |
| `participation.php` | statuses, overrides of a round's dates, excusals and requests, reminders, backup raters and cut-offs |
| `tags.php` | the outcome tags of a round and the activity's evidence (with the Curriculum Store) |
| `templates.php` | the templates of an activity's setup: list, save, apply, export, import, rename, delete, share |

## Entering on a student's behalf from the command line

`rating.php` and `statement.php` enter a rating or a contribution statement as a named student, for example from a
paper form the student handed in. Because such an entry speaks for the student, it is held to these rules:

- **Off by default.** The site setting "Entries on a student's behalf from the command line" must be on; while it is
  off, both scripts refuse every action.
- **An authorised operator.** `--operator` must hold `mod/contribution:enteronbehalf` in the activity. No role holds it
  until an administrator gives it, and it must be given by a role even to a site administrator. The operator cannot be
  the student.
- **A reason and the evidence.** Submitting ratings (`--action=submit`) or writing a statement (`--action=write`)
  needs `--reason` (a sentence of at least 10 characters) and `--evidence=<path>`: a document or image on the server,
  such as a scan of the student's own paper entry or signed request, no larger than a request's file. The site can make
  the evidence optional. A draft cannot be saved for a student: the entry is submitted.
- **Never over the student's own work.** A draft, submission or statement the student made, or changed after it was
  entered for them, is never replaced.
- **A record kept for good.** Each entry is recorded with the student, the operator, the system account and host, the
  reason, the time, the evidence and a fingerprint of the entry as written, so that a later change shows. The record
  is removed only with the student's data (privacy), by a course reset with the ratings or statements, or with the
  activity.
- **It counts at once**, as the student's own entry, and is marked: staff who see the student's results read
  "Entered on (student)'s behalf by (operator), (date): (reason)" on the page "Entries on a student's behalf", on the
  student's review page and beside the rating on the review page of each person rated, and open the evidence; the
  student reads the same on their rating page, their statement page and the page of entries, with the operator's name
  unless the site shows it to staff only. Rated classmates see nothing new.
- **The student is told at once** (notice "Entries made on your behalf"): what, when, by whom, why and how to dispute.
- **The student may dispute it** while they could still rate in its round (a statement: while a cross-team round has
  not finished), with a text and an optional file. The teachers who decide appeals keep the entry (with a reason the
  student reads) or void it. Voiding changes results, so it follows the rules of every change of results: under the
  four-eyes rule another teacher approves it. A voided entry stays recorded and no longer counts: a voided rating is
  left out of every score of its round, a voided statement is no longer shown to raters. After the round, the usual
  appeals apply.

Example:

    php mod/contribution/cli/rating.php --action=submit --cmid=42 --roundid=7 --asuser=student17 \
        --operator=clerk2 --order="Ana Silva,Ben Okoro" --reason="Paper form handed in during the lab session" \
        --evidence=/home/clerk2/scans/student17-week7.pdf

## Capabilities and who reaches what

Every page, action and web service has one condition (capability, settings and the state of the round); the page
asks it first, and a link to it shows only where it can be used. Someone who opens a page they may not use, or an
address that leads nowhere, sees a plain page of the activity ("This page is not available to you", the reason and a
button back), never an error page.

| Capability | Risks | Default archetypes |
|---|---|---|
| `mod/contribution:addinstance` | XSS | editingteacher, manager |
| `mod/contribution:view` | | student, teacher, editingteacher, manager |
| `mod/contribution:rate` | | student |
| `mod/contribution:writestatement` | | student |
| `mod/contribution:viewreports` | personal | teacher, editingteacher, manager |
| `mod/contribution:manageleads` | personal | teacher, editingteacher, manager |
| `mod/contribution:managerounds` | configuration, personal | editingteacher, manager |
| `mod/contribution:viewownresults` | | student |
| `mod/contribution:release` | personal | editingteacher, manager |
| `mod/contribution:exportresults` | personal | teacher, editingteacher, manager |
| `mod/contribution:approveoverride` | personal | editingteacher, manager |
| `mod/contribution:proposeoverride` | personal | teacher, editingteacher, manager |
| `mod/contribution:adjudicate` | personal | editingteacher, manager |
| `mod/contribution:reopenadjudicated` | personal | manager |
| `mod/contribution:requestexcusal` | | student |
| `mod/contribution:manageexcusals` | personal | teacher, editingteacher, manager |
| `mod/contribution:manageoverrides` | personal | editingteacher, manager (on upgrade, every role that holds manageexcusals) |
| `mod/contribution:moderate` | personal, spam | teacher, editingteacher, manager |
| `mod/contribution:appeal` | | student |

The templates of an activity's setup have two more: `mod/contribution:managetemplates` and
`mod/contribution:managesitetemplates`. Entries on a student's behalf from the command line have
`mod/contribution:enteronbehalf` (personal, data loss; no archetype).

## Notices and scheduled tasks

Notices (popup and email by default; the Moodle app's push notifications also on by default for the notices students
receive): new people to rate; a round opened for your ratings; reminders to rate; results released; changes to your
results; extensions and excusals; changes of results proposed and decided; appeals; a teacher's message about the
integrity checks; new integrity flags for your teams; a team lead missed a round; results that could not be released
at the final release date; results released at the final release date with flags not reviewed; an entry made on your
behalf from the command line (and its dispute and decision). Every notice goes
only to people who can reach the activity and open the page it links to, and is written in its recipient's language
with its dates in the recipient's time zone.

Scheduled tasks: opening rounds (every 5 minutes), closing rounds past their cut-off (every 5 minutes), sending
reminders (every 15 minutes), releasing rounds at their release date and at the final release date (every 15
minutes), opening the give-to-get gates at the final release date (hourly), and deleting old unsubmitted drafts
(daily). Ad hoc tasks work results out when something changes them, run a finished round's integrity checks and
keep completion up to date. Each handles every activity on its own, so one damaged activity cannot stop the others.

## Privacy

The plugin stores user ids in its own tables: team lead flags, primary teams, round snapshots and
allocations (who rates whom); submissions, ratings and contribution statements (with
files); the stored preview of rounds that have not opened (who would rate whom,
made again from the groups when next viewed, so a deletion takes it whole); results and typed team
grades; the record of changes to results (overrides, review, adjudication) and who last changed
an outcome tag; extensions and excusals (with the file of a request and who decided), the overrides of a round's
dates for a student (their dates, network address and note, and who last changed an override) and the
quality check's reasons about a submission; the integrity flags (the people a flag
names, what it found, the teacher's dismissal and note, and the history of teachers' actions on it), the
moderation of comments (who approved or withheld a comment, when, and the note), the appeals (the text,
the file, the response, who took it into review and when, and who decided) and the proposals of changes of
results (who proposed, who decided, the note); and the record of entries made on a student's behalf from the command
line (the student, the operator, the system account and host, the reason, the evidence file, the student's dispute
with its file, and who decided it). The
privacy provider describes, exports and deletes them. An export
tells a person which pairs they rate and what they gave, by the alias they are shown, how many
people rate them, never who, the comments written about them without their writers, and their
results.

**What an export gives the person rated mirrors what they see**: a comment about
them that a teacher withheld appears as the notice that a comment was withheld, with the teacher's note,
never as its text; the comments of a round whose comments are "not shown" appear as a line saying they
were not shown. The texts stay in their writer's own export. The privacy notes for administrators say that
the full texts are kept, and that releasing them to the person rated is a matter for the site's own
data-protection process, which weighs the rights of the raters (GDPR Article 15(4)); the plugin does not
undo a teacher's decision. An export never reveals how another person rated: an integrity flag is exported
to the people it names only as the fact that it names them, with its state and dates (never the check, its
numbers, the others named or the teacher's note); a teacher's export holds what they did on flags (never
whose) and counts the flags they reviewed, the comments they moderated and the appeals they took or
decided. Deleting a person takes them out of a flag (its subjects, details, finding key and history) and
keeps it for the others.

Course reset offers six choices: allocations, ratings, results and appeals (the rounds go back before
opening, and the results, team grades, the grades they wrote, the record of changes with its proposals,
extensions and excusals, the integrity flags, the moderation, the appeals with their files and the record of ratings
entered on a student's behalf with its files go with them), contribution statements (with the record of statements
entered on a student's behalf), team leads, primary teams, all student overrides, all team overrides (a course
reset that moves the course's dates moves the overrides' dates with them). When a group is deleted or someone leaves
it, their lead flags and primary-team choices for that group go too; the snapshots of rounds already opened stay as
history.

## No warranty, no liability

Contribution 360 is provided as is and where is, without warranty of any kind, express or implied, including any
warranty that it is fit for a particular purpose. The maintainer accepts no liability for any loss or damage
arising from its use, including the loss or alteration of data or grades. Test it on a copy of your own site
before you rely on it. These sentences restate sections 15 and 16 of the GNU GPL, which govern.

## Licence, copyright and names

Copyright 2026 jsp <plugins@resources4moodle.icu>. The plugin is free software under the GNU General
Public License, version 3 or (at your option) any later version (https://www.gnu.org/copyleft/gpl.html):
`LICENSE` holds the full text, and every PHP, JavaScript and template file says so in its header.

`NOTICE` adds three terms that section 7 of the GNU GPL version 3 allows, so that the free plugin stays
free and recognisable whoever copies or changes it:
- keep the copyright notices and the authors' names in every file's header and in this README, in every
  copy and in every modified version;
- mark a modified version as modified, in its README and in the release string of its `version.php`, and
  do not present it as the original or as made by its authors;
- the names "Contribution 360" and "Resources4Moodle" come with no rights: a modified version that anyone
  else distributes must use a different name.

Anyone who distributes the plugin, changed or not, must pass on its source and the same freedoms under the
GNU GPL. Nothing in these terms limits anyone's freedom to use, study, share or change the program. Every
copy and every release must carry `LICENSE` and `NOTICE`.
