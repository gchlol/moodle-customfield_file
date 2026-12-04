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
 * @package customfield_file
 * @author Andrew Hancox <andrewdchancox@googlemail.com>
 * @author Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @link https://opensourcelearning.co.uk
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2021, Andrew Hancox
 */

namespace customfield_file;

use moodle_url;
use MoodleQuickForm;
use stdClass;

defined('MOODLE_INTERNAL') || die;

class data_controller extends \core_customfield\data_controller {

    /**
     * The longest list of file names that is kept, which is as long as charvalue can be.
     */
    const MAX_REMEMBERED_LENGTH = 1333;

    /**
     * Return the name of the field where the information is stored
     * @return string
     */
    public function datafield(): string {
        return 'intvalue';
    }

    /**
     * Add fields for editing a file field.
     *
     * @param MoodleQuickForm $mform
     */
    public function instance_form_definition(MoodleQuickForm $mform) {
        $mform->addElement('filemanager', $this->get_form_element_name(), $this->get_field()->get_formatted_name(), null, $this->get_filemanageroptions());
    }

    private function get_filemanageroptions() {
        $field = $this->get_field();

        return [
            'maxfiles' => $field->get_configdata_property('maximumfiles'),
            'maxbytes' => $field->get_configdata_property('maximumbytes'),
            'subdirs' => 0,
            'accepted_types' => '*',
        ];
    }

    public function instance_form_save(stdClass $datanew) {
        $fieldname = $this->get_form_element_name();
        if (!property_exists($datanew, $fieldname)) {
            return;
        }

        if (!$this->get('id')) {
            $this->data->set('value', '');
            $this->data->set('valueformat', FORMAT_MOODLE);
            $this->save();
        }

        $context = $this->get_context();
        file_save_draft_area_files(
            $datanew->{$fieldname},
            $context->id,
            'customfield_file',
            "value",
            $this->get('id'),
            $this->get_filemanageroptions()
        );

        parent::instance_form_save($datanew);
        $this->remember_files();
    }

    /**
     * Keep the names of the data's files in its charvalue, so showing them needs no file lookup.
     *
     * The names are kept with the data's id, as "<id>/" followed by a JSON list of them. A copy of the data, for example
     * from a restore, has another id, so it looks its files up instead. So do data with more names than charvalue holds.
     */
    private function remember_files(): void {
        $names = array_map(fn(\stored_file $file) => $file->get_filename(), array_values($this->get_files()));
        $remembered = self::remembered_files($this->get('id'), $names);
        if (\core_text::strlen($remembered) > self::MAX_REMEMBERED_LENGTH) {
            $remembered = '';
        }

        $this->data->set('charvalue', $remembered);
        $this->data->save();
    }

    /**
     * What is kept in charvalue for a data's files.
     *
     * @param int $dataid
     * @param string[] $filenames
     * @return string
     */
    public static function remembered_files(int $dataid, array $filenames): string {
        return $dataid . '/' . json_encode(array_values($filenames));
    }

    /**
     * The data's files, in the order they are shown.
     *
     * @return \stored_file[]
     */
    private function get_files(): array {
        return get_file_storage()->get_area_files($this->get_context()->id, 'customfield_file', 'value', $this->get('id'),
            'timemodified', false);
    }

    /**
     * The urls and names of the data's files.
     *
     * Reports show these on every row, so they come from the names kept in charvalue when there are some, rather than
     * from looking in the file area.
     *
     * @return \stdClass[] Each with url and filename.
     */
    private function get_shown_files(): array {
        $prefix = $this->get('id') . '/';
        $remembered = (string)$this->get('charvalue');
        if ($this->get('id') && str_starts_with($remembered, $prefix)) {
            $names = json_decode(substr($remembered, strlen($prefix)));
            if (is_array($names)) {
                $contextid = $this->get('contextid') ?: $this->get_context()->id;
                return array_map(fn($name) => (object)[
                    'url' => moodle_url::make_pluginfile_url($contextid, 'customfield_file', 'value', $this->get('id'), '/',
                        $name),
                    'filename' => $name,
                ], $names);
            }
        }

        return array_map(fn(\stored_file $file) => (object)[
            'url' => moodle_url::make_pluginfile_url($file->get_contextid(),
                $file->get_component(), $file->get_filearea(), $file->get_itemid(), $file->get_filepath(),
                $file->get_filename()),
            'filename' => $file->get_filename(),
        ], array_values($this->get_files()));
    }

    /**
     * Returns the default value as it would be stored in the database (not in human-readable format).
     *
     * @return mixed
     */
    public function get_default_value() {
        return false;
    }

    public function instance_form_before_set_data($data) {
        $context = $this->get_context();
        $draftideditor = file_get_submitted_draft_itemid($this->get_form_element_name());
        file_prepare_draft_area($draftideditor, $context->id, 'customfield_file',
            'value', $this->get('id'), $this->get_filemanageroptions());
        $data->{$this->get_form_element_name()} = $draftideditor;
    }

    /**
     * Implement the backup callback for the custom field element.
     *
     * @param \backup_nested_element $customfieldelement The custom field element to be backed up.
     */
    public function backup_define_structure(\backup_nested_element $customfieldelement): void {
        $annotations = $customfieldelement->get_file_annotations();

        if (!isset($annotations['customfield_file']['value'])) {
            $customfieldelement->annotate_files('customfield_file', 'value', 'id');
        }
    }

    /**
     * Implement the restore callback for the custom field element.
     *
     * @param \restore_structure_step $step The restore step instance.
     * @param int $newid The new ID for the custom field data after restore.
     * @param int $oldid The original ID of the custom field data before backup.
     */
    public function restore_define_structure(\restore_structure_step $step, int $newid, int $oldid): void {
        if (!$step->get_mappingid('customfield_file_data', $oldid)) {
            $step->set_mapping('customfield_file_data', $oldid, $newid, true);
            $step->add_related_files('customfield_file', 'value', 'customfield_file_data');
        }
    }

    /**
     * Returns value in a human-readable format
     *
     * @return mixed|null value or null if empty
     */
    public function export_value() {
        global $OUTPUT, $PAGE;

        $data = [];

        foreach ($this->get_shown_files() as $file) {
            $data[] = (object)['url' => $file->url->out(false), 'filename' => $file->filename];
        }
        $model = (object)['files' => $data];

        $renderer = $PAGE->get_renderer('core_customfield');
        $customrenderer = 'render_customfield'
            . '_' . $this->get_field()->get_handler()->get_component()
            . '_' . $this->get_field()->get_handler()->get_area()
            . '_' . $this->get_field()->get('shortname');
        if (method_exists($renderer, $customrenderer)) {
            return $renderer->$customrenderer($model);
        }

        return $OUTPUT->render_from_template('customfield_file/exportvalue', $model);
    }

    /**
     * Delete data
     *
     * @return bool
     */
    public function delete() {
        get_file_storage()->delete_area_files($this->get('contextid'), 'customfield_file',
            'value', $this->get('id'));
        return parent::delete();
    }
}
