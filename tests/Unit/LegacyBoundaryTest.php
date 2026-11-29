<?php

/** Only app/Services/Legacy may open the legacy connection (the one door, with its time limit). */
it('keeps every legacy DB access inside app/Services/Legacy', function () {
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));

    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if (! str_ends_with($path, '.php') || str_contains($path, '/app/Services/Legacy/')) {
            continue;
        }

        $code = (string) file_get_contents($path);
        if (preg_match("/connection\\(\\s*['\"]legacy|crm\\.legacy\\.connection|crm\\.legacy\\.write_connection/", $code)) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
