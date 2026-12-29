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
 * Tests snapshot-record.php on copies of db.sq3 and files.zip from a good build.
 *
 * Each case copies the two files into a new output folder, sets up one fault and runs snapshot-record.php.
 * The case passes when the script exits with the expected code and message.
 * A case that stops must leave no snapshot.json, no temporary file and index.json as it was.
 *
 * php test_record.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]
 *
 * - --input is a version folder from a build that passes check-snapshot.php. Only its db.sq3, files.zip and the
 *   profile section of its snapshot.json are used.
 * - --php is the PHP that runs the script. It defaults to the PHP running the tests. It needs pdo_sqlite.
 * - --workdir is a new folder for the test files. It must not exist. It defaults to a new temporary folder.
 * - The script exits 0 when every case passes, 1 when a case fails or the arguments are bad.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI != 'cli') {
    exit(1);
}

/** The script being tested. */
const RECORD = __DIR__ . '/../snapshot-record.php';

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
 * Runs snapshot-record.php with the options of a good run, changed by $changes.
 *
 * Its output goes to files in $outputdir. A run still going after 600 seconds stops the whole test.
 *
 * @param string $php
 * @param string $outputdir
 * @param array $options the options of a good run, name => value
 * @param array $changes name => new value, or name => null to leave the option out
 * @param array $extra more arguments, such as --setup=name=value
 * @return array [exit code, stderr]
 */
function run_record(string $php, string $outputdir, array $options, array $changes = [], array $extra = []): array {
    $command = [$php, RECORD, "--output-dir=$outputdir"];
    foreach (array_merge($options, $changes) as $name => $value) {
        if ($value !== null) {
            $command[] = "--$name=$value";
        }
    }
    $command = array_merge($command, $extra);
    $outfile = tempnam($outputdir, 'out-');
    $errfile = tempnam($outputdir, 'err-');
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
    $stderr = trim(file_get_contents($errfile));
    unlink($outfile);
    unlink($errfile);
    return [$status['exitcode'], $stderr];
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
 * Makes a new output folder with a copy of db.sq3 and files.zip in its version folder.
 *
 * @param string $input
 * @param string $versionpath
 * @param string $work
 * @param string $name
 * @return string the new output folder
 */
function new_case(string $input, string $versionpath, string $work, string $name): string {
    mkdir("$work/$name/$versionpath", 0700, true);
    copy("$input/db.sq3", "$work/$name/$versionpath/db.sq3");
    copy("$input/files.zip", "$work/$name/$versionpath/files.zip");
    return "$work/$name";
}

/**
 * Lists the files under a folder, with the sha256 of each.
 *
 * @param string $dir
 * @return array path => sha256
 */
function folder_hashes(string $dir): array {
    $hashes = [];
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($items as $item) {
        $hashes[$item->getPathname()] = hash_file('sha256', $item->getPathname());
    }
    ksort($hashes);
    return $hashes;
}

/**
 * Runs a case that must stop, and checks its exit code, its message and that it changed no file.
 *
 * @param string $php
 * @param string $outputdir
 * @param array $options
 * @param string $label
 * @param int $code the expected exit code
 * @param string $message a part of the expected message
 * @param array $changes
 * @param array $extra
 */
function expect_stop(
    string $php,
    string $outputdir,
    array $options,
    string $label,
    int $code,
    string $message,
    array $changes = [],
    array $extra = []
): void {
    $before = folder_hashes($outputdir);
    [$exitcode, $stderr] = run_record($php, $outputdir, $options, $changes, $extra);
    $unchanged = folder_hashes($outputdir) == $before;
    expect($exitcode == $code && str_contains($stderr, $message) && $unchanged, "$label [$exitcode: $stderr]");
}

$opts = getopt('', ['php:', 'input:', 'workdir:']);
if (empty($opts['input'])) {
    fwrite(STDERR, "usage: php test_record.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]\n");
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
$madework = false;
if (isset($opts['workdir'])) {
    $work = $opts['workdir'];
    if (file_exists($work)) {
        fwrite(STDERR, "$work already exists. --workdir must be a new folder\n");
        exit(1);
    }
} else {
    $work = sys_get_temp_dir() . '/test-record-' . bin2hex(random_bytes(6));
    $madework = true;
}
mkdir($work, 0700, true);

// The options of a good run come from the folder names and the profile section of the input.
$record = json_decode(file_get_contents("$input/snapshot.json"), true);
$version = basename($input);
$release = basename(dirname($input));
$branch = basename(dirname($input, 2));
$slug = basename(dirname($input, 3));
$versionpath = "data/$slug/$branch/$release/$version";
$options = [
    'profile' => $record['profile']['name'],
    'slug' => $slug,
    'branch' => $branch,
    'release' => $release,
    'version-plugin' => $record['profile']['versionPlugin'],
    'version' => $version,
    'version-ref' => 'v1.0',
    'version-commit' => str_repeat('a', 40),
    'moodle-commit' => str_repeat('b', 40),
    'mchef-commit' => str_repeat('c', 40),
    'playground-tag' => 'ucl-v1',
    'playground-commit' => str_repeat('d', 40),
    'build-commit' => str_repeat('e', 40),
];

// A good run without index.json writes snapshot.json and a new index.json, and leaves db.sq3 as it was.
$case = new_case($input, $versionpath, $work, 'good');
$dbhash = hash_file('sha256', "$case/$versionpath/db.sq3");
[$code, $stderr] = run_record($php, $case, $options, [], ['--setup=demoTool=' . str_repeat('f', 40)]);
$wrote = $code == 0 && is_file("$case/$versionpath/snapshot.json") && is_file("$case/index.json");
expect($wrote, "a good run writes snapshot.json and index.json [$code: $stderr]");
if ($failures) {
    fwrite(STDERR, "snapshot-record.php does not pass a good run on $input. The other cases need it.\n");
    exit(1);
}
$written = json_decode(file_get_contents("$case/$versionpath/snapshot.json"), true);
$index = json_decode(file_get_contents("$case/index.json"), true);
$values = [
    $written['profile']['version'] == $version,
    $written['profile']['setup']['demoTool'] == str_repeat('f', 40),
    $written['builtWith']['playground']['tag'] == 'ucl-v1',
    $written['files']['db.sq3']['sha256'] == $dbhash,
    $index['snapshots'] == [[
        'slug' => $slug,
        'branch' => $branch,
        'release' => $release,
        'version' => $version,
        'playgroundTag' => 'ucl-v1',
        'record' => "$versionpath/snapshot.json",
    ]],
];
expect(!in_array(false, $values, true), 'snapshot.json and index.json have the values of the run');
expect(hash_file('sha256', "$case/$versionpath/db.sq3") === $dbhash, 'a good run leaves db.sq3 as it was');

// An entry already in index.json stays first. The new entry goes after it.
$case = new_case($input, $versionpath, $work, 'keep-order');
$earlier = ['slug' => 'other', 'record' => 'data/other/snapshot.json'];
file_put_contents("$case/index.json", json_encode(['schema' => 1, 'snapshots' => [$earlier]]));
[$code, $stderr] = run_record($php, $case, $options);
$index = json_decode((string)file_get_contents("$case/index.json"), true);
$kept = $code == 0 && $index['snapshots'][0] == $earlier && $index['snapshots'][1]['record'] == "$versionpath/snapshot.json";
expect($kept, "keeps the entries already in index.json, in order [$code: $stderr]");

// Bad arguments exit 1.
$case = new_case($input, $versionpath, $work, 'arguments');
expect_stop($php, $case, $options, 'exits 1 on a missing option', 1, 'needs --slug, once', ['slug' => null]);
expect_stop($php, $case, $options, 'exits 1 on a version that is not a number', 1, '--version is not valid', ['version' => '12a']);
$label = 'exits 1 on a setup value that is not name=value';
expect_stop($php, $case, $options, $label, 1, '--setup is not name=value', [], ['--setup=bad']);
unlink("$case/$versionpath/files.zip");
expect_stop($php, $case, $options, 'exits 1 on a version folder without files.zip', 1, 'files.zip does not exist');

$case = new_case($input, $versionpath, $work, 'record-exists');
file_put_contents("$case/$versionpath/snapshot.json", '{}');
expect_stop($php, $case, $options, 'exits 1 on a version folder that has snapshot.json', 1, 'snapshot.json already exists');

// A database that does not match the version folder exits 2.
$case = new_case($input, $versionpath, $work, 'plugin-version');
$changes = ['version' => '2000010100'];
rename("$case/$versionpath", "$case/data/$slug/$branch/$release/2000010100");
expect_stop($php, $case, $options, 'finds another plugin version in db.sq3', 2, 'not --version 2000010100', $changes);

$case = new_case($input, $versionpath, $work, 'release');
rename("$case/data/$slug/$branch/$release", "$case/data/$slug/$branch/1.0.0");
expect_stop($php, $case, $options, 'finds another moodle release in db.sq3', 2, 'not --release 1.0.0', ['release' => '1.0.0']);

$case = new_case($input, $versionpath, $work, 'not-sqlite');
file_put_contents("$case/$versionpath/db.sq3", 'Not a database');
expect_stop($php, $case, $options, 'finds a db.sq3 that cannot be read', 2, 'db.sq3 could not be read');

// A bad index.json exits 2.
$case = new_case($input, $versionpath, $work, 'index-schema');
file_put_contents("$case/index.json", json_encode(['schema' => 2, 'snapshots' => []]));
expect_stop($php, $case, $options, 'exits 2 on an index.json of another schema', 2, 'is not a schema 1 index');

$case = new_case($input, $versionpath, $work, 'index-entry');
file_put_contents("$case/index.json", json_encode(['schema' => 1, 'snapshots' => [['record' => "$versionpath/snapshot.json"]]]));
expect_stop($php, $case, $options, 'exits 2 on an entry already in index.json', 2, "already has $versionpath/snapshot.json");

// A version folder the script cannot write to leaves no snapshot.json and no temporary file.
$case = new_case($input, $versionpath, $work, 'read-only');
chmod("$case/$versionpath", 0500);
expect_stop($php, $case, $options, 'stops cleanly when snapshot.json cannot be written', 2, 'snapshot.json could not be written');
chmod("$case/$versionpath", 0700);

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
