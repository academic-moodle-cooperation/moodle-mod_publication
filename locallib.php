<?php
// This file is part of mod_publication for Moodle - http://moodle.org/
//
// It is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// It is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Contains much of the logic needed for mod_publication
 *
 * @package       mod_publication
 * @author        Philipp Hager
 * @author        Andreas Windbichler
 * @copyright     2014 Academic Moodle Cooperation {@link http://www.academic-moodle-cooperation.org}
 * @license       http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('PUBLICATION_MODE_UPLOAD', 0);
define('PUBLICATION_MODE_IMPORT', 1);
// Used in DB to mark online-text-files!
define('PUBLICATION_MODE_ONLINETEXT', 2);

define('PUBLICATION_APPROVAL_GROUPAUTOMATIC', -1);
define('PUBLICATION_APPROVAL_ALL', 0);
define('PUBLICATION_APPROVAL_SINGLE', 1);

define('PUBLICATION_EVENT_TYPE_DUE', 'due');
define('PUBLICATION_EVENT_TYPE_APPROVAL', 'approval');


define('PUBLICATION_FILTER_NOFILTER', 'nofilter');
define('PUBLICATION_FILTER_ALLFILES', 'allfiles');
define('PUBLICATION_FILTER_APPROVED', 'approved');
define('PUBLICATION_FILTER_REJECTED', 'rejected');
define('PUBLICATION_FILTER_APPROVALREQUIRED', 'approvalrequired');
define('PUBLICATION_FILTER_NOFILES', 'nofiles');

define('PUBLICATION_MODE_FILEUPLOAD', 'fileupload');
define('PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION', 'teamsubmission');
define('PUBLICATION_MODE_ASSIGN_IMPORT', 'import');

define('PUBLICATION_NOTIFY_NONE', 0);
define('PUBLICATION_NOTIFY_TEACHER', 1);
define('PUBLICATION_NOTIFY_STUDENT', 2);
define('PUBLICATION_NOTIFY_ALL', 3);
define('PUBLICATION_NOTIFY_STATUSCHANGE', 'status');
define('PUBLICATION_NOTIFY_FILECHANGE', 'file');


/**
 * publication class contains much logic used in mod_publication
 *
 * @package       mod_publication
 * @author        Philipp Hager
 * @author        Andreas Windbichler
 * @copyright     2014 Academic Moodle Cooperation {@link http://www.academic-moodle-cooperation.org}
 * @license       http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class publication {
    /** @var stdClass The publication instance record */
    protected $instance;

    /** @var context_module The context of the publication module */
    protected $context;

    /** @var stdClass The course record */
    protected $course;

    /** @var stdClass The course module record */
    protected $coursemodule;

    /** @var bool Flag indicating if group membership is required for submission when mode = import */
    protected $requiregroup = 0;

    /** @var string The mode of the publication (PUBLICATION_MODE_FILEUPLOAD, PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION, PUBLICATION_MODE_ASSIGN_IMPORT) */
    protected $mode;

    /** @var bool Flag indicating if the current view is the all files page */
    protected $allfilespage = false;

    /** @var bool Flag indicating if team submission is enabled for the imported assignment */
    protected $teamsubmission = false;

    /** @var array Static array to store pending notifications before sending them */
    protected static $pendingnotifications = [];

    /**
     * Constructor
     *
     * @param object $cm course module object
     * @param object $course (optional) course object
     * @param context_module $context (optional) Course Module Context
     */
    public function __construct($cm, $course = null, $context = null) {
        global $DB;

        $this->coursemodule = $cm;

        if (!empty($course)) {
            if (!is_object($course)) {
                $this->course = $DB->get_record('course', ['id' => $course], '*', MUST_EXIST);
            } else {
                $this->course = $course;
            }
        } else {
            $this->course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        }

        if ($context != null) {
            $this->context = $context;
        } else {
            $this->context = context_module::instance($cm->id);
        }

        $this->instance = $DB->get_record("publication", ["id" => $cm->instance]);

        if ($this->instance->mode == PUBLICATION_MODE_IMPORT) {
            // Scoped to the course so a stale importfrom (e.g. after a restore from another course)
            // never inherits a foreign assignment's team-submission settings.
            $cond = ['id' => $this->instance->importfrom, 'course' => $this->course->id];
            $this->requiregroup = $DB->get_field('assign', 'preventsubmissionnotingroup', $cond);
            $this->teamsubmission = $DB->get_field('assign', 'teamsubmission', $cond);
        }

        if ($this->get_instance()->mode == PUBLICATION_MODE_UPLOAD) {
            $this->mode = PUBLICATION_MODE_FILEUPLOAD;
        } else if ($this->teamsubmission) {
            $this->mode = PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION;
        } else {
            $this->mode = PUBLICATION_MODE_ASSIGN_IMPORT;
        }
    }

    /**
     * If the mode is set to import then the link to the corresponding
     * assignment will be displayed
     */
    public function get_importlink_context() {
        global $DB;

        if ($this->instance->mode == PUBLICATION_MODE_IMPORT) {
            $context = new \stdClass();

            if ($this->get_instance()->importfrom == -1) {
                $context->notset = true;
            } else {
                // Only link an assignment that belongs to this course: after a restore from another
                // course the stale importfrom may match an unrelated assignment elsewhere.
                $assign = $DB->get_record('assign', [
                        'id' => $this->instance->importfrom,
                        'course' => $this->instance->course,
                ]);
                $assignmoduleid = $DB->get_field('modules', 'id', ['name' => 'assign']);
                if ($assign) {
                    $assigncm = $DB->get_record('course_modules', [
                        'course' => $assign->course,
                        'module' => $assignmoduleid,
                        'instance' => $assign->id,
                    ]);
                } else {
                    $assigncm = false;
                }
                if ($assign && $assigncm) {
                    $assignurl = new \moodle_url('/mod/assign/view.php', ['id' => $assigncm->id]);
                    $context->name = $assign->name;
                    $context->url = $assignurl->out(false);
                } else {
                    $context->notfound = true;
                }
            }
            return $context;
        }
        return null;
    }

    /**
     * Get the extension due date (if set)
     *
     * @param int $uid User ID to fetch extension due date for
     * @return int extension due date if set or 0
     */
    public function user_extensionduedate($uid) {
        global $DB;

        $extensionduedate = $DB->get_field('publication_extduedates', 'extensionduedate', [
                'publication' => $this->get_instance()->id,
                'userid' => $uid,
        ]);

        if (!$extensionduedate) {
            return 0;
        }

        return $extensionduedate;
    }

    /**
     * Set the flag indicating if the current view is the all files page.
     *
     * @param bool $allfilespage True if it's the all files page, false otherwise.
     */
    public function set_allfilespage($allfilespage) {
        $this->allfilespage = $allfilespage;
    }

    /**
     * Get the flag indicating if the current view is the all files page.
     *
     * @return bool True if it's the all files page, false otherwise.
     */
    public function get_allfilespage() {
        return $this->allfilespage;
    }

    /**
     * Check if submission is currently allowed due to allowsubmissionsfromdae and duedate
     *
     * @return bool
     */
    public function is_open() {
        global $USER;

        if (!has_capability('mod/publication:upload', $this->get_context())) {
            return false;
        }

        $now = time();

        $from = $this->get_instance()->allowsubmissionsfromdate;
        $due = $this->get_instance()->duedate;

        $extensionduedate = $this->user_extensionduedate($USER->id);

        if ($extensionduedate) {
            $due = $extensionduedate;
        }

        $override = $this->override_get_currentuserorgroup();

        if ($override && $override->submissionoverride) {
            if ($override->allowsubmissionsfromdate > 0) {
                $from = $override->allowsubmissionsfromdate;
            }
            if ($override->duedate > 0) {
                $due = $override->duedate;
            }
        }

        if (
            ($from == 0 || $from < $now) &&
                ($due == 0 || $due > $now)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Check if the approval period is currently open.
     *
     * @return bool True if the approval period is open, false otherwise.
     */
    public function is_approval_open() {
        global $USER;

        $now = time();

        $from = $this->get_instance()->approvalfromdate;
        $to = $this->get_instance()->approvaltodate;
        $extensionduedate = $this->user_extensionduedate($USER->id);

        if ($to != 0 && $extensionduedate) {
            $to = $extensionduedate;
        }

        $override = $this->override_get_currentuserorgroup();

        if ($override && $override->approvaloverride) {
            if ($override->approvalfromdate > 0) {
                $from = $override->approvalfromdate;
            }
            if ($override->approvaltodate > 0) {
                $to = $override->approvaltodate;
            }
        }

        if (($from == 0 || $from < $now) && ($to == 0 || $to > $now)) {
            return true;
        }
        return false;
    }

    /**
     * Instance getter
     *
     * @return object instance object
     */
    public function get_instance() {
        return $this->instance;
    }

    /**
     * Context getter
     *
     * @return \context_module context object
     */
    public function get_context() {
        return $this->context;
    }

    /**
     * Coursemodule getter
     *
     * @return object coursemodule object
     */
    public function get_coursemodule() {
        return $this->coursemodule;
    }

    /**
     * Whether or not the assign to import from requires group membership for submissions!
     *
     * @return bool true if group membership is required, false if not or type = upload
     */
    public function requiregroup() {
        return $this->requiregroup;
    }

    /**
     * Get's all groups (optionaly filtered by groupingid or group-IDs in selgroups-array)
     *
     * @param int $groupingid (optional) Grouping-ID to filter groups for or 0
     * @param int[] $selgroups (optional) selected group's IDs to filter for or empty array()
     * @return int[] array of group's IDs
     */
    public function get_groups($groupingid = 0, $selgroups = []) {
        $groups = groups_get_all_groups($this->get_instance()->course, 0, $groupingid);
        $groups = array_keys($groups);

        if (!$this->requiregroup()) {
            $groups[] = 0;
        }

        if (is_array($selgroups) && count($selgroups) > 0) {
            $groups = array_intersect($groups, $selgroups);
        }

        foreach ($groups as $id => $groupid) {
            $members = $this->get_submissionmembers($groupid);
            if (empty($members)) {
                unset($groups[$id]);
            }
        }

        return $groups;
    }

    /**
     * Get groupingid to filter groups for
     *
     * @return int groupingid
     */
    public function get_groupingid() {
        global $DB;
        static $groupingid = null;
        if ($groupingid !== null) {
            return $groupingid;
        }
        if ($this->mode != PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            return 0;
        }
        $groupingid = $DB->get_field('assign', 'teamsubmissiongroupingid', ['id' => $this->instance->importfrom]);
        return $groupingid;
    }

    /**
     * Get userids to fetch files for, when displaying all submitted files or downloading them as ZIP
     *
     * @param int[] $users (optional) user ids for which the returned user ids have to filter
     * @param bool $ignoreallfilespage (optional) ignore the all files page flag
     * @return int[] array of userids
     */
    public function get_users($users = [], $ignoreallfilespage = false) {
        global $DB;

        $customusers = '';

        if (is_array($users) && count($users) > 0) {
            $customusers = " and u.id IN (" . implode(', ', $users) . ") ";
        } else if ($users === false) {
            return [];
        }

        // Find out current groups mode.
        $currentgroup = groups_get_activity_group($this->get_coursemodule(), true);

        // Get all ppl that are allowed to submit assignments.
        [$esql, $params] = get_enrolled_sql($this->context, 'mod/publication:upload', $currentgroup);

        $allfilespage = $ignoreallfilespage || $this->allfilespage;

        if (
            $allfilespage && (has_capability('mod/publication:approve', $this->context)
                || has_capability('mod/publication:grantextension', $this->context))
        ) {
            // We can skip the approval-checks for teachers!
            $sql = 'SELECT u.id FROM {user} u ' .
                    'LEFT JOIN (' . $esql . ') eu ON eu.id=u.id ' .
                    'WHERE u.deleted = 0 AND eu.id=u.id ' . $customusers;
        } else {
            $sql = 'SELECT u.id FROM {user} u ' .
                    'LEFT JOIN (' . $esql . ') eu ON eu.id=u.id ' .
                    'LEFT JOIN {publication_file} files ON (u.id = files.userid) ' .
                    'WHERE u.deleted = 0 AND eu.id=u.id ' . $customusers .
                    'AND files.publication = ' . $this->get_instance()->id . ' ';

            $where = '';
            if ($this->get_instance()->obtainteacherapproval == 1) {
                // Need teacher approval.
                $where = 'files.teacherapproval = 1';
            }
            if ($this->get_instance()->obtainstudentapproval == 1) {
                // No need to ask student and teacher has approved.
                if (mb_strlen($where) > 0) {
                    $where .= ' AND ';
                }
                $where .= 'files.studentapproval = 1';
            }

            if (mb_strlen($where) > 0) {
                $sql .= 'AND ' . $where . ' ';
            }
            $sql .= 'GROUP BY u.id';
        }

        $users = $DB->get_records_sql($sql, $params);

        if (empty($users)) {
            return [-1];
        }
        $modinfo = get_fast_modinfo($this->course->id);

        $info = new \core_availability\info_module($modinfo->get_cm($this->coursemodule->id));
        if ($this->get_instance()->availabilityrestriction) {
            $filtered = $info->filter_user_list($users);
        } else {
            $filtered = $users;
        }
        if (empty($filtered)) {
            return [-1];
        }
        return array_keys($filtered);
    }

    /**
     * Get the current mode of the publication.
     *
     * @return string The current mode (PUBLICATION_MODE_FILEUPLOAD, PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION,
     *                or PUBLICATION_MODE_ASSIGN_IMPORT).
     */
    public function get_mode() {
        return $this->mode;
    }

    /**
     * Get the all files table instance based on the current mode.
     *
     * @param string $filter The filter to apply to the table.
     * @param bool $ignoreallfilespage (optional) Whether to ignore the all files page flag.
     * @return \mod_publication\local\allfilestable\base The all files table instance.
     */
    public function get_allfilestable($filter, $ignoreallfilespage = false) {
        global $DB;
        $mode = $this->get_mode();
        $oldallfilespage = $this->allfilespage;
        if ($ignoreallfilespage) {
            $this->allfilespage = true;
        }
        $uniqueid = \mod_publication\local\allfilestable\base::get_table_uniqueid($this->instance->id);
        if ($mode == PUBLICATION_MODE_FILEUPLOAD) {
            $table = new \mod_publication\local\allfilestable\upload($uniqueid . $this->coursemodule->id, $this, $filter);
        } else if ($mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            $table = new \mod_publication\local\allfilestable\group($uniqueid, $this, $filter);
        } else {
            $table = new \mod_publication\local\allfilestable\import($uniqueid, $this, $filter);
        }
        $this->allfilespage = $oldallfilespage;
        return $table;
    }

    /**
     * Get the files table instance based on the current mode.
     *
     * @return \mod_publication\local\filestable\base The files table instance.
     */
    public function get_filestable() {
        global $DB;
        $mode = $this->get_mode();
        if ($mode == PUBLICATION_MODE_FILEUPLOAD) {
            $table = new \mod_publication\local\filestable\upload($this);
        } else if ($mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            $table = new \mod_publication\local\filestable\group($this);
        } else {
            $table = new \mod_publication\local\filestable\import($this);
        }
        return $table;
    }

    /**
     * Effective value of an anonymization display setting.
     *
     * When teachers may not change the setting (the admin checkbox "allowshow<X>" is unchecked),
     * the site-wide default is enforced for every instance; otherwise the instance value applies.
     *
     * @param string $setting one of 'showparticipantnames', 'showgroupnames' or 'showlastmodified'
     * @return bool whether the information is shown to other participants
     */
    public function get_effective_show_setting($setting) {
        if (empty(get_config('publication', 'allow' . $setting))) {
            return !empty(get_config('publication', $setting));
        }
        return !empty($this->instance->{$setting});
    }

    /**
     * Build the blue info box explaining how (and when) files get published, including the
     * anonymization notice when names and/or the last modified date are hidden from students.
     *
     * Used on the start page ("My files" panel) and on the upload page.
     *
     * @return string HTML of the notice box
     */
    public function get_notice_html() {
        $mode = $this->get_mode();
        $instance = $this->get_instance();

        if ($mode == PUBLICATION_MODE_FILEUPLOAD) {
            $noticemode = 'upload';
        } else {
            $noticemode = 'import';
        }

        if ($instance->obtainstudentapproval) {
            if ($mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
                if ($instance->groupapproval == PUBLICATION_APPROVAL_ALL) {
                    $noticestudentstringid = 'all';
                } else {
                    $noticestudentstringid = 'one';
                }
                $noticemode = 'group';
            } else {
                $noticestudentstringid = 'studentrequired';
            }
        } else {
            $noticestudentstringid = 'studentnotrequired';
        }

        if ($instance->obtainteacherapproval) {
            $noticeteacherid = 'teacherrequired';
        } else {
            $noticeteacherid = 'teachernotrequired';
        }

        $notice = get_string('notice_' . $noticemode . '_' . $noticestudentstringid . '_' . $noticeteacherid, 'publication');

        if ($mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            $notice = get_string('notice_files_imported_group', 'publication') . ' ' . $notice;
        } else if ($mode == PUBLICATION_MODE_ASSIGN_IMPORT) {
            $notice = get_string('notice_files_imported', 'publication') . ' ' . $notice;
        }

        if ($mode != PUBLICATION_MODE_FILEUPLOAD) {
            $notice .= '<br />' . get_string('notice_changes_possible_in_original', 'publication');
        }

        // Anonymization notice: tell the owner which of their details other participants won't see.
        if ($mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            $namehidden = !$this->get_effective_show_setting('showgroupnames');
        } else {
            $namehidden = !$this->get_effective_show_setting('showparticipantnames');
        }
        $datehidden = !$this->get_effective_show_setting('showlastmodified');
        if ($namehidden && $datehidden) {
            $notice .= ' ' . get_string('notice_hidden_namedate', 'publication');
        } else if ($namehidden) {
            $notice .= ' ' . get_string('notice_hidden_name', 'publication');
        } else if ($datehidden) {
            $notice .= ' ' . get_string('notice_hidden_date', 'publication');
        }

        return html_writer::tag(
            'div',
            get_string('notice', 'publication') . ' ' . $notice,
            ['class' => 'alert alert-info']
        );
    }

    /**
     * Display the form with the table containing all files.
     *
     * This method generates the HTML output for the all files form, including the table
     * of submitted files, filtering options, and bulk actions.
     *
     * @return string The HTML output for the all files form.
     */
    public function display_allfilesform() {
        global $CFG, $DB, $PAGE, $USER, $SESSION;

        require_once(__DIR__ . '/mod_publication_allfiles_form.php');
        $output = '';

        $cm = $this->coursemodule;
        $context = $this->context;

        $updatepref = optional_param('updatepref', 0, PARAM_BOOL);
        if ($updatepref) {
            $perpage = optional_param('perpage', 10, PARAM_INT);
            $perpage = ($perpage < 0) ? 10 : $perpage;
            set_user_preference('mod-publication-perpage-' . $this->instance->id, $perpage);
        }

        // Next we get perpage param from database!
        $perpage = get_user_preferences('mod-publication-perpage-' . $this->instance->id, 10);

        if (!isset($SESSION->modpublicationfilters)) {
            $SESSION->modpublicationfilters = [];
        }
        if (!isset($SESSION->modpublicationfilters[$this->instance->id])) {
            $SESSION->modpublicationfilters[$this->instance->id] = PUBLICATION_FILTER_NOFILTER;
        }
        $filter = optional_param(
            'filter',
            $SESSION->modpublicationfilters[$this->instance->id],
            PARAM_ALPHANUMEXT
        );
        $SESSION->modpublicationfilters[$this->instance->id] = $filter;

        $page = optional_param('page', 0, PARAM_INT);

        $formattrs = [];
        $formattrs['action'] = new moodle_url('/mod/publication/view.php', ['allfilespage' => $this->allfilespage]);
        $formattrs['id'] = 'fastg';
        $formattrs['method'] = 'post';
        $formattrs['class'] = 'mform';

        $output .= html_writer::start_tag('form', $formattrs) .
                html_writer::empty_tag('input', [
                        'type' => 'hidden',
                        'name' => 'id',
                        'value' => $this->get_coursemodule()->id,
                ]) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'page', 'value' => $page]) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'filter', 'value' => $filter]);

        $output .= html_writer::start_tag('fieldset', ['class' => 'clearfix collapsible', 'id' => 'id_allfiles']);
        $allfiles = get_string('allfiles', 'publication');
        $publicfiles = get_string('publicfiles', 'publication');
        $title = (has_capability('mod/publication:approve', $context)  && $this->allfilespage) ? $allfiles : $publicfiles;
        // Keep a visually-hidden legend so the <fieldset> remains labelled, and expose the title as a
        // real <h3> so screen-reader users can reach it via heading navigation (WCAG 2.4.1, BITV 9.2.4.1).
        $output .= html_writer::tag('legend', $title, ['class' => 'visually-hidden']);
        $output .= html_writer::tag('h3', $title, ['class' => 'fw-bold']);
        $output .= html_writer::start_div('fcontainer clearfix mb-3');

        $f = groups_print_activity_menu($cm, $CFG->wwwroot . '/mod/publication/view.php?id=' . $cm->id, true);
        $mf = new mod_publication_allfiles_form(null, ['form' => $f]);
        $output .= $mf->render();

        $table = $this->get_allfilestable($filter);

        ob_start();
        $table->out($perpage, true); // Print the whole table.
        $tableoutput = ob_get_contents();
        ob_end_clean();

        $norowsfound = $table->get_count() == 0;
        $nofilesfound = $table->get_totalfilescount() == 0;

        $link = html_writer::link(
            new moodle_url('/mod/publication/view.php', [
                'id' => $this->coursemodule->id,
                'action' => 'zip',
                'allfilespage' => $this->allfilespage,
            ]),
            get_string('downloadall', 'publication'),
            ['class' => 'btn btn-secondary mb-2 btn-sm']
        );
        if (!$norowsfound && !$nofilesfound) {
            $output .= html_writer::tag('div', $link, ['class' => 'mod-publication-download-link']);
        }

        if ($perpage == 0) {
            $output .= '<style> nav.pagination ul.pagination li:only-child { display: none} </style>';
        }

        $output .= $tableoutput;

        $options = [];
        if (!$this->allfilespage) {
            // Start page: selection is per file, so the bulk download zips the selected files.
            $options['zipfiles'] = get_string('zipusers', 'publication');
        } else {
            // Teacher view: the dropdown is split into actions that target the selected files and
            // actions that target the selected users/groups (grant extension).
            $fileactions = ['zipfiles' => get_string('zipusers', 'publication')];

            if (has_capability('mod/publication:approve', $context) && $table->totalfiles() > 0) {
                if ($this->get_instance()->obtainteacherapproval) {
                    $fileactions['approveusers'] = get_string('approveusers', 'publication');
                    $fileactions['rejectusers'] = get_string('rejectusers', 'publication');
                }

                if ($this->get_instance()->obtainstudentapproval) {
                    $fileactions['resetstudentapproval'] = get_string('resetstudentapproval', 'publication');
                }
            }

            $useractions = [];
            if (has_capability('mod/publication:grantextension', $this->get_context())) {
                $useractions['grantextension'] = get_string('grantextension', 'publication');
            }

            // The html_writer::select() helper renders an <optgroup> for each entry whose value is
            // an array of the form ['Group label' => [value => label, ...]].
            $options[] = [get_string('actionsforfiles', 'publication') => $fileactions];
            if (count($useractions) > 0) {
                $options[] = [get_string('actionsforusers', 'publication') => $useractions];
            }
        }

        if (count($options) > 0 && !$norowsfound && !$nofilesfound) {
            $output .= html_writer::start_div('form-row');
            if (has_capability('mod/publication:approve', $context) && $this->allfilespage) {
                $buttons = html_writer::empty_tag('input', [
                        'type' => 'reset',
                        'name' => 'resetvisibility',
                        'value' => get_string('reset', 'publication'),
                        'class' => 'visibilitysaver btn btn-secondary ml-1',
                ]);

                if (
                    $this->get_instance()->mode == PUBLICATION_MODE_IMPORT &&
                        $this->get_instance()->obtainstudentapproval
                ) {
                    $buttons .= html_writer::empty_tag('input', [
                            'type' => 'submit',
                            'name' => 'savevisibility',
                            'value' => get_string('saveapproval', 'publication'),
                            'class' => 'visibilitysaver btn btn-primary',
                    ]);
                } else {
                    $buttons .= html_writer::empty_tag('input', [
                            'type' => 'submit',
                            'name' => 'savevisibility',
                            'value' => get_string('saveteacherapproval', 'publication'),
                            'class' => 'visibilitysaver btn btn-primary',
                    ]);
                }
            } else {
                $buttons = '';
            }

            $output .= html_writer::start_div('withselection col-7', ['class' => 'mt-2']) .
                html_writer::span(get_string('withselected', 'publication'), '', ['id' => 'withselect-label']) .
                ($this->allfilespage
                    ? html_writer::span(get_string('bulkactionhelp', 'publication'), 'text-muted small d-block')
                    : '') .
                html_writer::select($options, 'action', '', [], [
                    'id' => 'withselect-action',
                    'disabled' => 'disabled',
                    'class' => 'd-inline-block',
                    'aria-labelledby' => 'withselect-label',
                ]) .
                html_writer::empty_tag('input', [
                    'type' => 'submit',
                    'name' => 'submitgo',
                    'value' => get_string('go', 'publication'),
                    'class' => 'btn btn-primary',
                    'id' => 'withselect-go',
                    'disabled' => 'disabled',
                ]) .
                html_writer::end_div() .
                html_writer::div($buttons, 'col');
        }

        $output .= html_writer::end_div() .
            html_writer::end_tag('fieldset') .
            html_writer::end_tag('form');

        $PAGE->requires->js_call_amd('mod_publication/bulkuseractions', 'init');

        // Mini form for setting user preference.
        $formaction = new moodle_url(
            '/mod/publication/view.php',
            ['id' => $this->coursemodule->id, 'allfilespage' => $this->allfilespage]
        );
        $mform = new MoodleQuickForm('optionspref', 'post', $formaction, '', ['class' => 'optionspref']);

        $attributes = [];

        $attributes['onChange'] = "document.querySelector('form.optionspref').submit()";

        $mform->addElement('hidden', 'updatepref');
        $mform->setDefault('updatepref', 1);

        $mform->addElement('header', 'qgprefs', get_string('optionalsettings', 'publication'));

        $mform->addElement('select', 'perpage', get_string('entiresperpage', 'publication'), [
            0 => get_string('all'),
            3 => 3,
            10 => 10,
            20 => 20,
            50 => 50,
            100 => 100,
        ], $attributes);
        $mform->setDefault('perpage', $perpage);

        if (has_capability('mod/publication:approve', $context) && $this->allfilespage) {
            $filteroptions = [
                PUBLICATION_FILTER_NOFILTER => get_string('filter:' . PUBLICATION_FILTER_NOFILTER, 'publication'),
                PUBLICATION_FILTER_ALLFILES => get_string('filter:' . PUBLICATION_FILTER_ALLFILES, 'publication'),
            ];
            if ($this->get_instance()->obtainteacherapproval || $this->get_instance()->obtainstudentapproval) {
                $filteroptions += [
                    PUBLICATION_FILTER_APPROVED =>
                        get_string('filter:' . PUBLICATION_FILTER_APPROVED, 'publication'),
                    PUBLICATION_FILTER_REJECTED =>
                        get_string('filter:' . PUBLICATION_FILTER_REJECTED, 'publication'),
                    PUBLICATION_FILTER_APPROVALREQUIRED =>
                        get_string('filter:' . PUBLICATION_FILTER_APPROVALREQUIRED, 'publication'),
                ];
            }
            $filteroptions += [
                PUBLICATION_FILTER_NOFILES => get_string('filter:' . PUBLICATION_FILTER_NOFILES, 'publication'),
            ];
            $mform->addElement('select', 'filter', get_string('filter', 'publication'), $filteroptions, $attributes);
            $mform->setDefault('filter', $filter);
        }
        $mform->disable_form_change_checker();

        $output .= self::expose_form_headings($mform->toHtml());
        return $output;
    }

    /**
     * Expose form section headings to screen readers in rendered form HTML.
     *
     * Core's form header template hard-codes aria-hidden="true" on the <h3> (the fieldset is
     * named by its visually-hidden legend only), which makes the heading unreachable via
     * screen-reader heading navigation. Strip it so the heading is exposed (WCAG 2.4.1 / 1.3.1),
     * matching the real <h3> used for the published-files fieldset. <h3> tags without the
     * attribute are left untouched.
     *
     * @param string $html Rendered form HTML
     * @return string The same HTML with aria-hidden removed from all <h3> tags
     */
    public static function expose_form_headings(string $html): string {
        return preg_replace('/(<h3\b[^>]*?)\s+aria-hidden="true"/', '$1', $html);
    }

    /**
     * Returns if a user has the permission to view a file
     *
     * @param int $fileid
     * @param number $userid use for custom user, if 0 then if public visible
     * @return boolean
     */
    public function has_filepermission($fileid, $userid = 0) {
        global $DB;

        $conditions = [];
        $conditions['publication'] = $this->get_instance()->id;
        $conditions['fileid'] = $fileid;

        $filepermissions = $DB->get_record('publication_file', $conditions);

        $haspermission = false;

        if ($filepermissions) {
            if ($userid != 0) {
                if ($this->get_instance()->mode == PUBLICATION_MODE_UPLOAD && $filepermissions->userid == $userid) {
                    // Everyone is allowed to view their own files.
                    $haspermission = true;
                } else if ($this->get_instance()->mode == PUBLICATION_MODE_IMPORT) {
                    // If it's a team-submission, we have to check for the group membership!
                    $teamsubmission = $this->teamsubmission;
                    if (!empty($teamsubmission)) {
                        $groupmembers = $this->get_submissionmembers($filepermissions->userid);
                        if (array_key_exists($userid, $groupmembers)) {
                            $haspermission = true;
                        }
                    } else if ($filepermissions->userid == $userid) {
                        // Everyone is allowed to view their own files.
                        $haspermission = true;
                    }
                }
            }

            $obtainteacherapproval = $this->get_instance()->obtainteacherapproval;
            $obtainstudentapproval = $this->get_instance()->obtainstudentapproval;
            $teacherapproval = $filepermissions->teacherapproval;
            $studentapproval = $filepermissions->studentapproval;

            $haspermission = $haspermission || (
                (!$obtainteacherapproval || $teacherapproval == 1) && (!$obtainstudentapproval || $studentapproval == 1)
            );
        }

        return $haspermission;
    }

    /**
     * Sets group approval for the specified user and returns current cumulated group approval!
     *
     * @param null|int $approval 0 if rejected, 1 if approved and 'null' if not set!
     * @param int $pubfileid ID of publication file entry in DB
     * @param int $userid ID of user to set approval/rejection for
     * @return array cumulated approval for specified file, approving and needed count
     * @throws coding_exception
     * @throws dml_exception
     */
    public function set_group_approval($approval, $pubfileid, $userid) {
        global $DB;

        $approvalforgroupapproval = $approval == 1 ? 1 : 0; // If $approval is 2, also set to 0!

        $record = $DB->get_record('publication_groupapproval', ['fileid' => $pubfileid, 'userid' => $userid]);
        $filerec = $DB->get_record('publication_file', ['id' => $pubfileid]);
        if (!empty($record)) {
            if ($record->approval === $approvalforgroupapproval) {
                // Nothing changed, so return!
                return $filerec->studentapproval;
            }
            $record->approval = $approvalforgroupapproval;
            $record->timemodified = time();
            $DB->update_record('publication_groupapproval', $record);
        } else {
            $record = new stdClass();
            $record->fileid = $pubfileid;
            $record->userid = $userid;
            $record->approval = $approvalforgroupapproval;
            $record->timecreated = time();
            $record->timemodified = $record->timecreated;
            $record->id = $DB->insert_record('publication_groupapproval', $record);
        }

        // Calculate new cumulated studentapproval for caching in file table!
        // Get group members!
        $groupmembers = $this->get_submissionmembers($filerec->userid);
        $stats = [];
        $stats['approving'] = 0;
        $stats['needed'] = count($groupmembers);
        if (!empty($groupmembers)) {
            [$usersql, $userparams] = $DB->get_in_or_equal(array_keys($groupmembers), SQL_PARAMS_NAMED, 'user');
            $select = "fileid = :fileid AND approval = :approval AND userid " . $usersql;
            $params = ['fileid' => $pubfileid, 'approval' => 0] + $userparams;
            if ($DB->record_exists_select('publication_groupapproval', $select, $params)) {
                // If anyone rejected it's rejected, no matter what!
                $approval = 2; // 2 is rejected...
            } else {
                if ($this->get_instance()->groupapproval == PUBLICATION_APPROVAL_SINGLE) {
                    // If only one has to approve, we check for that!
                    $params['approval'] = 1;
                    if ($DB->record_exists_select('publication_groupapproval', $select, $params)) {
                        $approval = 1;
                    } else {
                        $approval = 0;
                    }
                } else {
                    // All group members have to approve!
                    $select = "fileid = :fileid AND approval IS NULL AND userid " . $usersql;
                    $params = ['fileid' => $pubfileid] + $userparams;
                    $approving = $DB->count_records_sql("SELECT count(DISTINCT userid)
                                                           FROM {publication_groupapproval}
                                                          WHERE fileid = :fileid AND approval = 1 AND userid " . $usersql, $params);
                    $stats['approving'] = $approving;
                    $stats['needed'] = count($userparams);
                    if ($approving < count($userparams)) {
                        // Rejected if not every group member has approved the file!
                        $approval = 0;
                    } else {
                        $approval = 1;
                    }
                }
            }
        } else {
            // Group without members, so no one could approve! Should never happen, never ever!
            $approval = 2;
        }

        // Update approval value and return it!
        $filerec->studentapproval = $approval;
        $DB->update_record('publication_file', $filerec);
        $stats['approval'] = $approval;
        return $stats;
    }

    /**
     * Determine and return the teacher's approval status for the given file!
     *
     * @param stored_file $file file to determine approval status for
     * @return int|null teacher's approval status (null pending, 1 approved, all other rejected)
     */
    public function teacher_approval(\stored_file $file) {
        global $DB;

        if (empty($conditions)) {
            static $conditions = [];
            $conditions['publication'] = $this->get_instance()->id;
        }
        $conditions['fileid'] = $file->get_id();

        $teacherapproval = $DB->get_field('publication_file', 'teacherapproval', $conditions);
        $obtainteacherapproval = $this->get_instance()->obtainteacherapproval;
        if (!$obtainteacherapproval) {
            return 1;
        }

        return $teacherapproval;
    }

    /**
     * Determine and return the student's approval status for the given file!
     *
     * @param stored_file $file file to determine approval status for
     * @return int|null student's approval status (null/0 = pending, 1 = rejected, 2 = approved)
     */
    public function student_approval(\stored_file $file) {
        global $DB;

        if (empty($conditions)) {
            static $conditions = [];
            $conditions['publication'] = $this->get_instance()->id;
        }
        $conditions['fileid'] = $file->get_id();

        $studentapproval = $DB->get_field('publication_file', 'studentapproval', $conditions);

        return $studentapproval;
    }

    /**
     * Gets the group members for the specified group. Or users without membership if groupid is 0!
     *
     * @param int $groupid
     * @return stdClass[] Group member's user records.
     */
    public function get_submissionmembers($groupid) {
        global $DB;
        static $availabilityinfo = null;
        if (is_null($availabilityinfo)) {
            $modinfo = get_fast_modinfo($this->course->id);
            $availabilityinfo = new \core_availability\info_module($modinfo->get_cm($this->coursemodule->id));
        }

        if ($this->mode != PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            throw new coding_exception('Cannot be called if files get uploaded or teamsubmission is deactivated!');
        }

        if (!empty($groupid)) {
            $groupmembers = groups_get_members($groupid);
        } else if (!$DB->get_field('assign', 'preventsubmissionnotingroup', ['id' => $this->get_instance()->importfrom])) {
            // If groupid == 0, we get all users without group!
            $groupmembers = [];
            $assigncm = get_coursemodule_from_instance('assign', $this->instance->importfrom);
            $context = context_module::instance($assigncm->id);
            $users = get_enrolled_users($context, "mod/assign:submit", 0);
            if (!empty($users)) {
                foreach ($users as $user) {
                    $ugrps = groups_get_user_groups($this->instance->course, $user->id);
                    if (!count($ugrps[0])) {
                        $groupmembers[$user->id] = $user;
                    }
                }
            }
        } else {
            $groupmembers = [];
        }

        if ($this->get_instance()->availabilityrestriction) {
            $groupmembers = $availabilityinfo->filter_user_list($groupmembers);
        }

        return $groupmembers;
    }

    /**
     * Gets group approval for the specified file!
     *
     * @param int $pubfileid ID of publication file entry in DB
     * @return array cumulated approval for specified file and array with approval details
     */
    public function group_approval($pubfileid) {
        global $DB;

        if ($this->mode != PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            throw new coding_exception('Cannot be called if files get uploaded or teamsubmission is deactivated!');
        }

        $filerec = $DB->get_record('publication_file', ['id' => $pubfileid]);

        // Get group members!
        $groupmembers = $this->get_submissionmembers($filerec->userid);
        if (!empty($groupmembers)) {
            [$usersql, $userparams] = $DB->get_in_or_equal(array_keys($groupmembers), SQL_PARAMS_NAMED, 'user');
            $sql = "SELECT u.*, ga.approval, ga.timemodified AS approvaltime, ga.userid, ga.fileid
                FROM {user} u
            LEFT JOIN {publication_groupapproval} ga
                ON u.id = ga.userid AND ga.fileid = :fileid
                WHERE u.id $usersql";
            $params = ['fileid' => $filerec->id] + $userparams;
            $groupdata = $DB->get_records_sql($sql, $params);
        } else {
            $groupdata = [];
        }

        return [$filerec->studentapproval, $groupdata];
    }

    /**
     * Checks if the current user may access the content of a publication_file record of this instance.
     *
     * @param stdClass|false $pubfile publication_file record
     * @return bool
     */
    protected function can_access_pubfile($pubfile) {
        global $USER;

        if (empty($pubfile) || $pubfile->publication != $this->get_instance()->id) {
            return false;
        }

        return has_capability('mod/publication:approve', $this->get_context())
            || $this->has_filepermission($pubfile->fileid, $USER->id);
    }

    /**
     * Checks if a stored file lives in this instance's attachment file area.
     *
     * @param stored_file $file
     * @return bool
     */
    protected function is_instance_attachment(stored_file $file) {
        return $file->get_contextid() == $this->get_context()->id
            && $file->get_component() === 'mod_publication'
            && $file->get_filearea() === 'attachment';
    }

    /**
     * Returns the publication_file record and stored file for a file of this instance the current user may access.
     *
     * @param int $fileid ID of the stored file (publication_file.fileid)
     * @return array [stdClass publication_file record, stored_file file]
     * @throws moodle_exception if the file doesn't belong to this instance or the user may not access it
     */
    public function get_accessible_file($fileid) {
        global $DB;

        $pubfile = $DB->get_record('publication_file', ['publication' => $this->get_instance()->id, 'fileid' => $fileid]);
        $file = $pubfile ? get_file_storage()->get_file_by_id($pubfile->fileid) : false;

        if (!$file || !$this->is_instance_attachment($file) || !$this->can_access_pubfile($pubfile)) {
            throw new \moodle_exception('exception_file', 'mod_publication');
        }

        return [$pubfile, $file];
    }

    /**
     * Checks if the current user may access a stored file requested via pluginfile.php.
     *
     * @param stored_file $file
     * @return bool
     */
    public function can_access_stored_file(stored_file $file) {
        global $DB;

        if (!$this->is_instance_attachment($file)) {
            return false;
        }

        $pubfile = $DB->get_record('publication_file', ['publication' => $this->get_instance()->id, 'fileid' => $file->get_id()]);
        if (!$pubfile && str_starts_with($file->get_filepath(), '/resources/')) {
            // Online text resources have no record of their own, they share the online text's permissions.
            $pubfile = $DB->get_record('publication_file', [
                'publication' => $this->get_instance()->id,
                'userid' => $file->get_itemid(),
                'type' => PUBLICATION_MODE_ONLINETEXT,
            ], '*', IGNORE_MULTIPLE);
        }

        return $this->can_access_pubfile($pubfile);
    }

    /**
     * Download a single file, returns file content and terminated script.
     *
     * @param int $fileid ID of the submitted file in filespace
     */
    public function download_file($fileid) {
        global $DB;

        [$record, $file] = $this->get_accessible_file($fileid);

        $fs = get_file_storage();
        $itemid = $file->get_itemid();
        if ($record->type == PUBLICATION_MODE_ONLINETEXT) {
            global $CFG;

            if ($this->get_instance()->importfrom == -1) {
                $teamsubmission = false;
            } else {
                $teamsubmission = $this->teamsubmission;
            }
            if (!$teamsubmission) {
                // Get user firstname/lastname.
                $auser = $DB->get_record('user', ['id' => $itemid]);
                $itemname = str_replace(' ', '_', fullname($auser)) . '_';
            } else {
                if (empty($itemid)) {
                    $itemname = get_string('defaultteam', 'assign') . '_';
                } else {
                    $itemname = $DB->get_field('groups', 'name', ['id' => $itemid]) . '_';
                }
            }

            // Create path for new zip file.
            // Zip files.
            $filename = $itemname . $file->get_filename();
            $zipname = str_replace('.html', '.zip', $filename);
            $zipper = new zip_packer();
            $filesforzipping = [];
            $this->add_onlinetext_to_zipfiles($filesforzipping, $file, '', $filename, $fs);
            if (count($filesforzipping) == 1) {
                // We can send the file directly, if it has no resources!
                send_file($file, $filename, 'default', 0, false, true, $file->get_mimetype(), false);
            } else {
                $zipfile = tempnam($CFG->dataroot . '/temp/', 'publication_');
                if ($zipper->archive_to_pathname($filesforzipping, $zipfile)) {
                    send_temp_file($zipfile, $zipname); // Send file and delete after sending.
                }
            }
        } else {
            send_file($file, $file->get_filename(), 'default', 0, false, true, $file->get_mimetype(), false);
        }
        die();
    }

    /**
     * Creates a zip of all uploaded files and sends a zip to the browser
     *
     * @param array|bool $uploaders false => empty zip, true all users, array files from uploaders (users/groups) in array
     */
    public function download_zip($uploaders = []) {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/filelib.php');

        $cm = $this->get_coursemodule();

        $canapprove = has_capability('mod/publication:approve', $this->get_context());
        if ($this->get_instance()->importfrom == -1) {
            $teamsubmission = false;
        } else {
            $teamsubmission = $this->teamsubmission;
        }

        $conditions = [];
        $conditions['publication'] = $this->get_instance()->id;

        $filesforzipping = [];
        $fs = get_file_storage();

        // Get group name for filename.
        $groupname = '';
        $currentgroup = groups_get_activity_group($cm, true);
        if (!empty($currentgroup)) {
            $groupname = $DB->get_field('groups', 'name', ['id' => $currentgroup]) . '-';
        }

        if (!$teamsubmission) {
            $uploaders = $this->get_users($uploaders);
        } else {
            $uploaders = $this->get_groups(0, $uploaders);
        }

        $coursename = format_string($this->course->shortname);
        $instancename = format_string($this->get_instance()->name);
        $groupname = format_string($groupname);
        $filename = str_replace(' ', '_', clean_filename($coursename . '-' .
            $instancename . '-' . $groupname . $this->get_instance()->id . '.zip')); // Name of new zip file.

        $userfields = \core_user\fields::get_name_fields();
        $userfields['id'] = 'id';
        $userfields['username'] = 'username';
        $userfields = implode(', ', $userfields);
        $filenamescounters = [];

        // When names are hidden from students, online-text resource folders inside the ZIP must not
        // embed the owner's/group's name either (regular zip entries carry the plain filename only).
        if ($teamsubmission) {
            $shownames = $canapprove || $this->get_effective_show_setting('showgroupnames');
        } else {
            $shownames = $canapprove || $this->get_effective_show_setting('showparticipantnames');
        }

        // Get all files from each user/group.
        foreach ($uploaders as $uploader) {
            $conditions['userid'] = $uploader;
            $records = $DB->get_records('publication_file', $conditions);
            // Not sure if the code below is used anywhere..
            if (!$teamsubmission) {
                // Get user firstname/lastname.
                $auser = $DB->get_record('user', ['id' => $uploader], $userfields);
                $itemname = fullname($auser);
                $itemunique = $uploader;
            } else {
                if (empty($uploader)) {
                    $itemname = get_string('defaultteam', 'assign');
                } else {
                    $itemname = $DB->get_field('groups', 'name', ['id' => $uploader]);
                }
                $itemunique = '';
            }
            // Up to here.
            if (!$shownames) {
                $itemname = '';
            }

            foreach ($records as $record) {
                $this->add_record_to_zipfiles(
                    $filesforzipping,
                    $filenamescounters,
                    $record,
                    $itemname,
                    $itemunique,
                    $fs,
                    $canapprove
                );
            }
        } // End of foreach.

        if ($zipfile = $this->pack_files($filesforzipping)) {
            send_temp_file($zipfile, $filename); // Send file and delete after sending.
        }
    }

    /**
     * Zip and send the specified files (used by the per-file selection on the start page).
     *
     * @param int[] $fileids Moodle file IDs (publication_file.fileid) to include in the ZIP
     */
    public function download_selectedfiles_zip(array $fileids) {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/filelib.php');

        $canapprove = has_capability('mod/publication:approve', $this->get_context());
        $fs = get_file_storage();

        if ($this->get_instance()->importfrom == -1) {
            $teamsubmission = false;
        } else {
            $teamsubmission = $this->teamsubmission;
        }

        $cm = $this->get_coursemodule();
        $groupname = '';
        $currentgroup = groups_get_activity_group($cm, true);
        if (!empty($currentgroup)) {
            $groupname = $DB->get_field('groups', 'name', ['id' => $currentgroup]) . '-';
        }

        $coursename = format_string($this->course->shortname);
        $instancename = format_string($this->get_instance()->name);
        $groupname = format_string($groupname);
        $filename = str_replace(' ', '_', clean_filename($coursename . '-' .
            $instancename . '-' . $groupname . $this->get_instance()->id . '.zip')); // Name of new zip file.

        $filesforzipping = [];
        $filenamescounters = [];

        // When names are hidden from students, online-text resource folders inside the ZIP must not
        // embed the owner's/group's name either (regular zip entries carry the plain filename only).
        if ($teamsubmission) {
            $shownames = $canapprove || $this->get_effective_show_setting('showgroupnames');
        } else {
            $shownames = $canapprove || $this->get_effective_show_setting('showparticipantnames');
        }

        foreach ($fileids as $fileid) {
            $record = $DB->get_record('publication_file', [
                'publication' => $this->get_instance()->id,
                'fileid' => $fileid,
            ]);
            if (!$record) {
                continue;
            }

            // Resolve the uploader's name for online-text resource-folder naming.
            if (!$teamsubmission) {
                $auser = $DB->get_record('user', ['id' => $record->userid]);
                $itemname = $auser ? fullname($auser) : '';
                $itemunique = $record->userid;
            } else {
                if (empty($record->userid)) {
                    $itemname = get_string('defaultteam', 'assign');
                } else {
                    $itemname = $DB->get_field('groups', 'name', ['id' => $record->userid]);
                }
                $itemunique = '';
            }
            if (!$shownames) {
                $itemname = '';
            }

            $this->add_record_to_zipfiles(
                $filesforzipping,
                $filenamescounters,
                $record,
                $itemname,
                $itemunique,
                $fs,
                $canapprove
            );
        }

        if ($zipfile = $this->pack_files($filesforzipping)) {
            send_temp_file($zipfile, $filename); // Send file and delete after sending.
        }
    }

    /**
     * Adds a single publication_file record's file to the zipping array (with name-collision handling
     * and online-text/resource support). Shared by download_zip() and download_selectedfiles_zip().
     *
     * @param array $filesforzipping array of files for zipping, indexed by zip filename (by reference)
     * @param array $filenamescounters counters used to deduplicate identical filenames (by reference)
     * @param \stdClass $record publication_file DB record
     * @param string $itemname uploader's (user or group) name, used for online-text resource folders
     * @param string $itemunique user ID for individual submissions, empty string for team submissions
     * @param \file_storage $fs file storage instance
     * @param bool $canapprove whether the current user may approve (and thus see all) files
     */
    protected function add_record_to_zipfiles(
        array &$filesforzipping,
        array &$filenamescounters,
        $record,
        $itemname,
        $itemunique,
        \file_storage $fs,
        $canapprove
    ) {
        global $USER;

        if (!($canapprove || $this->has_filepermission($record->fileid, $USER->id))) {
            return;
        }

        $file = $fs->get_file_by_id($record->fileid);
        if (!$file) {
            return;
        }

        // Get files new name.
        $fileext = strstr($file->get_filename(), '.');
        $fileoriginalname = $file->get_filename();
        if (isset($filenamescounters[$fileoriginalname])) {
            $filenamescounters[$fileoriginalname]++;
            $fileoriginal = str_replace($fileext, '', $file->get_filename());
            $fileoriginal .= ' (' . $filenamescounters[$fileoriginalname] . ')';
            $fileforzipname = clean_filename($fileoriginal . $fileext);
        } else {
            $filenamescounters[$fileoriginalname] = 0;
            $fileforzipname = clean_filename($fileoriginalname);
        }
        if (key_exists($fileforzipname, $filesforzipping)) {
            throw new coding_exception('Can\'t overwrite ' . $fileforzipname . '!');
        }
        if ($record->type == PUBLICATION_MODE_ONLINETEXT) {
            $this->add_onlinetext_to_zipfiles($filesforzipping, $file, $itemname, $fileforzipname, $fs, $itemunique);
        } else {
            // Save file name to array for zipping.
            $filesforzipping[$fileforzipname] = $file;
        }
    }

    /**
     * Pack files in ZIP
     *
     * @param object[] $filesforzipping Files for zipping
     * @return string|bool zipped files
     */
    private function pack_files($filesforzipping) {
        global $CFG;
        // Create path for new zip file.
        $tempzip = tempnam($CFG->dataroot . '/temp/', 'publication_');
        // Zip files.
        $zipper = new zip_packer();
        if ($zipper->archive_to_pathname($filesforzipping, $tempzip)) {
            return $tempzip;
        }

        return false;
    }

    /**
     * Adds onlinetext-file to zipping-files including all ressources!
     *
     * @param stored_file[] $filesforzipping array of stored files indexed by filename
     * @param stored_file $file onlinetext-file to add to ZIP
     * @param string $itemname User or group's name to use for filename
     * @param string $fileforzipname Filename to use for the file being added
     * @param file_storage $fs used to get the ressource files for the online-text-file
     * @param string $itemunique user-ID of the uploading user or empty for teamsubmissions
     */
    protected function add_onlinetext_to_zipfiles(
        array &$filesforzipping,
        stored_file $file,
        $itemname,
        $fileforzipname,
        $fs = null,
        $itemunique = ''
    ) {

        if (empty($fs)) {
            $fs = get_file_storage();
        }

        // First we get all ressources!
        $resources = $fs->get_directory_files(
            $this->get_context()->id,
            'mod_publication',
            'attachment',
            $file->get_itemid(),
            '/resources/',
            true,
            false
        );
        if (count($resources) > 0) {
            // If it's an online-Text with resources, we have to add altered content and all the ressources for it!
            $content = $file->get_content();
            // We grabbed the resources already above!
            // Then we change every occurence of the ressource-name from ./resourcename to ./ITEMNAME/resourcename!
            $folder = clean_filename((!empty($itemname) ? $itemname . '_' : '') .
                    (($itemunique != '') ? $itemunique . '_' : '') .
                    'resources');
            foreach ($resources as $resource) {
                $search = './resources/' . $resource->get_filename();
                $replace = $folder . '/' . $resource->get_filename();
                $content = str_replace($search, './' . $replace, $content);
                $filesforzipping[$replace] = $resource;
            }
            /* We add the altered filecontent instead of the stored one        *
             * (needs an array to differentiate between content and filepath)! */
            $filesforzipping[$fileforzipname] = [$content];
        } else {
            $filesforzipping[$fileforzipname] = $file;
        }
    }

    /**
     * Update the teacher approval status for the specified users or groups.
     *
     * @param int[] $userorgroupids An array of user or group IDs.
     * @param string $action The action to perform (e.g., 'approveusers', 'rejectusers', 'resetstudentapproval').
     */
    public function update_users_or_groups_teacherapproval($userorgroupids, $action) {
        global $DB;

        [$usersql, $params] = $DB->get_in_or_equal($userorgroupids, SQL_PARAMS_NAMED, 'user');
        $params['pubid'] = $this->instance->id;
        $select = ' publication=:pubid AND userid ' . $usersql;
        $records = $DB->get_records_select('publication_file', $select, $params);
        $files = [];
        foreach ($records as $record) {
            $files[$record->fileid] = $action;
        }
        $this->update_files_teacherapproval($files);
    }

    /**
     * Changes teacher approval for the specified files
     *
     * @param array $files array of fileids and new approval status, fileid => teacher approval status
     * @return void
     * @throws coding_exception
     * @throws dml_exception
     */
    public function update_files_teacherapproval($files) {
        global $DB, $USER;

        foreach ($files as $fileid => $newfileaction) {
            $file = $DB->get_record(
                'publication_file',
                ['fileid' => $fileid, 'publication' => $this->instance->id],
                "fileid,userid,teacherapproval,id,studentapproval,filename"
            );
            if (!$file) {
                // Ignore file ids that do not belong to this publication instance.
                continue;
            }

            $oldteacherapproval = $file->teacherapproval;
            $oldstudentapproval = $file->studentapproval;

            $teacherapprove = false;
            $teacherreject = false;
            $newteacherapproval = 0;
            $newstatus = '';
            $logstatus = '';

            switch ($newfileaction) {
                case '1':
                case 'approveusers':
                    if ($oldteacherapproval == 1) {
                        continue 2;
                    }
                    $teacherapprove = true;
                    $newstatus = '';
                    $logstatus .= 'approved';
                    $newteacherapproval = 1;
                    break;
                case '2':
                case 'rejectusers':
                    if ($oldteacherapproval == 2) {
                        continue 2;
                    }
                    $teacherreject = true;
                    $newstatus = 'not';
                    $logstatus .= 'rejected';
                    $newteacherapproval = 2;
                    break;
                case 'resetstudentapproval':
                    if (
                        $oldstudentapproval != 1 && $oldstudentapproval != 2
                        && $this->mode != PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION
                    ) {
                        continue 2;
                    }
                    $newstatus = 'revoke';
                    $logstatus .= 'revoked';
                    break;
                default:
                    continue 2;
            }

            $user = $DB->get_record('user', ['id' => $file->userid]);

            $dataforlog = new stdClass();
            $dataforlog->publication = $this->instance->id;
            $dataforlog->approval = $logstatus;
            $dataforlog->userid = $USER->id;
            if ($user && !empty($user->id)) {
                $dataforlog->reluser = $user->id;
            } else {
                $dataforlog->reluser = 0;
            }
            $dataforlog->fileid = $fileid;

            try {
                \mod_publication\event\publication_approval_changed::approval_changed($this->coursemodule, $dataforlog)->trigger();
            } catch (coding_exception $e) {
                throw new Exception("Coding exception while sending notification: " . $e->getMessage());
            }

            if ($teacherapprove || $teacherreject) {
                $DB->set_field('publication_file', 'teacherapproval', $newteacherapproval, ['fileid' => $fileid]);
            } else { // Reset student approval.
                $DB->set_field('publication_file', 'studentapproval', 0, ['fileid' => $fileid]);
                if ($this->mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
                    $groupapprovals = $DB->get_records('publication_groupapproval', ['fileid' => $file->id]);
                    foreach ($groupapprovals as $groupapproval) {
                        $DB->set_field('publication_groupapproval', 'approval', null, ['id' => $groupapproval->id]);
                    }
                }
            }

            if ($this->instance->notifystatuschange != 0) {
                $cm = $this->coursemodule;
                $cmid = $this->coursemodule->id;
                self::send_notification_statuschange($cm, $USER, $newstatus, $file, $cmid, $this);
            }
        }
    }

    /**
     * Updates files from connected assignment
     */
    public function importfiles() {
        global $DB;

        if ($this->instance->mode == PUBLICATION_MODE_IMPORT) {
            $assign = $DB->get_record('assign', ['id' => $this->instance->importfrom, 'course' => $this->course->id]);
            if (!$assign) {
                // Linked assignment no longer exists (e.g. after a restore where it wasn't included);
                // nothing to import. Any already-imported files are kept.
                return false;
            }
            $assignmoduleid = $DB->get_field('modules', 'id', ['name' => 'assign']);
            $assigncm = $DB->get_record('course_modules', [
                    'course' => $assign->course,
                    'module' => $assignmoduleid,
                    'instance' => $assign->id,
            ]);

            $assigncontext = context_module::instance($assigncm->id);

            $this->import_assign_files($assigncm, $assigncontext);
            $this->import_assign_onlinetexts($assigncm, $assigncontext);

            $completion = new completion_info($this->course);
            $cm = $this->coursemodule;
            if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC && $this->instance->completionassignsubmission) {
                $sql = 'SELECT userid, publication FROM {publication_file}
                            WHERE publication = :pubid GROUP BY userid';
                $dbfiles = $DB->get_records_sql($sql, ['pubid' => $this->instance->id]);
                if ($this->mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
                    $groups = $this->get_groups($this->get_groupingid());
                    $users = [];
                    foreach ($groups as $groupid) {
                        $members = $this->get_submissionmembers($groupid);
                        $status = isset($dbfiles[$groupid]);
                        foreach ($members as $member) {
                            if (isset($users[$member->id])) {
                                // If one of the group members has submission, all have.
                                $users[$member->id] = $users[$member->id] || $status;
                            } else {
                                $users[$member->id] = $status;
                            }
                        }
                    }
                    foreach ($users as $userid => $status) {
                        if ($status) {
                            $completion->update_state($cm, COMPLETION_COMPLETE, $userid, false, true);
                        } else {
                            $completion->update_state($cm, COMPLETION_INCOMPLETE, $userid, false, true);
                        }
                    }
                } else {
                    $userids = $this->get_users([], true);
                    foreach ($userids as $userid) {
                        if (isset($dbfiles[$userid])) {
                            $completion->update_state($cm, COMPLETION_COMPLETE, $userid, false, true);
                        } else {
                            $completion->update_state($cm, COMPLETION_INCOMPLETE, $userid, false, true);
                        }
                    }
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Import assignment's submission files!
     *
     * @param object $assigncm Assignment coursemodule object
     * @param object $assigncontext Assignment context object
     */
    protected function import_assign_files($assigncm, $assigncontext) {
        global $DB, $CFG, $OUTPUT;

        $records = $DB->get_records('assignsubmission_file', ['assignment' => $this->get_instance()->importfrom]);

        $fs = get_file_storage();

        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $assigncourse = $DB->get_record('course', ['id' => $assigncm->course]);
        $assignment = new assign($assigncontext, $assigncm, $assigncourse);

        foreach ($records as $record) {
            $files = $fs->get_area_files(
                $assigncontext->id,
                "assignsubmission_file",
                "submission_files",
                $record->submission,
                "id",
                false
            );
            $submission = $DB->get_record('assign_submission', ['id' => $record->submission]);

            $assignfileids = [];
            $assignfiles = [];

            // We only want submissions with status submitted! We keep the rest to clean up draft submissions that
            // went into publication!
            if ($submission->status == ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
                foreach ($files as $file) {
                    $assignfiles[$file->get_id()] = $file;
                    $assignfileids[$file->get_id()] = $file->get_id();
                }
            }

            $conditions = [];
            $conditions['publication'] = $this->get_instance()->id;
            if (empty($assignment->get_instance()->teamsubmission)) {
                $conditions['userid'] = $submission->userid;
            } else {
                $conditions['userid'] = $submission->groupid;
            }
            // We look for regular imported files here!
            $conditions['type'] = PUBLICATION_MODE_IMPORT;

            $oldpubfiles = $DB->get_records('publication_file', $conditions);

            foreach ($oldpubfiles as $oldpubfile) {
                if (in_array($oldpubfile->filesourceid, $assignfileids)) {
                    // File was in assign and is still there.
                    unset($assignfileids[$oldpubfile->filesourceid]);
                } else {
                    // File has been removed from assign.
                    // Remove from publication (file and db entry).
                    if ($file = $fs->get_file_by_id($oldpubfile->fileid)) {
                        $file->delete();
                    }

                    $conditions['id'] = $oldpubfile->id;
                    $dataobject = $DB->get_record('publication_file', ['id' => $conditions['id']]);
                    $cm = $this->coursemodule;
                    \mod_publication\event\publication_file_deleted::create_from_object($cm, $dataobject)->trigger();
                    $DB->delete_records('publication_file', $conditions);
                }
            }

            // Add new files to publication.
            foreach ($assignfileids as $assignfileid) {
                $newfilerecord = new stdClass();
                $newfilerecord->contextid = $this->get_context()->id;
                $newfilerecord->component = 'mod_publication';
                $newfilerecord->filearea = 'attachment';
                if (empty($assignment->get_instance()->teamsubmission)) {
                    $newfilerecord->itemid = $submission->userid;
                } else {
                    $newfilerecord->itemid = $submission->groupid;
                }

                try {
                    $newfile = $fs->create_file_from_storedfile($newfilerecord, $assignfiles[$assignfileid]);

                    $dataobject = new stdClass();
                    $dataobject->publication = $this->get_instance()->id;
                    $importtype = 'user';
                    if (empty($assignment->get_instance()->teamsubmission)) {
                        $dataobject->userid = $submission->userid;
                    } else {
                        $importtype = 'group';
                        $dataobject->userid = $submission->groupid;
                    }
                    $dataobject->timecreated = time();
                    $dataobject->fileid = $newfile->get_id();
                    $dataobject->filesourceid = $assignfileid;
                    $dataobject->filename = $newfile->get_filename();
                    $dataobject->contenthash = "666";
                    $dataobject->type = PUBLICATION_MODE_IMPORT;

                    $dataobject->id = $DB->insert_record('publication_file', $dataobject);
                    $dataobject->typ = $importtype;
                    \mod_publication\event\publication_file_imported::file_added($assigncm, $dataobject)->trigger();

                    if ($this->get_instance()->notifyfilechange != 0) {
                        $cm = get_coursemodule_from_instance('publication', $this->get_instance()->id, 0, false, MUST_EXIST);
                        self::send_notification_filechange($cm, $dataobject);
                    }
                } catch (Exception $e) {
                    // File could not be copied, maybe it does already exist.
                    // Should not happen.
                    echo $OUTPUT->box($OUTPUT->notification($e->getMessage(), 'notifyproblem'), 'generalbox');
                }
            }
        }
    }

    /**
     * Import assignment's onlinetext submissions!
     *
     * @param object $assigncm Assignment coursemodule object
     * @param object $assigncontext Assignment context object
     * @throws coding_exception
     */
    protected function import_assign_onlinetexts($assigncm, $assigncontext) {
        if ($this->get_instance()->mode != PUBLICATION_MODE_IMPORT) {
            return;
        }

        self::update_assign_onlinetext($assigncm, $assigncontext, $this->get_instance()->id, $this->get_context()->id);
    }

    /**
     * Updates the online-submission(s) of a single assignment used via event observer
     *
     * @param stdClass $assigncm Assign's coursemodule object
     * @param stdClass $assigncontext Assign's context object
     * @param int $publicationid Publication's instance ID
     * @param int $contextid Publication's context ID
     * @param int $submissionid (optional) If set, only process this submission, else process all submissions
     */
    public static function update_assign_onlinetext($assigncm, $assigncontext, $publicationid, $contextid, $submissionid = 0) {
        global $USER, $DB, $CFG;

        $fs = get_file_storage();

        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $assigncourse = $DB->get_record('course', ['id' => $assigncm->course]);
        $assignment = new assign($assigncontext, $assigncm, $assigncourse);
        $teamsubmission = $assignment->get_instance()->teamsubmission;
        $cm = get_coursemodule_from_instance('publication', $publicationid, 0, false, MUST_EXIST);
        $publication = new publication($cm);

        $currentonlinetexts = [];
        if (!empty($submissionid)) {
            $records = $DB->get_records('assignsubmission_onlinetext', [
                    'assignment' => $assigncm->instance,
                    'submission' => $submissionid,
            ]);
        } else {
            $records = $DB->get_records('assignsubmission_onlinetext', ['assignment' => $assigncm->instance]);
            $currentonlinetexts = $DB->get_records('publication_file', [
                'publication' => $publicationid,
                'type' => PUBLICATION_MODE_ONLINETEXT,
            ]);
        }
        $filename = get_string('onlinetextfilename', 'assignsubmission_onlinetext');

        foreach ($records as $record) {
            $submission = $DB->get_record('assign_submission', ['id' => $record->submission]);
            $itemid = empty($teamsubmission) ? $submission->userid : $submission->groupid;
            $importtype = empty($teamsubmission) ? 'user' : 'group';

            // First we fetch the resource files (embedded files in text)!
            $fsfiles = $fs->get_area_files(
                $assigncontext->id,
                'assignsubmission_onlinetext',
                ASSIGNSUBMISSION_ONLINETEXT_FILEAREA,
                $submission->id,
                'timemodified',
                false
            );

            foreach ($fsfiles as $file) {
                $filerecord = new \stdClass();
                $filerecord->contextid = $contextid;
                $filerecord->component = 'mod_publication';
                $filerecord->filearea = 'attachment';
                $filerecord->itemid = $itemid;
                $filerecord->filepath = '/resources/';
                $filerecord->filename = $file->get_filename();
                $pathnamehash = $fs->get_pathname_hash(
                    $filerecord->contextid,
                    $filerecord->component,
                    $filerecord->filearea,
                    $filerecord->itemid,
                    $filerecord->filepath,
                    $filerecord->filename
                );

                if ($fs->file_exists_by_hash($pathnamehash)) {
                    $otherfile = $fs->get_file_by_hash($pathnamehash);
                    if ($file->get_contenthash() != $otherfile->get_contenthash()) {
                        // We have to update the file!
                        $otherfile->delete();
                        $fs->create_file_from_storedfile($filerecord, $file);
                    }
                } else {
                    // We have to add the file!
                    $fs->create_file_from_storedfile($filerecord, $file);
                }
            }
            // Now we delete old resource-files, which are no longer present!
            $resources = $fs->get_directory_files(
                $contextid,
                'mod_publication',
                'attachment',
                $itemid,
                '/resources/',
                true,
                false
            );
            foreach ($resources as $resource) {
                $pathnamehash = $fs->get_pathname_hash(
                    $assignment->get_context()->id,
                    'assignsubmission_onlinetext',
                    ASSIGNSUBMISSION_ONLINETEXT_FILEAREA,
                    $submission->id,
                    '/',
                    $resource->get_filename()
                );
                if (!$fs->file_exists_by_hash($pathnamehash)) {
                    $resource->delete();
                }
            }

            /* Here we convert the pluginfile urls to relative urls for the exported html-file
             * (the resources have to be included in the download!) */
            $formattedtext = str_replace('@@PLUGINFILE@@/', './resources/', $record->onlinetext);
            $formattedtext = format_text($formattedtext, $record->onlineformat, ['context' => $assigncontext]);

            $head = '<head><meta charset="UTF-8"></head>';
            $submissioncontent = '<!DOCTYPE html><html>' . $head . '<body>' . $formattedtext . '</body></html>';

            // Does the file exist... let's check it!
            $pathhash = $fs->get_pathname_hash($contextid, 'mod_publication', 'attachment', $itemid, '/', $filename);

            $conditions = [
                    'publication' => $publicationid,
                    'userid' => $itemid,
                    'type' => PUBLICATION_MODE_ONLINETEXT,
            ];
            $pubfile = $DB->get_record('publication_file', $conditions, '*', IGNORE_MISSING);
            if ($pubfile && isset($currentonlinetexts[$pubfile->id])) {
                unset($currentonlinetexts[$pubfile->id]);
            }
            $createnew = false;
            if ($fs->file_exists_by_hash($pathhash)) {
                $file = $fs->get_file_by_hash($pathhash);
                if (empty($formattedtext)) {
                    // The onlinetext was empty, delete the file!
                    if ($pubfile) {
                        \mod_publication\event\publication_file_deleted::create_from_object($assigncm, $pubfile)->trigger();
                        $DB->delete_records('publication_file', $conditions);
                    }
                    $file->delete();
                } else if (
                    ($file->get_timemodified() < $submission->timemodified)
                        && ($file->get_contenthash() != sha1($submissioncontent))
                ) {
                    /* If the submission has been modified after the file,             *
                     * we check for different content-hashes to see if it was changed! */
                    $createnew = true;
                    if (empty($pubfile) || ($file->get_id() == $pubfile->fileid)) {
                        // Everything's alright, we can delete the old file!
                        $file->delete();
                    } else {
                        // Something unexcpected happened!
                        throw new coding_exception('Mismatching fileids (pubfile with id ' . $pubfile->fileid .
                                ' and stored file ' .
                                $file->get_id() . '!');
                    }
                }
            } else if (!empty($formattedtext)) {
                // There exists no such file, so we create one!
                $createnew = true;
            }

            if ($createnew === true) {
                // We gotta create a new one!
                $newfilerecord = new stdClass();
                $newfilerecord->contextid = $contextid;
                $newfilerecord->component = 'mod_publication';
                $newfilerecord->filearea = 'attachment';
                $newfilerecord->itemid = $itemid;
                $newfilerecord->filename = $filename;
                $newfilerecord->filepath = '/';
                $newfile = $fs->create_file_from_string($newfilerecord, $submissioncontent);
                if (!$pubfile) {
                    $pubfile = new stdClass();
                    $pubfile->userid = $itemid;
                    $pubfile->type = PUBLICATION_MODE_ONLINETEXT;
                    $pubfile->publication = $publicationid;
                }
                // The file has been updated, so we set the new time.
                $pubfile->timecreated = time();
                $pubfile->fileid = $newfile->get_id();
                $pubfile->filename = $filename;
                $pubfile->contenthash = $newfile->get_contenthash();
                if (!empty($pubfile->id)) {
                    $dataobject = $pubfile;
                    $dataobject->typ = $importtype;
                    $dataobject->itemid = $itemid;
                    $dataobject->update = true;
                    \mod_publication\event\publication_file_imported::file_added($assigncm, $dataobject)->trigger();
                    $DB->update_record('publication_file', $pubfile);
                } else {
                    $dataobject = $pubfile;
                    $dataobject->id = $DB->insert_record('publication_file', $pubfile);
                    $dataobject->typ = $importtype;
                    $dataobject->itemid = $itemid;
                    \mod_publication\event\publication_file_imported::file_added($assigncm, $dataobject)->trigger();
                }

                if ($publication->get_instance()->notifyfilechange != 0) {
                    self::send_notification_filechange($cm, $dataobject);
                }
            }
        }

        // Clean up orphaned onlinetexts!
        foreach ($currentonlinetexts as $pubfile) { // These online texts no longer exist!
            $resource = $fs->get_file_by_id($pubfile->fileid);
            if ($resource && $resource->get_itemid() == $pubfile->userid) {
                $resource->delete();
                \mod_publication\event\publication_file_deleted::create_from_object($assigncm, $pubfile)->trigger();
                $DB->delete_records('publication_file', ['id' => $pubfile->id]);
            }
        }
    }

    /**
     * Send a notification about the change of the approval status to a student
     * @param stdClass $cm coursemodule
     * @param object $userfrom who cahnged the approval status
     * @param string $newstatus whats the new status
     * @param object $pubfile the publication-file on which the status change took place
     * @param string $pubid id of the publication
     * @param null|stdClass $publication the publication instance
     * @throws coding_exception
     */
    public static function send_notification_statuschange(
        $cm,
        $userfrom,
        $newstatus,
        $pubfile,
        $pubid,
        $publication = null
    ) {
        global $CFG, $DB;
        $sm = get_string_manager();

        if (!$publication) {
            $publication = new publication($cm);
        }

        $notifystatuschange = $publication->get_instance()->notifystatuschange;
        $receivers = [];
        if ($notifystatuschange == PUBLICATION_NOTIFY_TEACHER || $notifystatuschange == PUBLICATION_NOTIFY_ALL) {
            $receivers = $publication->get_graders($userfrom);
        }
        if ($notifystatuschange == PUBLICATION_NOTIFY_STUDENT || $notifystatuschange == PUBLICATION_NOTIFY_ALL) {
            if ($publication->get_mode() == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
                $usersingroup = $publication->get_submissionmembers($pubfile->userid);
                $receivers += $usersingroup;
            } else {
                $student = $DB->get_record('user', ['id' => $pubfile->userid]);
                $receivers[$student->id] = $student;
            }
        }
        if (!empty($receivers)) {
            foreach ($receivers as $receiver) {
                $strsubmitted = $sm->get_string('approvalchange', 'publication', null, $receiver->lang);
                $info = new stdClass();
                $info->username = fullname($userfrom);
                $info->publication = format_string($cm->name, true);
                $info->url = $CFG->wwwroot . '/mod/publication/view.php?id=' . $pubid;
                $info->id = $pubid;
                $info->filename = $pubfile->filename;
                $info->apstatus = $sm->get_string('status:approved' . $newstatus, 'mod_publication', null, $receiver->lang);
                $info->dayupdated = userdate(time(), $sm->get_string('strftimedate', 'core_langconfig', null, $receiver->lang));
                $info->timeupdated = userdate(time(), $sm->get_string('strftimetime24', 'core_langconfig', null, $receiver->lang));

                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE])) {
                    self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE] = [];
                }
                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id])) {
                    self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id] = [];
                }

                $includeheader = !isset(self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id][$receiver->id]);
                $postsubject = $strsubmitted . ': ' . $cm->name;
                $posttext = $publication->email_statuschange_text($info, $receiver->lang, $includeheader);
                $posthtml = $publication->email_statuschange_html($info, $receiver->lang, $includeheader);

                // phpcs:disable moodle.Commenting.TodoComment
                // TODO maybe add check here is receiver is the same as user from. Unless already checked in get_graders().
                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id][$receiver->id])) {
                    $message = new \core\message\message();
                    $message->component = 'mod_publication';
                    $message->name = 'publication_updates';
                    $message->courseid = $cm->course;
                    $message->userfrom = core_user::get_noreply_user();
                    $message->userto = $receiver;
                    $message->subject = $postsubject;
                    $message->fullmessage = '';
                    $message->fullmessagehtml = '';
                    $message->fullmessageformat = FORMAT_HTML;
                    $message->smallmessage = $postsubject;
                    $message->notification = 1;
                    $message->contexturl = $info->url;
                    $message->contexturlname = $info->publication;
                    self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id][$receiver->id] = $message;
                }
                self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id][$receiver->id]->fullmessage .= $posttext;
                self::$pendingnotifications[PUBLICATION_NOTIFY_STATUSCHANGE][$cm->id][$receiver->id]->fullmessagehtml .= $posthtml;
            }
        }
    }

    /**
     * Sends a notification to assigned grades
     * @param object $cm course module
     * @param object $file the file
     * @param stdClass|null $user the user
     * @param stdClass|null $publication object the publication, if available
     * @throws coding_exception
     */
    public static function send_notification_filechange($cm, $file, $user = null, $publication = null) {
        global $CFG, $USER, $DB;
        $sm = get_string_manager();
        if (!$user) {
            $user = $USER;
        }
        if (!$publication) {
            $publication = new publication($cm);
        }

        $stridentifier = $publication->get_instance()->mode == PUBLICATION_MODE_UPLOAD ? 'filechange_upload' : 'filechange_import';
        $assignname = null;
        if ($publication->get_instance()->mode != PUBLICATION_MODE_UPLOAD) {
            $assign = $DB->get_record('assign', [
                    'id' => $publication->get_instance()->importfrom,
                    'course' => $publication->get_instance()->course,
            ]);
            if ($assign) {
                $assignname = $assign->name;
            }
        }

        $notifyfilechange = $publication->get_instance()->notifyfilechange;
        $receivers = [];
        if ($notifyfilechange == PUBLICATION_NOTIFY_TEACHER || $notifyfilechange == PUBLICATION_NOTIFY_ALL) {
            $receivers = $publication->get_graders($user);
        }
        if ($notifyfilechange == PUBLICATION_NOTIFY_STUDENT || $notifyfilechange == PUBLICATION_NOTIFY_ALL) {
            if ($publication->get_mode() == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
                $usersingroup = $publication->get_submissionmembers($file->userid);
                $receivers += $usersingroup;
            } else {
                $student = $DB->get_record('user', ['id' => $file->userid]);
                $receivers[$student->id] = $student;
            }
        }
        if (!empty($receivers)) {
            foreach ($receivers as $receiver) {
                $strsubmitted = $sm->get_string('email:' . $stridentifier . ':subject', 'publication', null, $receiver->lang);
                $info = new stdClass();
                $info->username = fullname($user);
                $info->publication = format_string($publication->get_instance()->name, true);
                $info->url = $CFG->wwwroot . '/mod/publication/view.php?id=' . $cm->id;
                $info->id = $cm->id;
                $info->filename = $file->filename;
                $info->assign = $assignname;
                $info->dayupdated = userdate(time(), $sm->get_string('strftimedate', 'core_langconfig', null, $receiver->lang));
                $info->timeupdated = userdate(time(), $sm->get_string('strftimetime24', 'core_langconfig', null, $receiver->lang));

                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE])) {
                    self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE] = [];
                }
                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id])) {
                    self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id] = [];
                }

                $includeheader = !isset(self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id][$receiver->id]);
                $postsubject = $strsubmitted . ': ' . $info->publication;
                $posttext = $publication->email_filechange_text($info, $receiver->lang, $stridentifier, $includeheader);
                $posthtml = $publication->email_filechange_html($info, $receiver->lang, $stridentifier, $includeheader);

                // phpcs:disable moodle.Commenting.TodoComment
                // TODO maybe add check here is receiver is the same as user from. Unless already checked in get_graders().

                if (!isset(self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id][$receiver->id])) {
                    $message = new \core\message\message();
                    $message->component = 'mod_publication';
                    $message->name = 'publication_updates';
                    $message->courseid = $cm->course;
                    $message->userfrom = core_user::get_noreply_user();
                    $message->userto = $receiver;
                    $message->subject = $postsubject;
                    $message->fullmessage = '';
                    $message->fullmessageformat = FORMAT_HTML;
                    $message->fullmessagehtml = '';
                    $message->smallmessage = $postsubject;
                    $message->notification = 1;
                    $message->contexturl = $info->url;
                    $message->contexturlname = $info->publication;
                    self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id][$receiver->id] = $message;
                }
                self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id][$receiver->id]->fullmessage .= $posttext;
                self::$pendingnotifications[PUBLICATION_NOTIFY_FILECHANGE][$cm->id][$receiver->id]->fullmessagehtml .= $posthtml;
            }
        }
    }

    /**
     * Sends all queued notification messages for publication events.
     */
    public static function send_all_pending_notifications() {
        $sm = get_string_manager();
        foreach (self::$pendingnotifications as $type => $cms) {
            foreach ($cms as $cmid => $users) {
                foreach ($users as $userid => $message) {
                    if ($type == PUBLICATION_NOTIFY_FILECHANGE) {
                        $footerstring = $sm->get_string('email:filechange:footer', 'publication', null, $message->userto->lang);
                        $message->fullmessage .= PHP_EOL . strip_tags($footerstring);
                        $message->fullmessagehtml .= $footerstring;
                    } else {
                        $message->fullmessage .= '';
                        $message->fullmessagehtml .= '</ul>';
                    }
                    try {
                        message_send($message);
                    } catch (coding_exception $e) {
                        throw new Exception("Coding exception while sending notification: " . $e->getMessage());
                    }
                }
            }
        }
    }

    /**
     * Format file content of imported onlinetexts to be rendered as preview.
     *
     * @param int $itemid User's or group's ID
     * @param int $publicationid Publication instance's database ID
     * @param int $contextid Publication instance's context ID
     * @return string formatted HTML snippet ready to be output
     */
    public static function export_onlinetext_for_preview($itemid, $publicationid, $contextid) {
        global $DB;

        // Get file data/record!
        $conditions = [
                'publication' => $publicationid,
                'userid' => $itemid,
                'type' => PUBLICATION_MODE_ONLINETEXT,
        ];
        if (!$pubfile = $DB->get_record('publication_file', $conditions, '*')) {
            return '';
        }

        $cm = get_coursemodule_from_instance('publication', $publicationid, 0, false, MUST_EXIST);
        $publication = new publication($cm);
        if ($publication->get_context()->id != $contextid || !$publication->can_access_pubfile($pubfile)) {
            return '';
        }

        $fs = get_file_storage();
        $file = $fs->get_file_by_id($pubfile->fileid);
        if (!$file || !$publication->is_instance_attachment($file)) {
            return '';
        }
        $content = $file->get_content();

        // Correct ressources filepaths for onine-view!
        $resources = $fs->get_directory_files(
            $contextid,
            'mod_publication',
            'attachment',
            $itemid,
            '/resources/',
            true,
            false
        );
        foreach ($resources as $resource) {
            // phpcs:disable moodle.Commenting.TodoComment
            // TODO watch the encoding of the file's names, in the event of core changing it, we have to change too!
            $filename = rawurlencode($resource->get_filename());
            $search = './resources/' . $filename;
            $replace = '@@PLUGINFILE@@/resources/' . $filename;
            $content = str_replace($search, $replace, $content);
        }
        $content = file_rewrite_pluginfile_urls(
            $content,
            'pluginfile.php',
            $contextid,
            'mod_publication',
            'attachment',
            $itemid
        );

        // Get only the body part!
        $start = strpos($content, '<body>');
        $length = strrpos($content, '</body>') - strpos($content, '<body>');
        if ($start !== false && $length > 0) {
            $content = substr($content, $start, $length);
        } else {
            $content = '';
        }

        return $content;
    }

    // Allowed file-types have been changed in Moodle 3.3 (and form element will probably change in Moodle 3.4 again)!

    /**
     * Get the type sets configured for this publication.
     * Adapted from assignsubmission_file!
     *
     * @return array('groupname', 'mime/type', ...)
     */
    public function get_configured_typesets() {
        $typeslist = (string)$this->instance->allowedfiletypes;

        $sets = self::get_typesets($typeslist);

        return $sets;
    }

    /**
     * Get the type sets passed.
     * Adapted from assignsubmission_file!
     *
     * @param string $types The space , ; separated list of types
     * @return array('groupname', 'mime/type', ...)
     */
    public static function get_typesets($types) {
        $sets = [];
        if (!empty($types)) {
            $sets = preg_split('/[\s,;:"\']+/', $types, -1, PREG_SPLIT_NO_EMPTY);
        }

        return $sets;
    }

    /**
     * Return the accepted types list for the file manager component.
     * Adapted from assignsubmission_file!
     *
     * @return array|string
     */
    public function get_accepted_types() {
        $acceptedtypes = $this->get_configured_typesets();

        if (!empty($acceptedtypes)) {
            return $acceptedtypes;
        }

        return '*';
    }

    /**
     * List the nonexistent file types that need to be removed.
     * Adapted from assignsubmission_file!
     *
     * @param string $types space , or ; separated types
     * @return array A list of the nonexistent file types.
     */
    public static function get_nonexistent_file_types($types) {
        $nonexistent = [];
        foreach (self::get_typesets($types) as $type) {
            // If there's no extensions under that group, it doesn't exist.
            $extensions = file_get_typegroup('extension', [$type]);
            if (empty($extensions)) {
                $nonexistent[$type] = true;
            }
        }

        return array_keys($nonexistent);
    }

    /**
     * Returns a list of teachers that should be notified of the file-upload
     *
     * @param object $user
     * @return array Array of users able to grade
     */
    public function get_graders($user) {
        // Get potential graders!
        $potgraders = get_enrolled_users(
            $this->context,
            'mod/publication:receiveteachernotification',
            0,
            'u.*',
            null,
            0,
            0,
            true
        );
        $graders = [];
        if (groups_get_activity_groupmode($this->coursemodule) == SEPARATEGROUPS) {
            // Separate groups are being used!
            if ($groups = groups_get_all_groups($this->course->id, $user->id)) {
                // Try to find all groups!
                foreach ($groups as $group) {
                    foreach ($potgraders as $t) {
                        if ($t->id == $user->id) {
                            continue; // Do not send self!
                        }
                        if (groups_is_member($group->id, $t->id)) {
                            $graders[$t->id] = $t;
                        }
                    }
                }
            } else {
                // User not in group, try to find graders without group!
                foreach ($potgraders as $t) {
                    if ($t->id == $user->id) {
                        continue; // Do not send to one self!
                    }
                    if (!groups_get_all_groups($this->course->id, $t->id)) { // Ugly hack!
                        $graders[$t->id] = $t;
                    }
                }
            }
        } else {
            foreach ($potgraders as $t) {
                if ($t->id == $user->id) {
                    continue; // Do not send to one self!
                }
                $graders[$t->id] = $t;
            }
        }
        return $graders;
    }

    /**
     * Creates the text content for emails to teachers
     *
     * @param object $info The info used by the 'emailteachermail' language string
     * @param string $lang The language to use
     * @param string $stridentifier The identifier for the string
     * @param bool $includeheader Whether to include the header or not
     * @return string Plain-Text snippet to use in messages
     */
    public function email_filechange_text($info, $lang, $stridentifier, $includeheader = true) {
        $sm = get_string_manager();
        $posttext = '';
        if ($includeheader) {
            $posttext .= format_string($this->course->shortname) . ' -> ' .
                $sm->get_string('modulenameplural', 'publication', null, $lang) . ' -> ' .
                format_string($info->publication) . "\n";
            $posttext .= strip_tags($sm->get_string('email:' . $stridentifier . ':header', 'publication', $info, $lang)) . "\n";
        }
        $posttext .= $info->filename . "\n";
        return $posttext;
    }

    /**
     * Creates the html content for emails to teachers
     *
     * @param object $info The info used by the 'emailteachermailhtml' language string
     * @param string $lang The language to use
     * @param string $stridentifier The identifier for the string
     * @param bool $includeheader Whether to include the header or not
     * @return string HTML snippet to use in messages
     */
    public function email_filechange_html($info, $lang, $stridentifier, $includeheader = true) {
        global $CFG;
        $sm = get_string_manager();
        $posthtml = '';
        if ($includeheader) {
            $posthtml .= '<p><span style="font-family: sans-serif; ">' .
                '<a href="' . $CFG->wwwroot . '/course/view.php?id=' . $this->course->id . '">' .
                format_string($this->course->shortname) . '</a> ->' .
                '<a href="' . $CFG->wwwroot . '/mod/publication/view.php?id=' .
                $info->id . '">' . $sm->get_string('modulenameplural', 'publication', null, $lang) . '</a> ->' .
                '<a href="' . $CFG->wwwroot . '/mod/publication/view.php?id=' . $info->id . '">' .
                format_string($info->publication) . '</a></span></p>';
            $posthtml .= '' . $sm->get_string('email:' . $stridentifier . ':header', 'publication', $info, $lang) . '';
        }
        $posthtml .= '<li>' . $info->filename . '</li>';
        return $posthtml;
    }

    /**
     * Creates the text content for emails to students
     *
     * @param object $info The info used by the 'emailteachermail' language string
     * @param string $lang The language to use
     * @param bool $includeheader Whether to include the header or not
     * @return string Plain-Text snippet to use in messages
     */
    public function email_statuschange_text($info, $lang, $includeheader = true) {
        $sm = get_string_manager();
        $posttext = '';
        if ($includeheader) {
            $posttext .= format_string($this->course->shortname) . ' -> ' .
                $sm->get_string('modulenameplural', 'publication', null, $lang) . ' -> ' .
                format_string($info->publication) . "\n";
            $posttext .= "---------------------------------------------------------------------\n";
            $posttext .= strip_tags($sm->get_string('email:statuschange:header', 'publication', $info, $lang)) . "\n";
        }
        $posttext .= strip_tags($sm->get_string('email:statuschange:filename', 'publication', $info, $lang)) . "\n";
        return $posttext;
    }

    /**
     * Creates the html content for emails to students
     *
     * @param object $info The info used by the 'emailstudentsmailhtml' language string
     * @param string $lang The language to use
     * @param bool $includeheader Whether to include the header or not
     * @return string HTML snippet to use in messages
     */
    public function email_statuschange_html($info, $lang, $includeheader = true) {
        global $CFG;
        $sm = get_string_manager();
        $posthtml = '';
        if ($includeheader) {
            $posthtml .= '<p><span style="font-family: sans-serif; ">' .
                '<a href="' . $CFG->wwwroot . '/course/view.php?id=' . $this->course->id . '">' .
                format_string($this->course->shortname) . '</a> ->' .
                '<a href="' . $CFG->wwwroot . '/mod/publication/view.php?id=' .
                $info->id . '">' . $sm->get_string('modulenameplural', 'publication', null, $lang) . '</a> ->' .
                '<a href="' . $CFG->wwwroot . '/mod/publication/view.php?id=' . $info->id . '">' .
                format_string($info->publication) . '</a></span></p>';
            $posthtml .= '' . $sm->get_string('email:statuschange:header', 'publication', $info, $lang);
        }
        $posthtml .= $sm->get_string('email:statuschange:filename', 'publication', $info, $lang);
        return $posthtml;
    }

    /**
     * Create/update/delete the calendar events for this publication's deadlines, override-aware.
     *
     * There are two deadlines: the upload due date ('due' event, title = activity name) and the
     * approval/release deadline ('approval' event, only when student approval is required). Mirrors
     * quiz_update_events(): a base course-level event per deadline (priority null) plus per-user and
     * per-group override events whose lower priority makes core's calendar show only the overridden
     * event to the affected users (it keeps the MIN(priority) event per module/instance/eventtype).
     *
     * @param stdClass|null $override A single publication_overrides row to (re)build events for, or null
     *                                to rebuild the base events and every override of this instance.
     */
    public function update_calendar_events($override = null) {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $instance = $this->get_instance();

        if ($override === null) {
            // Full refresh: drop everything for this instance and rebuild the base plus all overrides.
            $DB->delete_records('event', ['modulename' => 'publication', 'instance' => $instance->id]);
            $overrides = array_values(
                $DB->get_records('publication_overrides', ['publication' => $instance->id], 'id ASC')
            );
            // The leading null entry represents the base (non-override) events.
            $scopes = array_merge([null], $overrides);
        } else {
            // Single override: drop just its events and rebuild them.
            $this->delete_override_calendar_events($override);
            $scopes = [$override];
        }

        $grouppriorities = $this->get_group_override_priorities();
        $visible = instance_is_visible('publication', $this->instance);

        foreach ($scopes as $scope) {
            $groupid = (!empty($scope) && !empty($scope->groupid)) ? $scope->groupid : 0;
            $userid = (!empty($scope) && !empty($scope->userid)) ? $scope->userid : 0;

            // A group override whose group no longer exists must be skipped.
            if ($groupid && groups_get_group_name($groupid) === false) {
                continue;
            }

            // Effective deadlines for this scope: an override only carries the fields that were set.
            if ($scope === null) {
                $duedate = $instance->duedate;
                $approvaltodate = $instance->approvaltodate;
            } else {
                $duedate = !empty($scope->duedate) ? $scope->duedate : 0;
                $approvaltodate = !empty($scope->approvaltodate) ? $scope->approvaltodate : 0;
            }

            // Upload deadline event (title unchanged: the activity name).
            if ($duedate) {
                $this->create_deadline_event(
                    PUBLICATION_EVENT_TYPE_DUE,
                    $instance->name,
                    $duedate,
                    $userid,
                    $groupid,
                    ($grouppriorities !== null) ? $grouppriorities['duedate'] : null,
                    $visible
                );
            }

            // Approval/release deadline event (only when student approval is required).
            if ($instance->obtainstudentapproval && $approvaltodate) {
                $this->create_deadline_event(
                    PUBLICATION_EVENT_TYPE_APPROVAL,
                    get_string('calendarapprovaltitle', 'publication', $instance->name),
                    $approvaltodate,
                    $userid,
                    $groupid,
                    ($grouppriorities !== null) ? $grouppriorities['approvaltodate'] : null,
                    $visible
                );
            }
        }
    }

    /**
     * Create a single deadline calendar event with the correct override priority.
     *
     * @param string $eventtype PUBLICATION_EVENT_TYPE_DUE or PUBLICATION_EVENT_TYPE_APPROVAL.
     * @param string $name Event title.
     * @param int $timestamp Deadline time.
     * @param int $userid User id for a user override, or 0 for the base/group event.
     * @param int $groupid Group id for a group override, or 0.
     * @param array|null $grouptimepriorities Map of timestamp => priority for group overrides of this kind.
     * @param bool $visible Event visibility.
     */
    private function create_deadline_event($eventtype, $name, $timestamp, $userid, $groupid, $grouptimepriorities, $visible) {
        $instance = $this->get_instance();

        $event = new stdClass();
        $event->eventtype = $eventtype;
        $event->type = CALENDAR_EVENT_TYPE_ACTION; // Necessary to enable this event in block_myoverview.
        $event->name = $name;
        $event->description = '';
        // The events module won't show user events when the courseid is nonzero.
        $event->courseid = $userid ? 0 : $instance->course;
        $event->groupid = $groupid;
        $event->userid = $userid;
        $event->modulename = 'publication';
        $event->instance = $instance->id;
        $event->visible = $visible;
        $event->timestart = $timestamp;
        $event->timesort = $timestamp; // Necessary for block_myoverview.
        $event->timeduration = 0;

        if ($userid) {
            $event->priority = CALENDAR_EVENT_USER_OVERRIDE_PRIORITY;
        } else if ($groupid && $grouptimepriorities !== null && isset($grouptimepriorities[$timestamp])) {
            $event->priority = $grouptimepriorities[$timestamp];
        } else {
            $event->priority = null;
        }

        calendar_event::create($event, false);
    }

    /**
     * Compute calendar-event priorities for this instance's group overrides.
     *
     * Mirrors quiz_get_group_override_priorities() for deadlines: the later a deadline, the lower (=
     * stronger, since core keeps MIN(priority)) its priority number, so a member of several overridden
     * groups sees the latest deadline.
     *
     * @return array|null ['duedate' => [ts => priority], 'approvaltodate' => [ts => priority]] or null if none.
     */
    public function get_group_override_priorities() {
        global $DB;

        $overrides = $DB->get_records_select(
            'publication_overrides',
            'publication = :publication AND groupid IS NOT NULL',
            ['publication' => $this->get_instance()->id],
            '',
            'id, duedate, approvaltodate'
        );
        if (!$overrides) {
            return null;
        }

        $duedates = [];
        $approvaltodates = [];
        foreach ($overrides as $override) {
            if (!empty($override->duedate) && !in_array($override->duedate, $duedates)) {
                $duedates[] = $override->duedate;
            }
            if (!empty($override->approvaltodate) && !in_array($override->approvaltodate, $approvaltodates)) {
                $approvaltodates[] = $override->approvaltodate;
            }
        }

        // Later deadline => stronger priority. Core keeps the MIN(priority) event, so the latest
        // deadline must get the smallest number: sort descending and number from 1.
        rsort($duedates);
        rsort($approvaltodates);
        $priorities = ['duedate' => [], 'approvaltodate' => []];
        $priority = 1;
        foreach ($duedates as $timestamp) {
            $priorities['duedate'][$timestamp] = $priority++;
        }
        $priority = 1;
        foreach ($approvaltodates as $timestamp) {
            $priorities['approvaltodate'][$timestamp] = $priority++;
        }
        return $priorities;
    }

    /**
     * Delete the calendar events belonging to a single override scope (user or group).
     *
     * @param stdClass $override A publication_overrides row (with userid or groupid set).
     */
    public function delete_override_calendar_events($override) {
        global $DB;

        $conds = ['modulename' => 'publication', 'instance' => $this->get_instance()->id];
        if (!empty($override->userid)) {
            $conds['userid'] = $override->userid;
        } else if (!empty($override->groupid)) {
            $conds['groupid'] = $override->groupid;
        } else {
            return;
        }
        $DB->delete_records('event', $conds);
    }

    /**
     * Export overrides data for use in a template.
     *
     * @return stdClass An object containing overrides data for template rendering.
     */
    public function overrides_export_for_template() {
        global $DB;
        $context = new stdClass();

        $editurl = new moodle_url('/mod/publication/overrides_edit.php', ['id' => $this->coursemodule->id]);
        $deleteurl = new moodle_url('/mod/publication/overrides_delete.php', ['id' => $this->coursemodule->id]);

        $context->newoverrideurl = (new moodle_url($editurl, ['overrideid' => -1]))->out(false);

        $overrides = $DB->get_records('publication_overrides', ['publication' => $this->instance->id]);
        $context->overridesempty = count($overrides) == 0;
        $context->overrides = [];
        $isgroupmode = $this->mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION;
        $context->isgroupmode = $isgroupmode;
        if ($isgroupmode) {
            $context->usergroupcoltitle = get_string('group');
            $context->addoverridetitle = get_string('override:add:group', 'mod_publication');
        } else {
            $context->usergroupcoltitle = get_string('user');
            $context->addoverridetitle = get_string('override:add:user', 'mod_publication');
        }

        $userurl = new moodle_url('/user/view.php', ['course' => $this->course->id]);

        if (!empty($overrides)) {
            foreach ($overrides as $override) {
                if ($isgroupmode) {
                    $group = $DB->get_record('groups', ['id' => $override->groupid]);
                    $override->fullname = $group->name;
                } else {
                    $user = $DB->get_record('user', ['id' => $override->userid]);
                    $override->fullname = fullname($user);
                    $userurl->param('id', $override->userid);
                    $override->userurl = $userurl->out(false);
                }
                $override->editurl = (new moodle_url($editurl, ['overrideid' => $override->id]))->out(false);
                $override->deleteurl = (new moodle_url($deleteurl, ['overrideid' => $override->id]))->out(false);
                $override = $this->override_export_for_template_single($override);
                $context->overrides[] = $override;
            }
        }
        return $context;
    }

    /**
     * Export a single override for use in a template.
     *
     * @param stdClass $override The override object.
     * @return stdClass The override object with formatted submission and approval override strings.
     */
    public function override_export_for_template_single($override) {
        $override->submissionoverride = null;
        $override->approvaloverride = null;
        if ($this->mode == PUBLICATION_MODE_FILEUPLOAD && ($override->allowsubmissionsfromdate > 0 || $override->duedate > 0)) {
            $fromto = (object)[
                'from' => userdate($override->allowsubmissionsfromdate),
                'to' => userdate($override->duedate),
            ];
            if ($override->allowsubmissionsfromdate > 0 && $override->duedate > 0) {
                $override->submissionoverride = get_string('override:submission:fromto', 'mod_publication', $fromto);
            } else if ($override->allowsubmissionsfromdate > 0) {
                $override->submissionoverride = get_string('override:submission:from', 'mod_publication', $fromto);
            } else if ($override->duedate > 0) {
                $override->submissionoverride = get_string('override:submission:to', 'mod_publication', $fromto);
            }
        }
        if ($this->instance->obtainstudentapproval == 1 && ($override->approvalfromdate > 0 || $override->approvaltodate > 0)) {
            $fromto = (object)[
                'from' => userdate($override->approvalfromdate),
                'to' => userdate($override->approvaltodate),
            ];
            if ($override->approvalfromdate > 0 && $override->approvaltodate > 0) {
                $override->approvaloverride = get_string('override:approval:fromto', 'mod_publication', $fromto);
            } else if ($override->approvalfromdate > 0) {
                $override->approvaloverride = get_string('override:approval:from', 'mod_publication', $fromto);
            } else if ($override->approvaltodate > 0) {
                $override->approvaloverride = get_string('override:approval:to', 'mod_publication', $fromto);
            }
        }
        return $override;
    }

    /**
     * Save an override record.
     *
     * @param stdClass $formdata The form data containing override information.
     * @return stdClass|null An object with the override ID and a flag indicating if it's a new override,
     *                       or null if no override data is provided.
     */
    public function override_save($formdata) {
        global $DB;
        $overrideresult = new stdClass();
        $overrideresult->overrideid = 0;
        $overrideresult->newoverride = false;
        if (
            (!isset($formdata->allowsubmissionsfromdate) || $formdata->allowsubmissionsfromdate == 0) &&
            (!isset($formdata->duedate) || $formdata->duedate == 0) &&
            (!isset($formdata->approvalfromdate) || $formdata->approvalfromdate == 0) &&
            (!isset($formdata->approvaltodate) || $formdata->approvaltodate == 0)
        ) {
            return null;
        }
        if ($formdata->overrideid != -1) {
            $override = $DB->get_record('publication_overrides', [
                'id' => $formdata->overrideid,
                'publication' => $this->instance->id,
            ]);
            unset($formdata->id);
            unset($formdata->overrideid);
            if (!$override) {
                $formdata->publication = $this->instance->id;
                $overrideresult->overrideid = $DB->insert_record('publication_overrides', $formdata);
                $overrideresult->newoverride = true;
            } else {
                $formdata->id = $override->id;
                $formdata->publication = $this->instance->id;
                $DB->update_record('publication_overrides', $formdata);
                $overrideresult->overrideid = $override->id;
            }
        } else {
            $override = $DB->get_record('publication_overrides', [
                'publication' => $this->instance->id,
                'userid' => $formdata->userid,
                'groupid' => $formdata->groupid,
            ]);
            unset($formdata->id);
            unset($formdata->overrideid);
            if (!$override) {
                $formdata->publication = $this->instance->id;
                $overrideresult->overrideid = $DB->insert_record('publication_overrides', $formdata);
                $overrideresult->newoverride = true;
            } else {
                $formdata->id = $override->id;
                $formdata->publication = $this->instance->id;
                $DB->update_record('publication_overrides', $formdata);
                $overrideresult->overrideid = $override->id;
            }
        }
        return $overrideresult;
    }

    /**
     * Get an override record by its ID.
     *
     * @param int $overrideid The ID of the override record.
     * @return stdClass|null The override object, or null if not found.
     */
    public function override_get($overrideid) {
        global $DB;
        $override = $DB->get_record('publication_overrides', ['id' => $overrideid, 'publication' => $this->instance->id]);
        if ($override) {
            return $this->override_export_for_template_single($override);
        }
        return null;
    }

    /**
     * Delete an override record by its ID.
     *
     * @param int $overrideid The ID of the override record.
     * @return bool True if the override was deleted, false otherwise.
     */
    public function override_delete($overrideid) {
        global $DB;
        $override = $DB->get_record('publication_overrides', ['id' => $overrideid, 'publication' => $this->instance->id]);
        if ($override) {
            $DB->delete_records('publication_overrides', ['id' => $overrideid]);
            return true;
        }
        return false;
    }

    /**
     * Get form data for an override.
     *
     * @param int $overrideid The ID of the override record, or -1 or 0 for a new override.
     * @return stdClass The form data for the override.
     */
    public function override_getformdata($overrideid) {
        global $DB;
        if ($overrideid == -1 || $overrideid == 0) {
            $formdata = new stdClass();
            $formdata->overrideid = -1;
            $formdata->id = $this->coursemodule->id;
            return $formdata;
        }
        $override = $DB->get_record('publication_overrides', ['id' => $overrideid, 'publication' => $this->instance->id]);
        if ($override) {
            $override->overrideid = $override->id;
            $override->id = $this->coursemodule->id;
        }

        return $override;
    }

    /**
     * Get the override record for the current user or group.
     *
     * @return stdClass|null The override object, or null if no override exists for the current user or group.
     */
    public function override_get_currentuserorgroup() {
        global $DB, $USER;
        $override = null;
        if ($this->mode == PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            $groups = groups_get_all_groups($this->course->id, $USER->id);
            if (!empty($groups)) {
                $group = reset($groups);
                $override = $DB->get_record(
                    'publication_overrides',
                    ['publication' => $this->instance->id, 'groupid' => $group->id]
                );
            }
        } else {
            $override = $DB->get_record('publication_overrides', ['publication' => $this->instance->id, 'userid' => $USER->id]);
        }
        if ($override) {
            return $this->override_export_for_template_single($override);
        }
        return null;
    }

    /**
     * This function checks and updates the group approval status for all files in a publication.
     * It checks if the group approval mode is set and updates the approval status of each file
     * based on the group members' approval status.
     * This is especially needed when the group approval mode is changed.
     *
     * @throws \coding_exception
     * @return void
     */
    public function check_and_update_group_approval() {
        global $DB;

        if ($this->get_mode() != PUBLICATION_MODE_ASSIGN_TEAMSUBMISSION) {
            throw new coding_exception('Group approval can only be used in team submission mode.');
        }

        $approvalmode = $this->get_instance()->groupapproval;
        $publicationid = $this->get_instance()->id;
        $allfiles = $DB->get_records('publication_file', ['publication' => $publicationid]);
        foreach ($allfiles as $file) {
            $approval = false;
            $fileid = $file->id;
            $groupapprovalrecords = $DB->get_records('publication_groupapproval', ['fileid' => $fileid]);
            if ($approvalmode == PUBLICATION_APPROVAL_SINGLE) {
                // Single approval mode, check if any group member has approved.
                foreach ($groupapprovalrecords as $groupapproval) {
                    if ($groupapproval->approval == 1) {
                        $approval = true;
                        break;
                    }
                }
            } else if ($approvalmode == PUBLICATION_APPROVAL_ALL) {
                $approval = true;
                $groupmembers = $this->get_submissionmembers($file->userid);
                $groupapproval = $this->get_instance()->groupapproval;
                if (count($groupapprovalrecords) < count($groupmembers)) {
                    // If there are less group approvals than group members, not all group members have approved!
                    $approval = false;
                } else {
                    foreach ($groupapprovalrecords as $groupapproval) {
                        if ($groupapproval->approval != 1) {
                            $approval = false;
                            break;
                        }
                    }
                }
            }
            // Update the file's approval status.
            if ($file->studentapproval != $approval) {
                $DB->set_field('publication_file', 'studentapproval', $approval, ['id' => $fileid]);
            }
        }
    }
}
