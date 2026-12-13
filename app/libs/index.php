<?php
function _readLatestVersion()
{
    $files = [];
    $handle = opendir(__DIR__);
    while (($file = readdir($handle)) !== false) {
        if ($file === '.' || $file === '..' || !preg_match('/adminer-(\d+\.\d+\.\d+)(.*)\.php$/', $file, $matches)) {
            continue;
        }
        $version = $matches[1];
        if(!isset($files[$version])) {
            $files[$version] = [$file];
        } else {
            $files[$version][] = $file;
        }
    }
    closedir($handle);
    if (empty($files)) {
        return null;
    }
    uksort($files, 'version_compare');
    $latestVersion = end($files);
    sort($latestVersion);
    return __DIR__ . '/' . $latestVersion[0];
}

if($file = _readLatestVersion()) {
    require $file;
} else {
    echo "Adminer file not found.";
}