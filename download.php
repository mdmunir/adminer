<?php
$version = $argv[1] ?? null;
if ($version === null) {
    echo "Usage: php download.php <version>\n";
    exit(1);
}

if(!preg_match('/^(adminer-)?(\d+\.\d+\.\d+)(.*)$/', $version, $matches)) {
    echo "Invalid version format. Please use x.y.z format.\n";
    exit(1);
}
// https://github.com/vrana/adminer/releases/download/v6.3.2/adminer-6.3.2-en.php

$versionNumber = $matches[2];
$filename = "adminer-{$versionNumber}{$matches[3]}";
if(!preg_match('/\.php$/', $filename)) {
    $filename .= '.php';
}
$downloadUrl = "https://github.com/vrana/adminer/releases/download/v{$versionNumber}/{$filename}";

// download the file kemudian simpan ke direktori app/libs
$savePath = __DIR__ . '/app/libs/' . $filename;
if (file_exists($savePath)) {
    echo "File already exists: {$savePath}\n";
    exit(0);
}
$content = file_get_contents($downloadUrl);
if ($content === false) {
    echo "Failed to download file from {$downloadUrl}\n";
    exit(1);
}
file_put_contents($savePath, $content);
echo "Downloaded and saved to {$savePath}\n";