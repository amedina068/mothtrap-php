<?php

declare(strict_types=1);

// Makes sure that the version in the code is the expected version, and that
// CHANGELOG.md has a section for it.
//
//   php scripts/check-version.php          checks the version of the code
//   php scripts/check-version.php 0.2.0    checks the version for a release

const VERSION_FILE = 'src/Version.php';
const VERSION_PATTERN = "/SDK_VERSION = '([^']+)'/";

$root = dirname(__DIR__);
$source = file_get_contents($root . '/' . VERSION_FILE);
if ($source === false || preg_match(VERSION_PATTERN, $source, $match) !== 1) {
    fwrite(STDERR, VERSION_FILE . " has no version.\n");
    exit(1);
}
$version = $match[1];
$expected = $argv[1] ?? $version;
$failed = false;

if ($version !== $expected) {
    fwrite(STDERR, VERSION_FILE . " has version {$version}. Expected {$expected}.\n");
    $failed = true;
}

$changelog = file_get_contents($root . '/CHANGELOG.md');
if ($changelog === false || ! str_contains($changelog, "## [{$expected}]")) {
    fwrite(STDERR, "CHANGELOG.md has no section \"## [{$expected}]\".\n");
    $failed = true;
}

if ($failed) {
    exit(1);
}
echo "The package has the version {$expected}.\n";
