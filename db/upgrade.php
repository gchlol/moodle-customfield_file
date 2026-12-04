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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Database upgrade script
 *
 * @package   customfield_file
 * @author    Tomo Tsuyuki <tomotsuyuki@catalyst-au.net>
 * @copyright 2024 Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\task\manager;
use customfield_file\data_controller;
use customfield_file\task\update_file_context;

/**
 * Function to upgrade customfield database
 *
 * @param int $oldversion the version we are upgrading from
 * @return bool result
 */
function xmldb_customfield_file_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2023121401) {
        // Add adhoc task to update contextid in file records.
        manager::queue_adhoc_task(new update_file_context());
        upgrade_plugin_savepoint(true, 2023121401, 'customfield', 'file');
    }

    if ($oldversion < 2026120400) {
        // Keep the names of each data's files in its charvalue, so showing them needs no file lookup.
        $sql = "SELECT d.id, f.filename
                  FROM {customfield_data} d
                  JOIN {customfield_field} cf ON cf.id = d.fieldid AND cf.type = 'file'
             LEFT JOIN {files} f ON f.component = 'customfield_file' AND f.filearea = 'value'
                       AND f.itemid = d.id AND f.contextid = d.contextid AND f.filename <> '.'
              ORDER BY d.id, f.timemodified, f.id";
        $names = [];
        $save = function(int $dataid, array $filenames) use ($DB) {
            $remembered = data_controller::remembered_files($dataid, $filenames);
            if (core_text::strlen($remembered) > data_controller::MAX_REMEMBERED_LENGTH) {
                $remembered = '';
            }
            $DB->set_field('customfield_data', 'charvalue', $remembered, ['id' => $dataid]);
        };
        $records = $DB->get_recordset_sql($sql);
        $currentid = null;
        foreach ($records as $record) {
            if ($currentid !== null && $currentid != $record->id) {
                $save($currentid, $names);
                $names = [];
            }
            $currentid = (int)$record->id;
            if ($record->filename !== null) {
                $names[] = $record->filename;
            }
        }
        if ($currentid !== null) {
            $save($currentid, $names);
        }
        $records->close();

        upgrade_plugin_savepoint(true, 2026120400, 'customfield', 'file');
    }

    return true;
}
