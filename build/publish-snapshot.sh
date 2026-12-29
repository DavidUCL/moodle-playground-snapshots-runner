#!/usr/bin/env bash
# This file is part of Moodle - http://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
#
# Stages a built snapshot for its commit to the snapshots repo. This is the only way to publish a snapshot.
#
# build/publish-snapshot.sh <version-folder>
#
# - <version-folder> is data/<slug>/<branch>/<release>/<version> in a checkout of the snapshots repo.
# - The script runs check-snapshot.php --publishing, then stages index.json, snapshot.json and the files snapshot.json lists.
# - It stops if anything else is staged. The person publishing reviews the staged files, then commits and pushes.
# - It exits 0 when the snapshot is staged, 1 on bad arguments, and 2 when a check fails or the staged files differ.
#
# Copyright and licence: 2026 onwards University College London, GNU GPL v3 or later.

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP="${PHP:-php}"
# Xdebug prints the value of every function argument in a warning.
export XDEBUG_MODE=off

# Print the message to stderr and stop with the exit code, 2 by default.
die() {
    echo "publish-snapshot: $1" >&2
    exit "${2:-2}"
}

if [[ $# -ne 1 ]]; then
    die 'needs one argument, <version-folder>' 1
fi
if [[ ! -d "$1" ]]; then
    die "$1 does not exist" 1
fi
version_dir="$(cd "$1" && pwd)"
repo_dir="$(cd "$version_dir/../../../../.." && pwd)"
version_path="${version_dir#"$repo_dir"/}"
if [[ "$(git -C "$version_dir" rev-parse --show-toplevel 2> /dev/null || true)" != "$repo_dir" ]]; then
    die "$version_dir is not data/<slug>/<branch>/<release>/<version> at the top of a git checkout" 1
fi
# Stop if anything is staged already. The commit must have this snapshot only.
if [[ -n "$(git -C "$repo_dir" diff --cached --name-only)" ]]; then
    die "$repo_dir has staged changes already. Commit or unstage them first" 1
fi

"$PHP" "$SCRIPT_DIR/check-snapshot.php" "$version_dir" --publishing

# Stop if index.json changes anything except the new entry of this snapshot at the end.
committed_index="$(git -C "$repo_dir" show HEAD:index.json 2> /dev/null || echo '{"schema": 1, "snapshots": []}')"
if ! "$PHP" -r '
    $committed = json_decode($argv[1], true);
    $current = json_decode((string)file_get_contents($argv[2]), true);
    $added = array_pop($current["snapshots"]);
    if ($current == $committed && $added["record"] == $argv[3]) {
        exit(0);
    }
    exit(1);
' "$committed_index" "$repo_dir/index.json" "$version_path/snapshot.json"; then
    die "$repo_dir/index.json has changes besides the new entry of $version_path. See git diff index.json"
fi

# Stage index.json, snapshot.json and each file snapshot.json lists, by name.
listed="$("$PHP" -r '
    $record = json_decode((string)file_get_contents($argv[1]), true);
    echo implode("\n", array_keys($record["files"]));
' "$version_dir/snapshot.json")"
files=(index.json "$version_path/snapshot.json")
while read -r name; do
    files+=("$version_path/$name")
done <<< "$listed"
git -C "$repo_dir" add -- "${files[@]}"

# Stop if the staged files are not exactly those files.
staged="$(git -C "$repo_dir" diff --cached --name-only | sort)"
expected="$(printf '%s\n' "${files[@]}" | sort)"
if [[ -z "$staged" ]]; then
    die "$version_dir is already committed. There is nothing new to stage"
fi
if [[ "$staged" != "$expected" ]]; then
    git -C "$repo_dir" reset --quiet -- "${files[@]}"
    die "$repo_dir has staged $(echo "$staged" | tr '\n' ' ')instead of $(echo "$expected" | tr '\n' ' ')"
fi
echo "publish-snapshot: staged $version_path. Review the staged files, then commit and push them to main"
