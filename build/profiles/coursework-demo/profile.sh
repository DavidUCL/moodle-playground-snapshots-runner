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
# Settings of the coursework demo snapshot. build-snapshot.sh reads this file before the build.
#
# Copyright and licence: 2026 onwards University College London, GNU GPL v3 or later.

# The version folder is data/<SNAPSHOT_SLUG>/<MOODLE_BRANCH>/<moodle release>/<version of VERSION_PLUGIN>.
SNAPSHOT_SLUG='coursework-demo'
MOODLE_BRANCH='MOODLE_405_STABLE'
VERSION_PLUGIN='mod_coursework'
VERSION_PLUGIN_PATH='mod/coursework'

DEMO_TOOL_REPO='https://github.com/ucl-isd/moodle-tool_courseworkdemo.git'
DEMO_TOOL_COMMIT='b5ffe1f91a5cd699858c19f14e69a3459d3723a9'

# The coursework demo tool repo is internal. Git on this machine must be able to read it.
check_profile() {
    if ! git ls-remote --quiet "$DEMO_TOOL_REPO" HEAD > /dev/null; then
        die "$DEMO_TOOL_REPO cannot be read by git on this machine" 1
    fi
}
