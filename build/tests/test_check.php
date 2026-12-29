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
 * Tests check-snapshot.php on copies of a good build.
 *
 * Each case copies the build, adds one fault and runs check-snapshot.php.
 * The case passes when the check reports that fault and nothing else. A few cases allow more, and say why.
 * After a fault in db.sq3 or files.zip, the case writes their new size and sha256 into snapshot.json.
 * Only the check of that fault then fails.
 * The cases of the profile in snapshot.json run too, from profiles/<profile>/test_checks.php.
 *
 * php test_check.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]
 *
 * - --input is a version folder from a build that passes check-snapshot.php. index.json is five folders above it.
 * - --php is the PHP that runs the checks. It defaults to the PHP running the tests. Both need pdo_sqlite and zip.
 * - --workdir is a new folder for the test files. It must not exist. It defaults to a new temporary folder.
 * - The script exits 0 when every case passes, 1 when a case fails or the arguments are bad.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI != 'cli') {
    exit(1);
}

/** The checks being tested. */
const CHECK = __DIR__ . '/../check-snapshot.php';

/**
 * Copies a folder and everything in it.
 *
 * @param string $from
 * @param string $to
 */
function copy_folder(string $from, string $to): void {
    mkdir($to, 0700, true);
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $target = $to . '/' . $items->getSubPathname();
        if ($item->isDir()) {
            mkdir($target, 0700, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

/**
 * Removes a folder.
 *
 * @param string $dir
 */
function remove_folder(string $dir): void {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

/**
 * Sets one value in snapshot.json, one key per level. A null value removes the key.
 *
 * @param string $versiondir
 * @param array $keys
 * @param mixed $value
 */
function set_record_value(string $versiondir, array $keys, mixed $value): void {
    $path = "$versiondir/snapshot.json";
    $record = json_decode(file_get_contents($path), true);
    $level = &$record;
    $last = array_pop($keys);
    foreach ($keys as $key) {
        $level = &$level[$key];
    }
    if ($value === null) {
        unset($level[$last]);
    } else {
        $level[$last] = $value;
    }
    unset($level);
    file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

/**
 * Writes the size and sha256 of db.sq3 and files.zip into snapshot.json.
 *
 * @param string $versiondir
 */
function write_file_hashes(string $versiondir): void {
    clearstatcache();
    foreach (['db.sq3', 'files.zip'] as $file) {
        set_record_value($versiondir, ['files', $file, 'bytes'], filesize("$versiondir/$file"));
        set_record_value($versiondir, ['files', $file, 'sha256'], hash_file('sha256', "$versiondir/$file"));
    }
}

/**
 * Runs SQL on db.sq3 in a copy, then writes its new size and sha256 into snapshot.json.
 *
 * @param string $versiondir
 * @param string $sql
 * @param array $params
 */
function change_db(string $versiondir, string $sql, array $params = []): void {
    $db = new PDO('sqlite:' . "$versiondir/db.sq3", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->prepare($sql)->execute($params);
    $db = null;
    write_file_hashes($versiondir);
}

/**
 * Runs check-snapshot.php on a copy.
 *
 * Its output goes to files in the folder of the copy. A check still running after 600 seconds stops the whole test.
 *
 * @param string $php
 * @param string $versiondir
 * @param bool $publishing
 * @return array [exit code, the problems it reports]
 */
function run_check(string $php, string $versiondir, bool $publishing = false): array {
    $command = [$php, CHECK, $versiondir];
    if ($publishing) {
        $command[] = '--publishing';
    }
    $outfile = tempnam(dirname($versiondir), 'out-');
    $errfile = tempnam(dirname($versiondir), 'err-');
    $proc = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outfile, 'w'], 2 => ['file', $errfile, 'w']],
        $pipes
    );
    $deadline = time() + 600;
    $status = proc_get_status($proc);
    while ($status['running']) {
        if (time() > $deadline) {
            proc_terminate($proc, 9);
            fwrite(STDERR, 'timed out: ' . implode(' ', $command) . "\n");
            exit(1);
        }
        usleep(100000);
        $status = proc_get_status($proc);
    }
    proc_close($proc);
    $code = $status['exitcode'];
    $stderr = file_get_contents($errfile);
    unlink($outfile);
    unlink($errfile);
    // The output of check-snapshot.php ends with a result line. Leave it out. It is not a problem.
    $problems = [];
    foreach (explode("\n", trim($stderr)) as $line) {
        if (str_ends_with($line, 'listed above') || str_contains($line, 'passed every check')) {
            continue;
        }
        $problems[] = $line;
    }
    return [$code, $problems];
}

$failures = [];

/**
 * Prints PASS or FAIL with the label, and records each failure.
 *
 * @param bool $cond
 * @param string $label
 */
function expect(bool $cond, string $label): void {
    global $failures;
    if ($cond) {
        echo "PASS $label\n";
    } else {
        echo "FAIL $label\n";
        $failures[] = $label;
    }
}

/**
 * Copies index.json and the version folder of the good build for one case.
 *
 * @param string $outputdir
 * @param string $versionpath
 * @param string $work
 * @param string $name
 * @return string the version folder of the copy
 */
function new_case(string $outputdir, string $versionpath, string $work, string $name): string {
    copy_folder("$outputdir/$versionpath", "$work/$name/$versionpath");
    copy("$outputdir/index.json", "$work/$name/index.json");
    return "$work/$name/$versionpath";
}

/**
 * Runs the checks on a case and expects the given problems, and by default no others.
 *
 * @param string $php
 * @param string $versiondir
 * @param string $label
 * @param array $expected a part of each problem message
 * @param bool $publishing
 * @param bool $exact false when other problems may be reported too
 */
function expect_problems(
    string $php,
    string $versiondir,
    string $label,
    array $expected,
    bool $publishing = false,
    bool $exact = true
): void {
    [$code, $problems] = run_check($php, $versiondir, $publishing);
    $allfound = true;
    foreach ($expected as $part) {
        $found = false;
        foreach ($problems as $problem) {
            if (str_contains($problem, $part)) {
                $found = true;
            }
        }
        if (!$found) {
            $allfound = false;
        }
    }
    $countok = !$exact || count($problems) == count($expected);
    // Only the first three problems are shown. A case can report thousands.
    $shown = implode(' | ', array_slice($problems, 0, 3));
    expect($code == 2 && $allfound && $countok, "$label [$shown]");
}

$opts = getopt('', ['php:', 'input:', 'workdir:']);
if (empty($opts['input'])) {
    fwrite(STDERR, "usage: php test_check.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]\n");
    exit(1);
}
if (isset($opts['php'])) {
    $php = $opts['php'];
} else {
    $php = PHP_BINARY;
}
$input = realpath($opts['input']);
if (!$input) {
    fwrite(STDERR, $opts['input'] . " does not exist\n");
    exit(1);
}
$outputdir = dirname($input, 5);
$versionpath = substr($input, strlen($outputdir) + 1);
$madework = false;
if (isset($opts['workdir'])) {
    $work = $opts['workdir'];
    if (file_exists($work)) {
        fwrite(STDERR, "$work already exists. --workdir must be a new folder\n");
        exit(1);
    }
} else {
    $work = sys_get_temp_dir() . '/test-check-' . bin2hex(random_bytes(6));
    $madework = true;
}
mkdir($work, 0700, true);

// Every case below copies the input. The input itself must not change.
$inputhashes = [];
foreach (['db.sq3', 'files.zip', 'snapshot.json'] as $file) {
    $inputhashes[$file] = hash_file('sha256', "$input/$file");
}

// The good copy must pass. Otherwise a case cannot show which fault the check found.
// Its buildCommit is set to a committed one. It then passes with --publishing too.
$good = new_case($outputdir, $versionpath, $work, 'good');
set_record_value($good, ['builtWith', 'buildCommit'], str_repeat('a', 40));
[$code, $problems] = run_check($php, $good);
expect($code == 0 && !$problems, 'the good copy passes [' . implode(' | ', $problems) . ']');
$goodcode = $code;
[$code, $problems] = run_check($php, $good, true);
expect($code == 0 && !$problems, 'the good copy passes with --publishing [' . implode(' | ', $problems) . ']');
if ($goodcode == 1 || $code == 1) {
    fwrite(STDERR, "check-snapshot.php could not run on the copy of $input. It exited 1, so the build is not at fault.\n");
    exit(1);
}
if ($failures) {
    fwrite(STDERR, "$input does not pass check-snapshot.php. The cases need a good build.\n");
    exit(1);
}

// A modified build passes without --publishing.
$case = new_case($outputdir, $versionpath, $work, 'modified');
set_record_value($case, ['builtWith', 'buildCommit'], str_repeat('a', 40) . '-modified');
[$code, $problems] = run_check($php, $case);
expect($code == 0 && !$problems, 'passes a modified build without --publishing [' . implode(' | ', $problems) . ']');

[$code, ] = run_check($php, "$work/missing");
expect($code == 1, 'exits 1 on a missing folder');

/**
 * Finds the first file in files.zip that is not the empty file.
 *
 * @param string $versiondir
 * @return string its name in the zip
 */
function used_entry(string $versiondir): string {
    $zip = new ZipArchive();
    $zip->open("$versiondir/files.zip");
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (basename($name) != sha1('')) {
            $zip->close();
            return $name;
        }
    }
    $zip->close();
    return '';
}

// The record and index.json.
$case = new_case($outputdir, $versionpath, $work, 'field');
set_record_value($case, ['profile', 'commit'], null);
expect_problems($php, $case, 'finds a missing field', ['has no profile.commit']);

$case = new_case($outputdir, $versionpath, $work, 'profile');
set_record_value($case, ['profile', 'name'], 'nosuch');
expect_problems($php, $case, 'finds a profile with no folder', ['profile.name nosuch']);

$case = new_case($outputdir, $versionpath, $work, 'schema');
set_record_value($case, ['schema'], 2);
expect_problems($php, $case, 'finds another schema', ['is not schema 1']);

$case = new_case($outputdir, $versionpath, $work, 'index');
file_put_contents("$work/index/index.json", json_encode(['schema' => 1, 'snapshots' => []]));
expect_problems($php, $case, 'finds no entry in index.json', ['has no entry for']);

// Sizes and sha256 values. These two cases do not write new values into snapshot.json.
// An update of the same length changes db.sq3 but not its size.
$case = new_case($outputdir, $versionpath, $work, 'sha256');
$db = new PDO('sqlite:' . "$case/db.sq3", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("UPDATE mdl_config SET value = CASE WHEN substr(value, 1, 1) = 'x' THEN 'y' ELSE 'x' END || substr(value, 2)
    WHERE name = 'siteidentifier'");
$db = null;
expect_problems($php, $case, 'finds db.sq3 changed', ['db.sq3 does not match its sha256']);

$case = new_case($outputdir, $versionpath, $work, 'size');
set_record_value($case, ['files', 'files.zip', 'bytes'], filesize("$case/files.zip") + 1);
expect_problems($php, $case, 'finds files.zip at another size', ['files.zip is']);

// Pad the database sq3 file with zero bytes until just over 100 MB. Expect a failure.
$case = new_case($outputdir, $versionpath, $work, 'db-size');
$handle = fopen("$case/db.sq3", 'r+');
ftruncate($handle, 104857601);
fclose($handle);
write_file_hashes($case);
expect_problems($php, $case, 'finds a db.sq3 over 100 MB', ['over the 100 MB']);

// Padding breaks the zip too. Those problems are allowed here.
$case = new_case($outputdir, $versionpath, $work, 'zip-size');
$handle = fopen("$case/files.zip", 'r+');
ftruncate($handle, 52428801);
fclose($handle);
write_file_hashes($case);
expect_problems($php, $case, 'finds a files.zip over 50 MB', ['over the 50 MB'], false, false);

// Files in the version folder.
$case = new_case($outputdir, $versionpath, $work, 'unlisted');
file_put_contents("$case/localcache.zip", 'A file snapshot.json does not list');
expect_problems($php, $case, 'finds a file snapshot.json does not list', ['localcache.zip is not listed']);

$case = new_case($outputdir, $versionpath, $work, 'other-name');
file_put_contents("$case/notes.txt", 'A file of another name');
set_record_value($case, ['files', 'notes.txt'], ['bytes' => 22, 'sha256' => hash_file('sha256', "$case/notes.txt")]);
expect_problems($php, $case, 'finds a listed file of another name', ['lists notes.txt']);

$case = new_case($outputdir, $versionpath, $work, 'localcache');
file_put_contents("$case/localcache.zip", 'A listed theme cache');
$file = ['bytes' => 20, 'sha256' => hash_file('sha256', "$case/localcache.zip")];
set_record_value($case, ['files', 'localcache.zip'], $file);
[$code, $problems] = run_check($php, $case);
expect($code == 0 && !$problems, 'passes a listed localcache.zip [' . implode(' | ', $problems) . ']');

// The database itself.
$case = new_case($outputdir, $versionpath, $work, 'not-sqlite');
file_put_contents("$case/db.sq3", 'Not a database');
write_file_hashes($case);
[$code, $problems] = run_check($php, $case);
$label = 'finds a db.sq3 that is not a database [' . implode(' | ', $problems) . ']';
expect($code == 2 && count($problems) == 1 && str_contains($problems[0], 'is not an SQLite database'), $label);

$case = new_case($outputdir, $versionpath, $work, 'missing-table');
change_db($case, 'DROP TABLE mdl_upgrade_log');
change_db($case, "INSERT INTO mdl_config_log (userid, timemodified, name) VALUES (2, 0, 'test')");
$label = 'reports a check that cannot run and runs the others';
expect_problems($php, $case, $label, ['check_site_state could not run', 'rows in mdl_config_log'], false, false);
// The version of the version plugin.
$record = json_decode(file_get_contents("$input/snapshot.json"), true);
$versionplugin = $record['profile']['versionPlugin'];
$case = new_case($outputdir, $versionpath, $work, 'db-version');
change_db($case, "UPDATE mdl_config_plugins SET value = '2026000000' WHERE plugin = ? AND name = 'version'", [$versionplugin]);
expect_problems($php, $case, 'finds another plugin version in db.sq3', ["has $versionplugin"]);

$case = new_case($outputdir, $versionpath, $work, 'record-version');
set_record_value($case, ['profile', 'version'], '2026999999');
expect_problems(
    $php,
    $case,
    'finds another plugin version in snapshot.json',
    ["has $versionplugin", 'does not match profile.version']
);

// Settings.
$case = new_case($outputdir, $versionpath, $work, 'release');
change_db($case, "UPDATE mdl_config SET value = '4.5.15 (Build: 1)' WHERE name = 'release'");
expect_problems($php, $case, 'finds another moodle release', ['has moodle 4.5.15 (Build: 1), not the']);

$case = new_case($outputdir, $versionpath, $work, 'paths');
change_db($case, "UPDATE mdl_config SET value = '/usr/bin/gs' WHERE name = 'pathtogs'");
expect_problems($php, $case, 'finds a program path', ['program paths set in pathtogs']);

foreach (['additionalhtmlhead', 'additionalhtmltopofbody', 'additionalhtmlfooter'] as $name) {
    $case = new_case($outputdir, $versionpath, $work, $name);
    change_db($case, "UPDATE mdl_config SET value = '<div>Test</div>' WHERE name = ?", [$name]);
    expect_problems($php, $case, "finds $name set", ["$name set"]);
}

$case = new_case($outputdir, $versionpath, $work, 'siteidentifier');
change_db($case, "UPDATE mdl_config SET value = 'short' WHERE name = 'siteidentifier'");
expect_problems($php, $case, 'finds a short siteidentifier', ['siteidentifier shorter than 20']);

$case = new_case($outputdir, $versionpath, $work, 'siteadmins');
change_db($case, "UPDATE mdl_config SET value = '999999' WHERE name = 'siteadmins'");
expect_problems($php, $case, 'finds a siteadmins id that is not a user', ['no user 999999']);

$case = new_case($outputdir, $versionpath, $work, 'lang');
change_db($case, "UPDATE mdl_config SET value = 'de' WHERE name = 'lang'");
expect_problems($php, $case, 'finds a language that is not en', ["has lang 'de', not en"]);

$case = new_case($outputdir, $versionpath, $work, 'upgraderunning');
change_db($case, "INSERT INTO mdl_config (name, value) VALUES ('upgraderunning', '1')");
expect_problems($php, $case, 'finds upgraderunning', ['upgraderunning setting']);

$case = new_case($outputdir, $versionpath, $work, 'upgrade-error');
change_db($case, "INSERT INTO mdl_upgrade_log (type, info, userid, timemodified) VALUES (2, 'Test error', 0, 0)");
expect_problems($php, $case, 'finds an upgrade error', ['upgrade errors']);

$case = new_case($outputdir, $versionpath, $work, 'maintenance');
change_db($case, "UPDATE mdl_config SET value = '1' WHERE name = 'maintenance_enabled'");
expect_problems($php, $case, 'finds maintenance mode on', ['maintenance mode on']);

$case = new_case($outputdir, $versionpath, $work, 'maintenance-later');
change_db($case, "INSERT INTO mdl_config (name, value) VALUES ('maintenance_later', '1')");
expect_problems($php, $case, 'finds maintenance_later', ['maintenance_later setting']);

// What the scrub removes.
$case = new_case($outputdir, $versionpath, $work, 'password');
change_db($case, "UPDATE mdl_user SET password = ? WHERE username = 'admin'", [password_hash('other', PASSWORD_DEFAULT)]);
expect_problems($php, $case, 'finds a password that is not password', ['user admin without']);

$case = new_case($outputdir, $versionpath, $work, 'auth');
change_db($case, "UPDATE mdl_user SET auth = 'saml2' WHERE username = 'admin'");
expect_problems($php, $case, 'finds a login that is not manual', ['user admin without']);

$case = new_case($outputdir, $versionpath, $work, 'deleted-user');
$hash = password_hash('other', PASSWORD_DEFAULT);
$sql = "INSERT INTO mdl_user (username, auth, password, deleted, mnethostid) VALUES ('olduser', 'saml2', ?, 1, 1)";
change_db($case, $sql, [$hash]);
expect_problems($php, $case, 'finds a deleted account that kept its password', ['user olduser without']);

$rows = [
    'mdl_sessions' => 'INSERT INTO mdl_sessions (sid, userid, timecreated, timemodified) VALUES (\'test\', 2, 0, 0)',
    'mdl_config_log' => 'INSERT INTO mdl_config_log (userid, timemodified, name) VALUES (2, 0, \'test\')',
    'mdl_logstore_standard_log' => 'INSERT INTO mdl_logstore_standard_log
        (edulevel, contextid, contextlevel, contextinstanceid, userid, timecreated) VALUES (0, 1, 10, 0, 2, 0)',
];
foreach ($rows as $table => $sql) {
    $case = new_case($outputdir, $versionpath, $work, $table);
    change_db($case, $sql);
    expect_problems($php, $case, "finds a row in $table", ["rows in $table"]);
}

$case = new_case($outputdir, $versionpath, $work, 'statistics');
change_db($case, 'ANALYZE');
expect_problems($php, $case, 'finds SQLite statistics tables', ['SQLite statistics tables']);

// A table filled and then dropped leaves its pages free.
$case = new_case($outputdir, $versionpath, $work, 'free-pages');
change_db($case, "CREATE TABLE mdl_test AS WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 10000)
    SELECT i, randomblob(100) AS b FROM n");
change_db($case, 'DROP TABLE mdl_test');
expect_problems($php, $case, 'finds free pages', ['free pages']);

// Faults in files.zip.
$case = new_case($outputdir, $versionpath, $work, 'zip-missing');
$name = used_entry($case);
$zip = new ZipArchive();
$zip->open("$case/files.zip");
$zip->deleteName($name);
$zip->close();
write_file_hashes($case);
expect_problems($php, $case, 'finds a file missing from files.zip', ['does not have ' . basename($name)]);

$case = new_case($outputdir, $versionpath, $work, 'zip-extra');
$hash = sha1('An extra file');
$zip = new ZipArchive();
$zip->open("$case/files.zip");
$zip->addFromString(substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . "/$hash", 'An extra file');
$zip->close();
write_file_hashes($case);
expect_problems($php, $case, 'finds an extra file in files.zip', ["has $hash, a file db.sq3 does not use"]);

$case = new_case($outputdir, $versionpath, $work, 'zip-content');
$zip = new ZipArchive();
$zip->open("$case/files.zip");
$zip->addFromString(used_entry($case), 'Different content');
$zip->close();
write_file_hashes($case);
expect_problems($php, $case, 'finds wrong content in files.zip', ['with content of a different sha1']);

$case = new_case($outputdir, $versionpath, $work, 'zip-path');
$zip = new ZipArchive();
$zip->open("$case/files.zip");
$zip->addFromString('notes.txt', 'A file at the wrong path');
$zip->close();
write_file_hashes($case);
expect_problems($php, $case, 'finds a bad path in files.zip', ['at a path that is not']);

$case = new_case($outputdir, $versionpath, $work, 'zip-broken');
file_put_contents("$case/files.zip", 'Not a zip');
write_file_hashes($case);
expect_problems($php, $case, 'finds a files.zip that is not a zip', ['could not be opened']);

// Each extra file is also a file db.sq3 does not use. Those problems are allowed here.
$case = new_case($outputdir, $versionpath, $work, 'zip-many');
$zip = new ZipArchive();
$zip->open("$case/files.zip");
for ($i = 0; $i < 65535; $i++) {
    $hash = sha1("File $i");
    $zip->addFromString(substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . "/$hash", "File $i");
}
$zip->close();
write_file_hashes($case);
expect_problems($php, $case, 'finds more than 65,534 files in files.zip', ['more than 65,534'], false, false);

// Publishing.
$case = new_case($outputdir, $versionpath, $work, 'publishing');
set_record_value($case, ['builtWith', 'buildCommit'], str_repeat('a', 40) . '-modified');
expect_problems($php, $case, 'finds a modified build when publishing', ['buildCommit ending in -modified'], true);

// The cases of the profile use the functions and values above.
$profiletests = __DIR__ . '/../profiles/' . $record['profile']['name'] . '/test_checks.php';
if (is_file($profiletests)) {
    require($profiletests);
}

$unchanged = true;
foreach ($inputhashes as $file => $hash) {
    if (hash_file('sha256', "$input/$file") !== $hash) {
        $unchanged = false;
    }
}
expect($unchanged, 'the input is unchanged');

if ($failures) {
    echo "\nFAILED: " . count($failures) . " tests\n";
    echo "The test files are kept in $work\n";
    exit(1);
} else {
    echo "\nALL PASSED\n";
    if ($madework) {
        remove_folder($work);
    }
    exit(0);
}
