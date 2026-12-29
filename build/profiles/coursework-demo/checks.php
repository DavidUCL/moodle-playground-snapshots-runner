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
 * Checks of the coursework demo snapshot. check-snapshot.php runs them after the general checks.
 *
 * Each function takes the snapshot array of check-snapshot.php and returns its problems.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Lists the problems with the demo course, its courseworks and its users.
 *
 * @param array $snapshot
 * @return array
 */
function coursework_demo_check_course(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // The coursework demo tool builds this course with its default settings, 3 markers and 10 students.
    $democourse = check_query_value($database, "SELECT id FROM mdl_course WHERE shortname = 'cwdemo'");
    if (!$democourse) {
        $problems[] = "$dir/db.sq3 has no demo course cwdemo";
    } else {
        $courseworks = check_query_value($database, 'SELECT COUNT(*) FROM mdl_coursework WHERE course = ?', [$democourse]);
        if ($courseworks != 63) {
            $problems[] = "$dir/db.sq3 has $courseworks courseworks in cwdemo, not 63";
        }
    }
    $demousers = [];
    for ($i = 1; $i <= 3; $i++) {
        $demousers[] = "cwdemo_marker$i";
    }
    for ($i = 1; $i <= 10; $i++) {
        $demousers[] = "cwdemo_student$i";
    }
    foreach ($demousers as $username) {
        if (!check_query_value($database, 'SELECT id FROM mdl_user WHERE username = ? AND deleted = 0', [$username])) {
            $problems[] = "$dir/db.sq3 has no user $username";
        }
    }
    return $problems;
}

/**
 * Lists the problems with PDF annotation.
 *
 * @param array $snapshot
 * @return array
 */
function coursework_demo_check_pdf(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // The demo shows PDF annotation. Coursework has two enablepdfjs settings, and both must be on.
    if (check_query_value($database, "SELECT value FROM mdl_config WHERE name = 'coursework_enablepdfjs'") != 1) {
        $problems[] = "$dir/db.sq3 has coursework_enablepdfjs off";
    }
    $sql = "SELECT value FROM mdl_config_plugins WHERE plugin = 'mod_coursework' AND name = 'enablepdfjs'";
    if (check_query_value($database, $sql) != 1) {
        $problems[] = "$dir/db.sq3 has mod_coursework enablepdfjs off";
    }
    // A marker can only annotate a submitted PDF.
    $sql = "SELECT COUNT(*) FROM mdl_files
             WHERE component = 'mod_coursework' AND filearea = 'submission' AND mimetype = 'application/pdf' AND filesize > 0";
    if (!check_query_value($database, $sql)) {
        $problems[] = "$dir/db.sq3 has no submitted PDF to annotate";
    }
    return $problems;
}

/**
 * Lists the problems that show the site was not built fresh, or still has the coursework demo tool.
 *
 * @param array $snapshot
 * @return array
 */
function coursework_demo_check_built_fresh(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // Tables from an older coursework schema show that the site was not built fresh.
    $sql = "SELECT GROUP_CONCAT(name) FROM sqlite_master WHERE type = 'table' AND name LIKE 'mdl_coursework_stage_strateg%'";
    $tables = check_query_value($database, $sql);
    if ($tables) {
        $problems[] = "$dir/db.sq3 has old coursework tables $tables";
    }
    // The build uninstalls the coursework demo tool before the export.
    if (check_query_value($database, "SELECT COUNT(*) FROM mdl_config_plugins WHERE plugin = 'tool_courseworkdemo'")) {
        $problems[] = "$dir/db.sq3 has the coursework demo tool installed";
    }
    return $problems;
}

return [
    'coursework_demo_check_course',
    'coursework_demo_check_pdf',
    'coursework_demo_check_built_fresh',
];
