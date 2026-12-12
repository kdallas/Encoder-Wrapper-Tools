#!/usr/bin/env bash

# Build the Phar, package the Windows x64 executable, and bundle the
# deployment files into batch-encoder-win-x64.zip.

set -euo pipefail

# Resolve the project root so the script works from any working directory.
cd "$(dirname "$0")"

php build.php
phpacker build --src=./build/batch-encoder.php

# phpacker clears build/windows-x64/ on every build, so the copy must run
# afterwards or it would be wiped.
cp -f .env-example.yaml build/windows-x64/

# Build the archive outside build/windows-x64/ first so it cannot include
# itself, then move it into place. Each file is stored at the archive root
# under its own name, so the zip has no windows-x64/ parent folder.
# PHP's ZipArchive is used rather than Compress-Archive because the latter
# silently skips files whose hidden attribute is set, which is the case
# for dotfiles on this share.
zip_name="batch-encoder-win-x64.zip"
tmp_zip="build/batch-encoder-win-x64.tmp.zip"
rm -f "build/windows-x64/$zip_name" "$tmp_zip"
php -r '
    $dir = $argv[1];
    $out = $argv[2];
    $zip = new ZipArchive();
    if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Cannot create {$out}\n");
        exit(1);
    }
    foreach (scandir($dir) as $name) {
        if ($name === "." || $name === "..") {
            continue;
        }
        $path = "{$dir}/{$name}";
        if (!is_file($path)) {
            continue;
        }
        if (!$zip->addFile($path, $name)) {
            fwrite(STDERR, "Failed to add {$name}\n");
            exit(1);
        }
    }
    $zip->close();
' build/windows-x64 "$tmp_zip"
mv -f "$tmp_zip" "build/windows-x64/$zip_name"

# The bundle is only an input to phpacker; remove it so build/ holds only
# the packaged artifacts.
rm -f build/batch-encoder.php

echo "Packaged: build/windows-x64/$zip_name"
