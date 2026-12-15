#!/usr/bin/env bash
# Updates MyQuery to the latest version of the GitHub main branch.
# Overwrites the repo files; connections.data.php, auth_config.php, restapi_tokens.php
# and restapi.log are not in the repo, so they are never touched.
#
# Usage: ./update.sh   (from any directory)

# Everything lives inside main() and runs on the last line: bash reads the script
# in chunks and this file is overwritten during the update.

main() {
    set -euo pipefail

    local repo_url="https://github.com/AlbinSoft/myquery/archive/refs/heads/main.tar.gz"
    local app_dir
    app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

    if [ ! -f "$app_dir/api.php" ]; then
        echo "Error: api.php not found in $app_dir. This does not look like a MyQuery installation." >&2
        exit 1
    fi

    local tmp_dir
    tmp_dir="$(mktemp -d)"
    trap 'rm -rf "$tmp_dir"' EXIT

    echo "Downloading the latest version..."
    curl -fsSL "$repo_url" | tar -xz -C "$tmp_dir"

    # The tarball contains a single root folder (myquery-main)
    local src_dir
    src_dir="$(find "$tmp_dir" -mindepth 1 -maxdepth 1 -type d | head -n 1)"
    if [ -z "$src_dir" ] || [ ! -f "$src_dir/api.php" ]; then
        echo "Error: the download does not contain a valid MyQuery version." >&2
        exit 1
    fi

    echo "Copying files into $app_dir..."
    cp -a "$src_dir/." "$app_dir/"
    chmod +x "$app_dir/update.sh"

    echo "MyQuery updated successfully."
    exit 0
}

main "$@"
