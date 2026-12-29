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
 * Cases for the checks of the coursework demo snapshot. tests/test_check.php runs them after the general cases.
 *
 * They use new_case, change_db and expect_problems, and $php, $outputdir, $versionpath and $work, from tests/test_check.php.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The demo course and users.
$case = new_case($outputdir, $versionpath, $work, 'course');
change_db($case, "UPDATE mdl_course SET shortname = 'other' WHERE shortname = 'cwdemo'");
expect_problems($php, $case, 'finds no demo course', ['has no demo course cwdemo']);

$case = new_case($outputdir, $versionpath, $work, 'courseworks');
change_db($case, 'DELETE FROM mdl_coursework WHERE id = (SELECT MAX(id) FROM mdl_coursework)');
expect_problems($php, $case, 'finds a coursework missing', ['has 62 courseworks']);

$case = new_case($outputdir, $versionpath, $work, 'user');
change_db($case, "UPDATE mdl_user SET deleted = 1 WHERE username = 'cwdemo_student3'");
expect_problems($php, $case, 'finds a user missing', ['has no user cwdemo_student3']);

$case = new_case($outputdir, $versionpath, $work, 'pdfjs-core');
change_db($case, "UPDATE mdl_config SET value = '0' WHERE name = 'coursework_enablepdfjs'");
expect_problems($php, $case, 'finds coursework_enablepdfjs off', ['coursework_enablepdfjs off']);

$case = new_case($outputdir, $versionpath, $work, 'pdfjs-plugin');
change_db($case, "UPDATE mdl_config_plugins SET value = '0' WHERE plugin = 'mod_coursework' AND name = 'enablepdfjs'");
expect_problems($php, $case, 'finds mod_coursework enablepdfjs off', ['mod_coursework enablepdfjs off']);

$case = new_case($outputdir, $versionpath, $work, 'old-tables');
change_db($case, 'CREATE TABLE mdl_coursework_stage_strategies (id INTEGER PRIMARY KEY)');
expect_problems($php, $case, 'finds old coursework tables', ['old coursework tables']);

$case = new_case($outputdir, $versionpath, $work, 'demo-tool');
change_db($case, "INSERT INTO mdl_config_plugins (plugin, name, value) VALUES ('tool_courseworkdemo', 'version', '1')");
expect_problems($php, $case, 'finds the coursework demo tool', ['coursework demo tool installed']);

$case = new_case($outputdir, $versionpath, $work, 'pdf');
change_db($case, "UPDATE mdl_files SET mimetype = 'text/plain' WHERE component = 'mod_coursework' AND filearea = 'submission'");
expect_problems($php, $case, 'finds no submitted PDF', ['no submitted PDF']);

$case = new_case($outputdir, $versionpath, $work, 'pdf-empty');
change_db($case, "UPDATE mdl_files SET filesize = 0 WHERE component = 'mod_coursework' AND filearea = 'submission'");
expect_problems($php, $case, 'finds only empty submitted PDFs', ['no submitted PDF']);
