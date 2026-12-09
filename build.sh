#!/usr/bin/env bash
set -euo pipefail
PLUGIN_SLUG='hyros-woo'
VERSION=$(grep 'Version:' hyros-woo.php | grep -oE '[0-9]+\.[0-9]+\.[0-9]+')
echo "Building ${PLUGIN_SLUG} v${VERSION}..."
rm -rf dist/
mkdir -p "dist/${PLUGIN_SLUG}"
cp -r admin includes hyros-woo.php uninstall.php readme.txt "dist/${PLUGIN_SLUG}/"
# Use zip if available, else fall back to PowerShell (Windows)
if command -v zip &>/dev/null; then
    cd dist/ && zip -r "${PLUGIN_SLUG}-${VERSION}.zip" "${PLUGIN_SLUG}/"
else
    # Not Compress-Archive: Windows PowerShell 5.1 writes "\" as the path
    # separator, and WordPress on Linux then unpacks a broken plugin folder
    # ("Plugin file does not exist" on activation). Write the entries with "/".
    PLUGIN_SLUG="$PLUGIN_SLUG" VERSION="$VERSION" powershell.exe -NoProfile -Command '
        $ErrorActionPreference = "Stop"
        Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
        $root = (Resolve-Path "dist").Path
        $zip  = [System.IO.Compression.ZipFile]::Open((Join-Path $root "${env:PLUGIN_SLUG}-${env:VERSION}.zip"), "Create")
        try {
            Get-ChildItem -Recurse -File (Join-Path $root $env:PLUGIN_SLUG) | ForEach-Object {
                $entry = $_.FullName.Substring($root.Length + 1).Replace("\", "/")
                [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $entry)
            }
        } finally {
            $zip.Dispose()
        }
    '
fi
echo "Built: dist/${PLUGIN_SLUG}-${VERSION}.zip"
