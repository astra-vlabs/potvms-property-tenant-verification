<?php

declare(strict_types=1);

/*
 * Static checks (POTVMS.md §11.1):
 *   - `php -l` on every PHP file in app/, config/, database/, bin/, public/, tests/
 *   - every PHP file outside app/Views declares strict_types
 *   - no SQL built by string interpolation of variables in repositories (heuristic for TC08)
 *
 *   php bin/lint.php     exit 0 = clean
 */

$basePath = dirname(__DIR__);
$dirs = ['app', 'config', 'database', 'bin', 'public', 'tests'];
$errors = [];
$count = 0;

foreach ($dirs as $dir) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        $relative = substr($path, strlen(str_replace('\\', '/', $basePath)) + 1);
        $count++;

        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
        if ($code !== 0) {
            $errors[] = $relative . ': ' . implode(' ', $output);
            continue;
        }

        $source = (string) file_get_contents($path);
        if (!str_starts_with($relative, 'app/Views/') && !str_contains($source, 'declare(strict_types=1);')) {
            $errors[] = $relative . ': missing declare(strict_types=1)';
        }

        if (str_starts_with($relative, 'app/Repositories/')) {
            // Flag "... WHERE x = $var" / '{$var}' inside SQL strings. Identifiers built from
            // code constants must use Database::insert/updateById or a whitelisted map.
            if (
                preg_match('/(SELECT|UPDATE|DELETE|INSERT|WHERE|AND|OR)\b[^;\n]*"[^"\n]*\$[a-z_]/i', $source)
                || preg_match('/=\s*\'\s*\.\s*\$(?!where|this->|clauses|placeholders|columns|order)/i', $source)
            ) {
                $errors[] = $relative . ': possible SQL string interpolation (use bound parameters)';
            }
        }
    }
}

foreach ($errors as $error) {
    echo "ERROR {$error}\n";
}
printf("%d file(s) checked, %d problem(s).\n", $count, count($errors));
exit($errors === [] ? 0 : 1);
