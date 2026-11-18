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
 * Unit tests for the access checks of files served by mod_publication.
 *
 * @package   mod_publication
 * @author    Simeon Naydenov
 * @copyright 2026 Academic Moodle Cooperation {@link http://www.academic-moodle-cooperation.org}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace mod_publication;

use mod_publication\local\tests\base;
use context_user;
use moodle_exception;
use publication;
use stdClass;
use stored_file;

defined('MOODLE_INTERNAL') || die();

// Make sure the code being tested is accessible.
global $CFG;
require_once($CFG->dirroot . '/mod/publication/locallib.php'); // Include the code to test!

/**
 * Tests that only files of the publication instance the user is allowed to see can be accessed.
 *
 * @package   mod_publication
 * @author    Simeon Naydenov
 * @copyright 2026 Academic Moodle Cooperation {@link http://www.academic-moodle-cooperation.org}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \publication::get_accessible_file
 * @covers    \publication::can_access_stored_file
 * @covers    \publication::export_onlinetext_for_preview
 */
final class file_access_test extends base {
    /*
     * The base test class already contains a setUp-method setting up a course including users and groups.
     * Tests run as editing teacher (mod/publication:approve) unless stated otherwise.
     */

    /**
     * A teacher must not be able to download files of a publication in another course.
     */
    public function test_file_of_other_course_is_rejected(): void {
        $publication = $this->create_instance();

        $otherpublication = $this->create_publication_in_other_course();
        $owner = self::getDataGenerator()->create_user();
        $fileid = $this->get_fileid($this->create_upload($owner->id, $otherpublication->id, 'foreign.txt', 'foreign'));

        self::assertFalse($this->can_get_file($publication, $fileid));
    }

    /**
     * A teacher must not be able to download arbitrary stored files not belonging to any publication.
     */
    public function test_file_outside_of_publication_is_rejected(): void {
        $publication = $this->create_instance();
        $file = $this->create_private_file(self::getDataGenerator()->create_user()->id);

        self::assertFalse($this->can_get_file($publication, $file->get_id()));
        self::assertFalse($this->can_get_file($publication, 0));
    }

    /**
     * A publication_file record pointing to a stored file outside of the instance's file area is rejected.
     */
    public function test_record_pointing_outside_of_instance_is_rejected(): void {
        global $DB;

        $publication = $this->create_instance();
        $file = $this->create_private_file($this->students[0]->id);
        $DB->insert_record('publication_file', [
            'publication' => $publication->get_instance()->id,
            'userid' => $this->students[0]->id,
            'timecreated' => time(),
            'fileid' => $file->get_id(),
            'filename' => $file->get_filename(),
            'type' => PUBLICATION_MODE_UPLOAD,
            'studentapproval' => 1,
            'teacherapproval' => 1,
        ]);

        self::assertFalse($this->can_get_file($publication, $file->get_id()));
    }

    /**
     * Teachers may access files of their own instance, even if they are not approved yet.
     */
    public function test_teacher_can_access_unapproved_file_of_own_instance(): void {
        $publication = $this->create_instance();
        $pubfileid = $this->create_upload($this->students[0]->id, $publication->get_instance()->id, 'own.txt', 'own');

        [$record, $file] = $publication->get_accessible_file($this->get_fileid($pubfileid));

        self::assertEquals($pubfileid, $record->id);
        self::assertSame('own.txt', $file->get_filename());
    }

    /**
     * Students may access their own files and other students' files only once they are approved.
     */
    public function test_student_access_depends_on_ownership_and_approval(): void {
        global $DB;

        $publication = $this->create_instance();
        $pubfileid = $this->create_upload($this->students[0]->id, $publication->get_instance()->id, 'own.txt', 'own');
        $fileid = $this->get_fileid($pubfileid);

        self::setUser($this->students[0]);
        self::assertTrue($this->can_get_file($publication, $fileid));

        self::setUser($this->students[1]);
        self::assertFalse($this->can_get_file($publication, $fileid));

        $DB->set_field('publication_file', 'teacherapproval', 1, ['id' => $pubfileid]);
        self::assertTrue($this->can_get_file($publication, $fileid));
    }

    /**
     * Files served via pluginfile.php (online texts and their resources) respect ownership and approval.
     */
    public function test_stored_file_access_for_onlinetext_and_resources(): void {
        global $DB;

        $publication = $this->create_import_instance();
        [$pubfileid, $onlinetext, $resource] = $this->create_onlinetext($publication, $this->students[0]->id, 'text');

        $fs = get_file_storage();
        $unrecorded = $fs->create_file_from_string([
            'contextid' => $publication->get_context()->id,
            'component' => 'mod_publication',
            'filearea' => 'attachment',
            'itemid' => $this->students[0]->id,
            'filepath' => '/',
            'filename' => 'unrecorded.txt',
        ], 'unrecorded');

        $otherpublication = $this->create_publication_in_other_course();
        $foreignpubfileid = $this->create_upload($this->students[0]->id, $otherpublication->id, 'foreign.txt', 'foreign');
        $foreign = $fs->get_file_by_id($this->get_fileid($foreignpubfileid));

        self::assertTrue($publication->can_access_stored_file($onlinetext));
        self::assertTrue($publication->can_access_stored_file($resource));
        self::assertFalse($publication->can_access_stored_file($unrecorded));
        self::assertFalse($publication->can_access_stored_file($foreign));

        self::setUser($this->students[0]);
        self::assertTrue($publication->can_access_stored_file($onlinetext));
        self::assertTrue($publication->can_access_stored_file($resource));

        self::setUser($this->students[1]);
        self::assertFalse($publication->can_access_stored_file($onlinetext));
        self::assertFalse($publication->can_access_stored_file($resource));

        $DB->set_field('publication_file', 'teacherapproval', 1, ['id' => $pubfileid]);
        self::assertTrue($publication->can_access_stored_file($onlinetext));
        self::assertTrue($publication->can_access_stored_file($resource));
    }

    /**
     * The online text preview is only rendered for users allowed to see the online text.
     */
    public function test_onlinetext_preview_respects_approval(): void {
        global $DB;

        $publication = $this->create_import_instance();
        $ownerid = $this->students[0]->id;
        [$pubfileid] = $this->create_onlinetext($publication, $ownerid, '<html><body><p>Previewtext</p></body></html>');
        $instanceid = $publication->get_instance()->id;
        $contextid = $publication->get_context()->id;

        self::assertStringContainsString(
            'Previewtext',
            publication::export_onlinetext_for_preview($ownerid, $instanceid, $contextid)
        );

        self::setUser($this->students[1]);
        self::assertSame('', publication::export_onlinetext_for_preview($ownerid, $instanceid, $contextid));

        $DB->set_field('publication_file', 'teacherapproval', 1, ['id' => $pubfileid]);
        self::assertStringContainsString(
            'Previewtext',
            publication::export_onlinetext_for_preview($ownerid, $instanceid, $contextid)
        );
    }

    /**
     * Creates a publication instance importing from an assignment in the test course.
     *
     * @return publication
     */
    protected function create_import_instance(): publication {
        $assign = self::getDataGenerator()->get_plugin_generator('mod_assign')->create_instance(['course' => $this->course->id]);

        return $this->create_instance([
            'mode' => PUBLICATION_MODE_IMPORT,
            'importfrom' => $assign->id,
        ]);
    }

    /**
     * Creates a publication instance in a new course as admin and switches back to the current user.
     *
     * @return stdClass
     */
    protected function create_publication_in_other_course(): stdClass {
        global $USER;

        $userid = $USER->id;
        self::setAdminUser();
        $othercourse = self::getDataGenerator()->create_course();
        $otherpublication = self::getDataGenerator()->create_module('publication', ['course' => $othercourse->id]);
        self::setUser($userid);

        return $otherpublication;
    }

    /**
     * Checks if the current user gets the file via get_accessible_file().
     *
     * @param publication $publication
     * @param int $fileid
     * @return bool
     */
    protected function can_get_file(publication $publication, int $fileid): bool {
        try {
            $publication->get_accessible_file($fileid);
            return true;
        } catch (moodle_exception $e) {
            self::assertSame('exception_file', $e->errorcode);
            return false;
        }
    }

    /**
     * Returns the stored file's ID for a publication_file record.
     *
     * @param int $pubfileid publication_file.id
     * @return int
     */
    protected function get_fileid(int $pubfileid): int {
        global $DB;

        return (int)$DB->get_field('publication_file', 'fileid', ['id' => $pubfileid], MUST_EXIST);
    }

    /**
     * Creates a file in a user's private files.
     *
     * @param int $userid
     * @return stored_file
     */
    protected function create_private_file(int $userid): stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($userid)->id,
            'component' => 'user',
            'filearea' => 'private',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'private.txt',
        ], 'private');
    }

    /**
     * Simulates an imported online text including one resource file, approved by the student but not by the teacher.
     *
     * @param publication $publication
     * @param int $userid
     * @param string $content
     * @return array [publication_file.id, online text stored_file, resource stored_file]
     */
    protected function create_onlinetext(publication $publication, int $userid, string $content): array {
        global $DB;

        $fs = get_file_storage();
        $filerecord = [
            'contextid' => $publication->get_context()->id,
            'component' => 'mod_publication',
            'filearea' => 'attachment',
            'itemid' => $userid,
            'filepath' => '/',
            'filename' => 'onlinetext.html',
        ];
        $onlinetext = $fs->create_file_from_string($filerecord, $content);
        $resource = $fs->create_file_from_string(['filepath' => '/resources/', 'filename' => 'image.png'] + $filerecord, 'image');

        $pubfileid = $DB->insert_record('publication_file', [
            'publication' => $publication->get_instance()->id,
            'userid' => $userid,
            'timecreated' => time(),
            'fileid' => $onlinetext->get_id(),
            'filename' => $onlinetext->get_filename(),
            'type' => PUBLICATION_MODE_ONLINETEXT,
            'studentapproval' => 1,
        ]);

        return [$pubfileid, $onlinetext, $resource];
    }
}
