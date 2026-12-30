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
 * Checks a built snapshot before it is published.
 *
 * php check-snapshot.php <version-folder> [--publishing]
 *
 * - <version-folder> is data/<slug>/<branch>/<release>/<version> in a build output or a snapshots repo checkout.
 *   index.json is five folders above it.
 * - The checks of the profile in snapshot.json run too, from profiles/<profile>/checks.php.
 * - --publishing also checks that the snapshot was built from committed files.
 * - The script reports every problem, then exits 2. It exits 1 on bad arguments or a missing file.
 * - build-snapshot.sh runs it as its last step, without --publishing.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI != 'cli') {
    exit(1);
}

/**
 * Prints the message to stderr and exits with the code.
 *
 * @param string $message
 * @param int $code
 */
function check_fail(string $message, int $code = 2): void {
    fwrite(STDERR, "check-snapshot: $message\n");
    exit($code);
}

/**
 * Reads a JSON file into an array.
 *
 * @param string $path
 * @return array
 */
function check_read_json(string $path): array {
    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data)) {
        check_fail("$path is not valid JSON");
    }
    return $data;
}

/**
 * Gets a value from nested arrays, one key per level.
 *
 * Keys are given as an array because some keys, such as db.sq3, contain dots.
 *
 * @param array $data
 * @param array $keys
 * @return mixed null when a key is missing
 */
function check_get(array $data, array $keys): mixed {
    $value = $data;
    foreach ($keys as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }
        $value = $value[$key];
    }
    return $value;
}

/**
 * Runs a query on db.sq3 and returns the first column of the first row.
 *
 * @param PDO $database
 * @param string $sql
 * @param array $params
 * @return mixed false when there is no row
 */
function check_query_value(PDO $database, string $sql, array $params = []): mixed {
    $statement = $database->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

/**
 * Lists the problems with the fields of snapshot.json.
 *
 * @param array $snapshot
 * @return array
 */
function check_record_fields(array $snapshot): array {
    $problems = [];
    // Every field of schema 1 must be in snapshot.json.
    $fields = [
        ['schema'],
        ['slug'],
        ['profile', 'name'],
        ['profile', 'versionPlugin'],
        ['profile', 'version'],
        ['profile', 'ref'],
        ['profile', 'commit'],
        ['moodle', 'branch'],
        ['moodle', 'version'],
        ['moodle', 'release'],
        ['moodle', 'commit'],
        ['plugins'],
        ['builtWith', 'mchef'],
        ['builtWith', 'playground', 'tag'],
        ['builtWith', 'playground', 'commit'],
        ['builtWith', 'buildCommit'],
        ['siteidentifier'],
        ['files', 'db.sq3', 'bytes'],
        ['files', 'db.sq3', 'sha256'],
        ['files', 'files.zip', 'bytes'],
        ['files', 'files.zip', 'sha256'],
    ];
    foreach ($fields as $keys) {
        if (empty(check_get($snapshot['record'], $keys))) {
            $problems[] = $snapshot['dir'] . '/snapshot.json has no ' . implode('.', $keys);
        }
    }
    if (check_get($snapshot['record'], ['schema']) != 1) {
        $problems[] = $snapshot['dir'] . '/snapshot.json is not schema 1';
    }
    return $problems;
}

/**
 * Lists the problems with the entry of the snapshot in index.json.
 *
 * @param array $snapshot
 * @return array
 */
function check_index_entry(array $snapshot): array {
    // The PR preview Action finds the snapshot through its entry in index.json.
    $recordpath = $snapshot['versionpath'] . '/snapshot.json';
    $snapshots = check_get($snapshot['index'], ['snapshots']);
    if (is_array($snapshots)) {
        foreach ($snapshots as $entry) {
            if (is_array($entry) && check_get($entry, ['record']) == $recordpath) {
                return [];
            }
        }
    }
    return [$snapshot['outputdir'] . "/index.json has no entry for $recordpath"];
}

/**
 * Lists the problems with the files of the version folder and their sizes and sha256 values.
 *
 * @param array $snapshot
 * @return array
 */
function check_files(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $listed = check_get($snapshot['record'], ['files']);
    if (!is_array($listed)) {
        return ["$dir/snapshot.json has no files list"];
    }
    // Only theme profiles have localcache.zip, and only when snapshot.json lists it.
    foreach (array_diff(array_keys($listed), ['db.sq3', 'files.zip', 'localcache.zip']) as $name) {
        $problems[] = "$dir/snapshot.json lists $name, which is not db.sq3, files.zip or localcache.zip";
    }
    foreach (array_diff(scandir($dir), ['.', '..', 'snapshot.json'], array_keys($listed)) as $name) {
        $problems[] = "$dir/$name is not listed in snapshot.json";
    }
    // The PR preview Action checks the same sizes and sha256 values before it uses the snapshot.
    foreach ($listed as $name => $file) {
        $path = "$dir/$name";
        if (!is_file($path)) {
            $problems[] = "$path is listed in snapshot.json but does not exist";
            continue;
        }
        $bytes = check_get((array)$file, ['bytes']);
        if (filesize($path) != $bytes) {
            $problems[] = "$path is " . filesize($path) . " bytes, not $bytes as in snapshot.json";
        }
        if (hash_file('sha256', $path) !== check_get((array)$file, ['sha256'])) {
            $problems[] = "$path does not match its sha256 in snapshot.json";
        }
    }
    // A push with a file over 100 MB fails on GitHub.
    if (filesize("$dir/db.sq3") > 104857600) {
        $problems[] = "$dir/db.sq3 is " . filesize("$dir/db.sq3") . ' bytes, over the 100 MB GitHub takes in one file';
    }
    // The playground resource loader, src/blueprint/resources.js, stops at 50 MB.
    if (filesize("$dir/files.zip") > 52428800) {
        $problems[] = "$dir/files.zip is " . filesize("$dir/files.zip") . ' bytes, over the 50 MB the playground loads';
    }
    return $problems;
}

/**
 * Lists the problems with the version of the version plugin.
 *
 * @param array $snapshot
 * @return array
 */
function check_plugin_version(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    // The version of the version plugin must be the same in db.sq3, snapshot.json and the version folder.
    $plugin = (string)check_get($snapshot['record'], ['profile', 'versionPlugin']);
    $recordversion = (string)check_get($snapshot['record'], ['profile', 'version']);
    $sql = "SELECT value FROM mdl_config_plugins WHERE plugin = ? AND name = 'version'";
    $dbversion = check_query_value($snapshot['database'], $sql, [$plugin]);
    if ($dbversion !== $recordversion) {
        $dbtext = var_export($dbversion, true);
        $problems[] = "$dir/db.sq3 has $plugin $dbtext, not $recordversion as in snapshot.json";
    }
    if (basename($dir) !== $recordversion) {
        $problems[] = "$dir does not match profile.version $recordversion in snapshot.json";
    }
    return $problems;
}

/**
 * Lists the problems with the moodle release.
 *
 * @param array $snapshot
 * @return array
 */
function check_release(array $snapshot): array {
    // The moodle release in db.sq3 must match the release folder above the version folder.
    $folderrelease = basename(dirname($snapshot['dir']));
    $release = (string)check_query_value($snapshot['database'], "SELECT value FROM mdl_config WHERE name = 'release'");
    if (!str_starts_with($release, "$folderrelease ")) {
        return [$snapshot['dir'] . "/db.sq3 has moodle $release, not the $folderrelease release of its folder"];
    }
    return [];
}

/**
 * Lists the problems with the program path settings.
 *
 * @param array $snapshot
 * @return array
 */
function check_program_paths(array $snapshot): array {
    // The playground has none of the programs the pathto settings point at.
    $sql = "SELECT GROUP_CONCAT(name) FROM mdl_config WHERE name LIKE 'pathto%' AND value <> ''";
    $names = check_query_value($snapshot['database'], $sql);
    if ($names) {
        return [$snapshot['dir'] . "/db.sq3 has program paths set in $names"];
    }
    return [];
}

/**
 * Lists the problems with the additional HTML settings.
 *
 * @param array $snapshot
 * @return array
 */
function check_additional_html(array $snapshot): array {
    $problems = [];
    // The three additionalhtml settings add HTML to every page of every PR preview.
    foreach (['additionalhtmlhead', 'additionalhtmltopofbody', 'additionalhtmlfooter'] as $name) {
        if (check_query_value($snapshot['database'], 'SELECT value FROM mdl_config WHERE name = ?', [$name])) {
            $problems[] = $snapshot['dir'] . "/db.sq3 has $name set";
        }
    }
    return $problems;
}

/**
 * Lists the problems with the siteidentifier and siteadmins settings.
 *
 * @param array $snapshot
 * @return array
 */
function check_site_settings(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // The PR preview Action compares siteidentifier before and after the boot, to show it loaded this snapshot.
    $siteidentifier = (string)check_query_value($database, "SELECT value FROM mdl_config WHERE name = 'siteidentifier'");
    if (strlen($siteidentifier) < 20) {
        $problems[] = "$dir/db.sq3 has a siteidentifier shorter than 20 characters";
    }
    // Every id in siteadmins must be a user in db.sq3.
    $siteadmins = (string)check_query_value($database, "SELECT value FROM mdl_config WHERE name = 'siteadmins'");
    foreach (explode(',', $siteadmins) as $id) {
        if (!check_query_value($database, 'SELECT id FROM mdl_user WHERE id = ? AND deleted = 0', [$id])) {
            $problems[] = "$dir/db.sq3 has siteadmins $siteadmins, but no user $id";
        }
    }
    return $problems;
}

/**
 * Lists the problems with the language of the site.
 *
 * @param array $snapshot
 * @return array
 */
function check_language(array $snapshot): array {
    // The snapshot has no language packs. moodle has English only.
    $lang = check_query_value($snapshot['database'], "SELECT value FROM mdl_config WHERE name = 'lang'");
    if ($lang !== 'xx') {
        return [$snapshot['dir'] . '/db.sq3 has lang ' . var_export($lang, true) . ', not en'];
    }
    return [];
}

/**
 * Lists the problems with the upgrade and maintenance state of the site.
 *
 * @param array $snapshot
 * @return array
 */
function check_site_state(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // An upgraderunning setting makes moodle treat the site as in the middle of an upgrade.
    if (check_query_value($database, "SELECT COUNT(*) FROM mdl_config WHERE name = 'upgraderunning'")) {
        $problems[] = "$dir/db.sq3 has an upgraderunning setting";
    }
    // An upgrade_log row of type 2 is an error during the install or an upgrade.
    if (check_query_value($database, 'SELECT COUNT(*) FROM mdl_upgrade_log WHERE type = 2')) {
        $problems[] = "$dir/db.sq3 has upgrade errors in upgrade_log";
    }
    // Maintenance mode shows every PR preview as closed. maintenance_later turns it on at a set time.
    if (check_query_value($database, "SELECT value FROM mdl_config WHERE name = 'maintenance_enabled'")) {
        $problems[] = "$dir/db.sq3 has maintenance mode on";
    }
    if (check_query_value($database, "SELECT COUNT(*) FROM mdl_config WHERE name = 'maintenance_later'")) {
        $problems[] = "$dir/db.sq3 has a maintenance_later setting";
    }
    return $problems;
}

/**
 * Lists the problems the scrub should have left none of: passwords, sessions, logs and old bytes.
 *
 * @param array $snapshot
 * @return array
 */
function check_scrubbed(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    $database = $snapshot['database'];
    // The scrub gives every account except guest the password 'password' and the moodle login.
    $guestid = check_query_value($database, "SELECT value FROM mdl_config WHERE name = 'siteguest'");
    $users = $database->prepare('SELECT username, auth, password FROM mdl_user WHERE id <> ?');
    $users->execute([$guestid]);
    foreach ($users as $user) {
        if ($user['auth'] != 'manual' || !password_verify('password', $user['password'])) {
            $problems[] = "$dir/db.sq3 has user " . $user['username'] . " without the password 'password' and the moodle login";
        }
    }
    foreach (['mdl_sessions', 'mdl_config_log', 'mdl_logstore_standard_log'] as $table) {
        if (check_query_value($database, "SELECT COUNT(*) FROM $table")) {
            $problems[] = "$dir/db.sq3 has rows in $table";
        }
    }
    // SQLite statistics tables keep sample values from indexed columns. Free pages keep the bytes of deleted rows.
    $sql = "SELECT GROUP_CONCAT(name) FROM sqlite_master WHERE type = 'table' AND name LIKE 'sqlite_stat%'";
    $tables = check_query_value($database, $sql);
    if ($tables) {
        $problems[] = "$dir/db.sq3 has the SQLite statistics tables $tables";
    }
    $freepages = check_query_value($database, 'PRAGMA freelist_count');
    if ($freepages) {
        $problems[] = "$dir/db.sq3 has $freepages free pages";
    }
    return $problems;
}

/**
 * Lists the problems with files.zip and the files db.sq3 uses.
 *
 * @param array $snapshot
 * @return array
 */
function check_files_zip(array $snapshot): array {
    $problems = [];
    $dir = $snapshot['dir'];
    // The playground unzips files.zip into moodledata/filedir. Each file must be at the path of its sha1.
    $zip = new ZipArchive();
    if ($zip->open("$dir/files.zip", ZipArchive::RDONLY) !== true) {
        return ["$dir/files.zip could not be opened"];
    }
    // The playground reads at most 65,534 files from one zip.
    if ($zip->numFiles > 65534) {
        $problems[] = "$dir/files.zip has $zip->numFiles files, more than 65,534";
    }
    $ziphashes = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (!preg_match('/^([0-9a-f]{2})\/([0-9a-f]{2})\/(\1\2[0-9a-f]{36})$/', $name, $matches)) {
            $problems[] = "$dir/files.zip has $name at a path that is not aa/bb/<sha1>";
            continue;
        }
        // Hash each file in parts as it is read from the zip. A large file does not fill the memory.
        $hash = hash_init('sha1');
        hash_update_stream($hash, $zip->getStream($name));
        if (hash_final($hash) !== $matches[3]) {
            $problems[] = "$dir/files.zip has $name with content of a different sha1";
        }
        $ziphashes[] = $matches[3];
    }
    $zip->close();

    // Every file db.sq3 uses must be in files.zip, and no other. The empty file may be in either.
    $emptyhash = sha1('');
    $dbhashes = [];
    foreach ($snapshot['database']->query('SELECT DISTINCT contenthash FROM mdl_files') as $row) {
        $dbhashes[] = $row['contenthash'];
    }
    foreach (array_diff($dbhashes, $ziphashes, [$emptyhash]) as $hash) {
        $problems[] = "$dir/files.zip does not have $hash, a file db.sq3 uses";
    }
    foreach (array_diff($ziphashes, $dbhashes, [$emptyhash]) as $hash) {
        $problems[] = "$dir/files.zip has $hash, a file db.sq3 does not use";
    }
    return $problems;
}

/**
 * Lists the problems with the build commit, when publishing.
 *
 * @param array $snapshot
 * @return array
 */
function check_build_commit(array $snapshot): array {
    // A published snapshot must come from committed build files. A test build has a buildCommit ending in -modified.
    $buildcommit = (string)check_get($snapshot['record'], ['builtWith', 'buildCommit']);
    if ($snapshot['publishing'] && str_ends_with($buildcommit, '-modified')) {
        return [$snapshot['dir'] . '/snapshot.json has a buildCommit ending in -modified'];
    }
    return [];
}

$publishing = false;
$folders = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg == '--publishing') {
        $publishing = true;
    } else {
        $folders[] = $arg;
    }
}
if (count($folders) != 1) {
    check_fail('needs one argument, <version-folder>', 1);
}
$versiondir = realpath($folders[0]);
if (!$versiondir || !is_dir($versiondir)) {
    check_fail($folders[0] . ' does not exist', 1);
}
$outputdir = dirname($versiondir, 5);
foreach (["$versiondir/db.sq3", "$versiondir/files.zip", "$versiondir/snapshot.json", "$outputdir/index.json"] as $path) {
    if (!is_file($path)) {
        check_fail("$path does not exist", 1);
    }
}
foreach (['pdo_sqlite', 'zip'] as $extension) {
    if (!extension_loaded($extension)) {
        check_fail("PHP does not have the $extension extension", 1);
    }
}

$record = check_read_json("$versiondir/snapshot.json");
// SQLite opens any file without reading it. The first query finds a file that is not a database.
try {
    $database = new PDO('sqlite:' . "$versiondir/db.sq3", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $database->query('SELECT COUNT(*) FROM sqlite_master');
} catch (PDOException $e) {
    check_fail("$versiondir/db.sq3 is not an SQLite database, " . $e->getMessage());
}
$snapshot = [
    'dir' => $versiondir,
    'outputdir' => $outputdir,
    'versionpath' => substr($versiondir, strlen($outputdir) + 1),
    'record' => $record,
    'index' => check_read_json("$outputdir/index.json"),
    'database' => $database,
    'publishing' => $publishing,
];

$checks = [
    'check_record_fields',
    'check_index_entry',
    'check_files',
    'check_plugin_version',
    'check_release',
    'check_program_paths',
    'check_additional_html',
    'check_site_settings',
    'check_language',
    'check_site_state',
    'check_scrubbed',
    'check_files_zip',
    'check_build_commit',
];
// The checks.php of the profile defines more check functions and returns a list of them.
$profile = (string)check_get($record, ['profile', 'name']);
if (!preg_match('/^[a-z0-9-]+$/', $profile)) {
    check_fail("$versiondir/snapshot.json has no valid profile.name");
}
$profiledir = __DIR__ . "/profiles/$profile";
if (!is_file("$profiledir/profile.sh")) {
    check_fail("$versiondir/snapshot.json has profile.name $profile, but $profiledir has no profile.sh");
}
if (is_file("$profiledir/checks.php")) {
    $checks = array_merge($checks, require("$profiledir/checks.php"));
}

// Each check adds its problems here. A check that cannot run is a problem too, and the other checks still run.
$errors = [];
foreach ($checks as $check) {
    try {
        $errors = array_merge($errors, $check($snapshot));
    } catch (Throwable $e) {
        $errors[] = "$versiondir: $check could not run, " . $e->getMessage();
    }
}

if ($errors) {
    foreach ($errors as $error) {
        fwrite(STDERR, "check-snapshot: $error\n");
    }
    check_fail("$versiondir has the problems listed above");
}
$passed = "check-snapshot: $versiondir passed every check";
if (!$publishing) {
    $passed .= ' except the publishing check';
}
fwrite(STDERR, "$passed\n");
exit(0);
