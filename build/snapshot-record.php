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
 * Writes snapshot.json for a version folder and adds the version folder to index.json.
 *
 * php snapshot-record.php --output-dir=<dir> --profile=<name> --slug=<slug> --branch=<branch> --release=<release>
 *     --version-plugin=<plugin> --version=<version> --version-ref=<ref> --version-commit=<sha> --moodle-commit=<sha>
 *     --mchef-commit=<sha> --playground-tag=<tag> --playground-commit=<sha> --build-commit=<sha> [--setup=<name>=<value> ...]
 *
 * - The version folder is <output-dir>/data/<slug>/<branch>/<release>/<version>. It must have db.sq3 and files.zip.
 * - localcache.zip in the version folder is listed too, when it is there.
 * - index.json in <output-dir> is created if it is missing. Entries already in it are kept in order.
 * - build-snapshot.sh runs this script after it copies db.sq3 and files.zip into the version folder.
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
function record_fail(string $message, int $code = 2): void {
    fwrite(STDERR, "snapshot-record: $message\n");
    exit($code);
}

/**
 * Writes the data to the file as JSON, through a temporary file renamed into place.
 *
 * A write that stops partway leaves the old file whole.
 *
 * @param string $path
 * @param array $data
 */
function record_write_json(string $path, array $data): void {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!$json) {
        record_fail("$path could not be encoded as JSON, " . json_last_error_msg());
    }
    $temppath = "$path.tmp";
    if (!file_put_contents($temppath, $json . "\n") || !rename($temppath, $path)) {
        if (file_exists($temppath)) {
            unlink($temppath);
        }
        record_fail("$path could not be written");
    }
}

// Every option is needed. The value is the pattern it must match.
$patterns = [
    'output-dir' => '/./',
    'profile' => '/^[a-z0-9-]+$/',
    'slug' => '/^[A-Za-z0-9_-]+$/',
    'branch' => '/^[A-Za-z0-9_-]+$/',
    'release' => '/^[0-9]+\.[0-9]+\.[0-9]+$/',
    'version-plugin' => '/^[a-z]+_[a-z0-9_]+$/',
    'version' => '/^[0-9]+$/',
    'version-ref' => '/^[A-Za-z0-9_.\/-]+$/',
    'version-commit' => '/^[0-9a-f]{40}$/',
    'moodle-commit' => '/^[0-9a-f]{40}$/',
    'mchef-commit' => '/^[0-9a-f]{40}$/',
    'playground-tag' => '/^[A-Za-z0-9_.-]+$/',
    'playground-commit' => '/^[0-9a-f]{40}$/',
    'build-commit' => '/^[0-9a-f]{40}(-modified)?$/',
];
$longopts = [];
foreach (array_keys($patterns) as $name) {
    $longopts[] = "$name:";
}
$longopts[] = 'setup:';
$options = getopt('', $longopts);
foreach ($patterns as $name => $pattern) {
    if (!isset($options[$name]) || !is_string($options[$name])) {
        record_fail("needs --$name, once", 1);
    }
    if (!preg_match($pattern, $options[$name])) {
        record_fail("--$name is not valid: " . $options[$name], 1);
    }
}
// Each --setup is name=value from the setup of the profile, for example demoTool=<commit>. It can be given more than once.
$setuppairs = [];
if (isset($options['setup'])) {
    $setuppairs = (array)$options['setup'];
}
$setup = [];
foreach ($setuppairs as $pair) {
    if (!preg_match('/^([A-Za-z0-9]+)=([A-Za-z0-9_.\/:-]+)$/', $pair, $matches)) {
        record_fail("--setup is not name=value: $pair", 1);
    }
    $setup[$matches[1]] = $matches[2];
}

$outputdir = realpath($options['output-dir']);
if (!$outputdir) {
    record_fail($options['output-dir'] . ' does not exist', 1);
}
$versionpath = 'data/' . $options['slug'] . '/' . $options['branch'] . '/' . $options['release'] . '/' . $options['version'];
$versiondir = "$outputdir/$versionpath";
foreach (['db.sq3', 'files.zip'] as $file) {
    if (!is_file("$versiondir/$file")) {
        record_fail("$versiondir/$file does not exist", 1);
    }
}
if (file_exists("$versiondir/snapshot.json")) {
    record_fail("$versiondir/snapshot.json already exists", 1);
}
if (!extension_loaded('pdo_sqlite')) {
    record_fail('PHP does not have the pdo_sqlite extension', 1);
}

// Opening db.sq3 read only keeps it the same as its sha256 in snapshot.json.
$dbfile = "$versiondir/db.sq3";
$config = [];
$plugins = [];
try {
    $database = new PDO('sqlite:' . $dbfile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $rows = $database->query("SELECT name, value FROM mdl_config WHERE name IN ('version', 'release', 'siteidentifier')");
    foreach ($rows as $row) {
        $config[$row['name']] = $row['value'];
    }
    $rows = $database->query("SELECT plugin, value FROM mdl_config_plugins WHERE name = 'version' ORDER BY plugin");
    foreach ($rows as $row) {
        $plugins[$row['plugin']] = $row['value'];
    }
    $database = null;
} catch (PDOException $e) {
    record_fail("$dbfile could not be read, " . $e->getMessage());
}
foreach (['version', 'release', 'siteidentifier'] as $name) {
    if (!isset($config[$name])) {
        record_fail("$dbfile has no $name setting");
    }
}

// The moodle release and the plugin version in db.sq3 must match the version folder.
if (!str_starts_with($config['release'], $options['release'] . ' ')) {
    record_fail("$dbfile has moodle release " . $config['release'] . ', not --release ' . $options['release']);
}
$versionplugin = $options['version-plugin'];
if (!isset($plugins[$versionplugin])) {
    record_fail("$dbfile does not have $versionplugin installed");
}
if ($plugins[$versionplugin] !== $options['version']) {
    record_fail("$dbfile has $versionplugin " . $plugins[$versionplugin] . ', not --version ' . $options['version']);
}

// The PR preview Action reads index.json first, to find each snapshot.
$indexfile = "$outputdir/index.json";
$recordpath = "$versionpath/snapshot.json";
$index = ['schema' => 1, 'snapshots' => []];
if (file_exists($indexfile)) {
    $index = json_decode((string)file_get_contents($indexfile), true);
    if (!is_array($index) || !isset($index['schema'], $index['snapshots']) || $index['schema'] != 1) {
        record_fail("$indexfile is not a schema 1 index");
    }
    if (!is_array($index['snapshots']) || !array_is_list($index['snapshots'])) {
        record_fail("$indexfile has no snapshots list");
    }
}
foreach ($index['snapshots'] as $entry) {
    if (is_array($entry) && isset($entry['record']) && $entry['record'] == $recordpath) {
        record_fail("$indexfile already has $recordpath");
    }
}

// The PR preview Action checks each file against its sha256 before it uses the snapshot.
$files = [];
foreach (['db.sq3', 'files.zip', 'localcache.zip'] as $file) {
    if (!is_file("$versiondir/$file")) {
        continue;
    }
    $files[$file] = [
        'bytes' => filesize("$versiondir/$file"),
        'sha256' => hash_file('sha256', "$versiondir/$file"),
    ];
}
$record = [
    'schema' => 1,
    'slug' => $options['slug'],
    'profile' => [
        'name' => $options['profile'],
        'versionPlugin' => $versionplugin,
        'version' => $options['version'],
        'ref' => $options['version-ref'],
        'commit' => $options['version-commit'],
        'setup' => (object)$setup,
    ],
    'moodle' => [
        'branch' => $options['branch'],
        'version' => $config['version'],
        'release' => $config['release'],
        'commit' => $options['moodle-commit'],
    ],
    'plugins' => $plugins,
    'builtWith' => [
        'mchef' => $options['mchef-commit'],
        'playground' => [
            'tag' => $options['playground-tag'],
            'commit' => $options['playground-commit'],
        ],
        'buildCommit' => $options['build-commit'],
    ],
    'siteidentifier' => $config['siteidentifier'],
    'files' => $files,
];
// Write snapshot.json first, then index.json. The new index entry points at that snapshot.json.
record_write_json("$versiondir/snapshot.json", $record);
$index['snapshots'][] = [
    'slug' => $options['slug'],
    'branch' => $options['branch'],
    'release' => $options['release'],
    'version' => $options['version'],
    'playgroundTag' => $options['playground-tag'],
    'record' => $recordpath,
];
record_write_json($indexfile, $index);
fwrite(STDERR, "snapshot-record: wrote $versiondir/snapshot.json and added it to $indexfile\n");
exit(0);
