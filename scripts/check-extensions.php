<?php
declare(strict_types=1);

require __DIR__ . '/../api/lib/extensions.php';

$missing = missing_extensions(get_loaded_extensions());

if ($missing !== []) {
    foreach ($missing as $ext) {
        fwrite(STDOUT, $ext . PHP_EOL);
    }
    exit(1);
}

fwrite(STDERR, "OK: all required PHP extensions are loaded." . PHP_EOL);
exit(0);
