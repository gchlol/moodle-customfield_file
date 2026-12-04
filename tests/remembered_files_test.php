<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for showing files without looking in the file area.
 *
 * @package customfield_file
 * @author Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @link https://opensourcelearning.co.uk
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026, Andrew Hancox
 */

namespace customfield_file;

use context_course;
use context_user;
use core_customfield\data_controller as core_data_controller;
use moodle_url;

/**
 * Tests for showing files from the names kept in the data's charvalue, which reports do for every row.
 *
 * @group opensourcelearning
 * @covers \customfield_file\data_controller
 */
final class remembered_files_test extends \advanced_testcase {
    /** @var \core_customfield\field_controller */
    private $field;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $cfgen = $this->getDataGenerator()->get_plugin_generator('core_customfield');
        $this->field = $cfgen->create_field([
            'categoryid' => $cfgen->create_category()->get('id'), 'shortname' => 'files', 'type' => 'file',
            'configdata' => ['maximumfiles' => 10, 'maximumbytes' => 0],
        ]);
    }

    /**
     * A draft area holding files with the given names.
     *
     * @param string[] $names
     * @return int The draft item id.
     */
    private function draft_with_files(array $names): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        foreach ($names as $name) {
            get_file_storage()->create_file_from_string([
                'contextid' => context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => $draftitemid, 'filepath' => '/', 'filename' => $name,
            ], "content of $name");
        }

        return $draftitemid;
    }

    /**
     * Save data for the field holding files with the given names.
     *
     * @param string[] $names
     * @return data_controller
     */
    private function create_data(array $names): data_controller {
        $course = $this->getDataGenerator()->create_course();
        $data = core_data_controller::create(0, (object)[
            'instanceid' => $course->id, 'contextid' => context_course::instance($course->id)->id,
        ], $this->field);
        $data->instance_form_save((object)[$data->get_form_element_name() => $this->draft_with_files($names)]);

        return $data;
    }

    /**
     * The data as a report gets it: made from its record, with no lookups of its own.
     *
     * @param int $dataid
     * @return data_controller
     */
    private function from_record(int $dataid): data_controller {
        global $DB;

        return core_data_controller::create(0, $DB->get_record('customfield_data', ['id' => $dataid]), $this->field);
    }

    /**
     * The url a file is served from.
     *
     * @param int $dataid
     * @param string $name
     * @return string
     */
    private function expected_url(int $dataid, string $name): string {
        global $DB;

        $contextid = $DB->get_field('customfield_data', 'contextid', ['id' => $dataid]);
        return moodle_url::make_pluginfile_url($contextid, 'customfield_file', 'value', $dataid, '/', $name)->out(false);
    }

    public function test_file_names_are_kept(): void {
        $data = $this->create_data(['one.pdf', 'two three.pdf']);

        $remembered = $this->from_record($data->get('id'))->get('charvalue');
        $this->assertStringStartsWith($data->get('id') . '/', $remembered);
        $names = json_decode(substr($remembered, strlen($data->get('id') . '/')));
        $this->assertEqualsCanonicalizing(['one.pdf', 'two three.pdf'], $names);
    }

    public function test_files_shown_without_reads(): void {
        global $DB;

        $dataid = $this->create_data(['one.pdf', 'two three.pdf'])->get('id');
        // The first value on a page loads its template, which is done once and not for each row.
        $this->from_record($dataid)->export_value();

        $data = $this->from_record($dataid);
        $reads = $DB->perf_get_reads();
        $value = $data->export_value();

        $this->assertEquals(0, $DB->perf_get_reads() - $reads);
        foreach (['one.pdf', 'two three.pdf'] as $name) {
            $this->assertStringContainsString(s($this->expected_url($dataid, $name)), $value);
            $this->assertStringContainsString(s($name), $value);
        }
    }

    public function test_no_files_shown_without_reads(): void {
        global $DB;

        $dataid = $this->create_data([])->get('id');
        $expected = $this->from_record($dataid)->export_value();

        $data = $this->from_record($dataid);
        $reads = $DB->perf_get_reads();
        $value = $data->export_value();

        $this->assertEquals(0, $DB->perf_get_reads() - $reads);
        $this->assertEquals($expected, $value);
        $this->assertStringNotContainsString('pluginfile.php', $value);
    }

    public function test_files_looked_up_when_names_not_kept(): void {
        global $DB;

        // As data saved before names were kept, or copied from other data, would be.
        $dataid = $this->create_data(['one.pdf'])->get('id');
        foreach (['', ($dataid + 1) . '/["other.pdf"]'] as $charvalue) {
            $DB->set_field('customfield_data', 'charvalue', $charvalue, ['id' => $dataid]);

            $value = $this->from_record($dataid)->export_value();
            $this->assertStringContainsString(s($this->expected_url($dataid, 'one.pdf')), $value);
            $this->assertStringNotContainsString('other.pdf', $value);
        }
    }

    public function test_too_many_names_to_keep(): void {
        $names = [];
        for ($i = 0; $i < 6; $i++) {
            $names[] = str_repeat(chr(ord('a') + $i), 250) . '.pdf';
        }
        $dataid = $this->create_data($names)->get('id');

        $this->assertSame('', (string)$this->from_record($dataid)->get('charvalue'));
        $value = $this->from_record($dataid)->export_value();
        foreach ($names as $name) {
            $this->assertStringContainsString($name, $value);
        }
    }

    public function test_upgrade_keeps_names_of_existing_files(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/customfield/field/file/db/upgrade.php');

        $withfiles = $this->create_data(['one.pdf', 'two.pdf'])->get('id');
        $withoutfiles = $this->create_data([])->get('id');
        // As data saved before names were kept.
        $DB->set_field('customfield_data', 'charvalue', '', []);
        set_config('version', 2023121401, 'customfield_file');

        xmldb_customfield_file_upgrade(2023121401);

        $names = json_decode(substr($DB->get_field('customfield_data', 'charvalue', ['id' => $withfiles]),
            strlen($withfiles . '/')));
        $this->assertEqualsCanonicalizing(['one.pdf', 'two.pdf'], $names);
        $this->assertEquals($withoutfiles . '/[]', $DB->get_field('customfield_data', 'charvalue', ['id' => $withoutfiles]));
    }
}
