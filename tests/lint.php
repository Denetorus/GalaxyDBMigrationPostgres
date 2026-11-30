<?php
declare(strict_types=1);

$status = 0;
foreach (['src', 'tests', 'examples'] as $folder) {

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $folder));
    foreach ($iterator as $file) {

        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-l', $file->getPathname()], [1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            $status = 1;
        }

    }

}
exit($status);
