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
# Builds the demo course of the coursework demo snapshot. build-snapshot.sh runs this file after mchef builds the site.
# It uses container, moodle_path and work_dir from build-snapshot.sh.
#
# Copyright and licence: 2026 onwards University College London, GNU GPL v3 or later.

# The coursework demo tool stays out of the recipe. mchef clones every recipe plugin again inside the docker image,
# with no GitHub sign in and only by branch or tag. The tool repo is internal, and the snapshot needs it at one commit.
# Clone it here at DEMO_TOOL_COMMIT, copy it into the container and install it.
step "installing the coursework demo tool at $DEMO_TOOL_COMMIT"
git clone --quiet "$DEMO_TOOL_REPO" "$work_dir/courseworkdemo"
docker exec "$container" mkdir "$moodle_path/admin/tool/courseworkdemo"
git -C "$work_dir/courseworkdemo" archive "$DEMO_TOOL_COMMIT" \
    | docker exec -i "$container" tar -x -C "$moodle_path/admin/tool/courseworkdemo"
docker exec "$container" php "$moodle_path/admin/cli/upgrade.php" --non-interactive

# The coursework demo tool only creates demo users with a fixed password when allowfixedpassword is on.
step "building the demo courseworks"
docker exec "$container" php "$moodle_path/admin/cli/cfg.php" \
    --component=tool_courseworkdemo \
    --name=allowfixedpassword \
    --set=1
# Run the coursework demo tool to build the demo course, with its markers, students and courseworks.
docker exec "$container" php "$moodle_path/admin/tool/courseworkdemo/cli/build.php"
setup_options+=(--setup="demoTool=$DEMO_TOOL_COMMIT")

# Uninstall the coursework demo tool after it builds the demo course. The playground does not have its code.
# A snapshot with the tool installed shows it as missing from disk in every PR preview.
# The demo course, users and courseworks stay.
step "uninstalling the coursework demo tool"
docker exec "$container" php "$moodle_path/admin/cli/uninstall_plugins.php" --plugins=tool_courseworkdemo --run
docker exec "$container" rm -rf "$moodle_path/admin/tool/courseworkdemo"
