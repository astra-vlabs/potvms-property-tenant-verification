<?php

declare(strict_types=1);

/*
 * Visual QA tool (development only): render any page as any seeded user and screenshot it
 * with headless Chrome/Edge, so design work can be checked by looking at it.
 *
 *   php bin/snapshot.php --path=/ --as=guest --name=landing
 *   php bin/snapshot.php --path=/admin --as=admin@potvms.test --name=admin-dash --width=1440 --height=2200
 *   php bin/snapshot.php --path=/tenant --as=tendai@potvms.test --name=tenant-mobile --width=390 --height=2400
 *   php bin/snapshot.php --path=/admin --as=admin@potvms.test --name=admin-lower --height=4000 --offset=4000
 *   php bin/snapshot.php --path=/admin --as=admin@potvms.test --width=768 --qa
 *   php bin/snapshot.php --path=/admin --as=admin@potvms.test --print
 *   php bin/snapshot.php --path=/landlord --as=landlord@kopje.test --html-only
 *
 * Output: storage/snapshots/<name>.html and <name>.png (git-ignored); <name>.pdf with --print.
 *
 * Options: --width (default 1440), --height (default 1800; at most 8000, see below), --offset (px of
 * the page to skip, for a capture in slices), --wait (ms of virtual time before the capture, default
 * 2500 so illustrations have drawn in and charts have risen), --still (render with
 * prefers-reduced-motion: every drawing, chart and meter in its final state; use it for very tall
 * captures, where headless virtual time can freeze a reveal mid-way), --qa (layout checks instead of a
 * screenshot, below), --print (print the page to <name>.pdf with the print stylesheet), --port,
 * --html-only, --post (an urlencoded form body: the first request is that POST, e.g. a lookup result).
 *
 * Tall pages: headless Chrome renders a window taller than its GPU texture limit wrongly WITHOUT any
 * error (at 768x8600 the page lost its side gutters and its headings shrank). The tool therefore
 * refuses --height above 8000; capture a long page in slices with --offset (each slice is the page
 * shifted up by --offset inside a harness page, so every slice is a true render).
 *
 * Phone widths: headless Chrome will not make a window narrower than about 500px, so a plain
 * 390px window would lay the page out at ~490px and crop it. Below 600px the tool therefore loads
 * the page inside an <iframe> of exactly --width pixels in a harness page (<name>-frame.html) on a
 * 600px+ window, then crops the PNG to --width: media queries, container queries and
 * scrollWidth all see the true phone width.
 *
 * --qa loads the page at --width with bin/snapshot-qa.js added and prints what it finds, exiting 1 on a
 * failure: the page must not scroll sideways (scrollWidth <= the viewport width), and the keyboard
 * readout of every chart (its first and last data point focused) must sit inside that chart's figure.
 *
 * How it works: the page is rendered IN-PROCESS through the real kernel against the dev
 * database (like FeatureTestCase: a signed-in session is created directly — no password or
 * second factor; this is why it refuses to run with APP_ENV=production). Redirects are
 * followed. Asset URLs are rewritten to a temporary private server (bin/snapshot-router.php)
 * that serves only public/assets, the QA script and the snapshot itself — nothing is written
 * under public/. The browser then loads it at the requested viewport and saves a PNG.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;
use App\Core\Kernel;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\Session;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['path:', 'as:', 'name:', 'width:', 'height:', 'offset:', 'html-only', 'port:', 'wait:', 'still', 'qa', 'print', 'post:']);
$path = (string) ($options['path'] ?? '/');
// Git Bash (MSYS) turns "/admin" into "C:/Program Files/Git/admin": undo that, and accept "admin".
$path = (string) preg_replace('#^[A-Za-z]:/.*?/Git(?=/|$)#', '', str_replace('\\', '/', $path));
$path = '/' . ltrim($path, '/');
$as = (string) ($options['as'] ?? 'guest');
$name = preg_replace('/[^a-z0-9_-]+/i', '-', (string) ($options['name'] ?? trim(str_replace('/', '-', $path), '-') ?: 'home'));
$width = max(320, (int) ($options['width'] ?? 1440));
$height = max(400, (int) ($options['height'] ?? 1800));
$offset = max(0, (int) ($options['offset'] ?? 0));
$port = (int) ($options['port'] ?? random_int(18700, 18799));
$waitMs = max(0, (int) ($options['wait'] ?? 2500));
$qa = isset($options['qa']);
$print = isset($options['print']);
// Headless Chrome clamps windows to ~500px wide; anything narrower than this renders in an iframe.
$frameBelow = 600;
// Above this, headless Chrome silently renders a wrong page (see the header comment).
$maxHeight = 8000;

if ($height > $maxHeight) {
    fwrite(STDERR, "Refusing --height={$height}: above {$maxHeight}px headless Chrome renders the page wrongly without an error"
        . " (no side gutters, shrunken type). Capture it in slices instead, e.g. --height=4000 --offset=0, then --offset=4000.\n");
    exit(2);
}

$sessionId = bin2hex(random_bytes(16));
ArraySessionStore::seed($sessionId);
$container = Bootstrap::createContainer($basePath, new ArraySessionStore($sessionId));
if ($container->get(Config::class)->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to run in production.\n");
    exit(1);
}

// Sign in directly (development tool only).
if ($as !== 'guest') {
    $db = $container->get(Database::class);
    $user = $db->fetchOne('SELECT id, session_version FROM users WHERE identifier = ?', [strtolower($as)]);
    if ($user === null) {
        fwrite(STDERR, "No user with identifier {$as}.\n");
        exit(1);
    }
    $session = $container->get(Session::class);
    $session->start();
    $session->login((string) $user['id'], (int) $user['session_version']);
    $sessionId = $session->id();
}

// Render, following redirects.
$html = '';
$status = 0;
$current = $path;
for ($hop = 0; $hop < 6; $hop++) {
    $parts = parse_url($current);
    parse_str((string) ($parts['query'] ?? ''), $query);
    $container = Bootstrap::createContainer($basePath, new ArraySessionStore($sessionId));
    $serverVars = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'snapshot'];
    if ($hop === 0 && isset($options['post'])) {
        // --post="a=1&b=2": submit the form once (a lookup result is a POST response), with the session's CSRF token.
        parse_str((string) $options['post'], $body);
        $container->get(Session::class)->start();
        $body['_token'] = $container->get(Csrf::class)->token();
        $request = new Request('POST', (string) ($parts['path'] ?? '/'), $query, $body, $serverVars, [], []);
    } else {
        $request = new Request('GET', (string) ($parts['path'] ?? '/'), $query, [], $serverVars, [], []);
    }
    $response = (new Kernel($container))->handle($request);
    $sessionId = $container->get(Session::class)->id();
    $status = $response->status();
    $location = $response->header('Location');
    if ($status >= 300 && $status < 400 && $location !== null) {
        $current = (string) (parse_url($location, PHP_URL_PATH) ?? '/') . (($q = parse_url($location, PHP_URL_QUERY)) ? '?' . $q : '');
        continue;
    }
    $html = $response->body();
    break;
}

$appUrl = rtrim((string) $container->get(Config::class)->get('app.url', ''), '/');
$serverBase = 'http://127.0.0.1:' . $port;
if ($appUrl !== '') {
    $html = str_replace($appUrl . '/assets/', $serverBase . '/assets/', $html);
}
$html = str_replace(['href="/assets/', 'src="/assets/'], ['href="' . $serverBase . '/assets/', 'src="' . $serverBase . '/assets/'], $html);

$dir = $basePath . '/storage/snapshots';
if (!is_dir($dir)) {
    mkdir($dir, 0750, true);
}
$htmlFile = $dir . '/' . $name . '.html';
file_put_contents($htmlFile, $html);
printf("rendered %s as %s -> HTTP %d (%s)\n", $current, $as, $status, $htmlFile);
if (isset($options['html-only'])) {
    exit(0);
}
if ($qa) {
    // The QA copy of the page carries the check script (served by the private router, after the app's
    // own deferred scripts). The screenshot copy is left untouched.
    $qaHtml = str_replace('</body>', '<script src="' . $serverBase . '/_snap/_qa.js" defer></script></body>', $html);
    file_put_contents($dir . '/' . $name . '-qa.html', $qaHtml);
}

// Serve assets + the snapshot from a private server and screenshot it.
$browser = null;
$candidates = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    '/Applications/Chromium.app/Contents/MacOS/Chromium',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
];
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        $browser = $candidate;
        break;
    }
}
if ($browser === null) {
    fwrite(STDERR, "No Chrome/Edge found; HTML written only.\n");
    exit(0);
}

$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $basePath . '/bin/snapshot-router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']],
    $pipes,
    $basePath,
);
for ($i = 0; $i < 50; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($socket !== false) {
        fclose($socket);
        break;
    }
    usleep(100_000);
}

/**
 * Delete a directory tree (a finished browser profile); failures are ignored.
 */
$removeTree = static function (string $directory): void {
    try {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    } catch (UnexpectedValueException) {
        // A folder vanished or is still locked; the retry loop tries again.
    }
    @rmdir($directory);
};

/**
 * Run the browser once and return its standard output.
 *
 * @param list<string> $arguments
 */
$runBrowser = static function (array $arguments) use ($browser, $basePath, $removeTree): string {
    $profile = sys_get_temp_dir() . '/potvms-snapshot-' . bin2hex(random_bytes(4));
    $command = array_merge([
        $browser,
        '--headless=new',
        '--disable-gpu',
        '--hide-scrollbars',
        '--no-first-run',
        '--no-default-browser-check',
        '--force-device-scale-factor=1',
        '--user-data-dir=' . $profile,
    ], $arguments);
    $output = '';
    try {
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $bpipes, $basePath);
        if (is_resource($proc)) {
            fclose($bpipes[0]);
            $output = (string) stream_get_contents($bpipes[1]);
            stream_get_contents($bpipes[2]);
            proc_close($proc);
        }
    } finally {
        // Each run gets a throwaway profile (about 10MB); delete it, or a QA sweep fills the disk. Chrome's
        // helper processes can hold files for a moment after it exits, so retry briefly.
        for ($attempt = 0; $attempt < 10 && is_dir($profile); $attempt++) {
            $removeTree($profile);
            if (is_dir($profile)) {
                usleep(200_000);
            }
        }
    }

    return $output;
};

/*
 * A harness page holding the snapshot in an iframe of the true width (phone widths), or shifted up by
 * --offset (a slice of a long page). The iframe is as tall as the part of the page above the slice's
 * lower edge, so the page lays out exactly as it would in a window that tall. With $qa, the harness
 * also receives the QA report from the framed page and prints it into its own DOM.
 */
$harness = static function (string $page, string $file, bool $qaReport) use ($width, $height, $offset, $dir): string {
    $frameHeight = $height + $offset;
    $frame = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($page) . ' at ' . $width . 'px</title>'
        . '<style>html,body{margin:0;overflow:hidden;background:#808080}iframe{display:block;border:0;width:' . $width . 'px;height:'
        . $frameHeight . 'px;margin-top:-' . $offset . 'px}</style></head><body>'
        . '<iframe src="/_snap/' . rawurlencode($page) . '.html" title="snapshot"></iframe>'
        . ($qaReport
            ? '<pre id="snapshot-qa"></pre><script>window.addEventListener("message",function(e){'
                . 'if(e.data&&e.data.snapshotQa){document.getElementById("snapshot-qa").textContent=JSON.stringify(e.data.snapshotQa);}});</script>'
            : '')
        . '</body></html>';
    file_put_contents($dir . '/' . $file . '.html', $frame);

    return $file;
};

$framed = $width < $frameBelow || $offset > 0;
$windowWidth = max($width, $width < $frameBelow ? $frameBelow : 0);
// The framed page loads after its harness, so it gets an extra second of virtual time.
$budget = '--virtual-time-budget=' . ($waitMs + ($framed ? 1000 : 0));
$target = $serverBase . '/_snap/' . rawurlencode($framed ? $harness($name, $name . '-frame', false) : $name) . '.html';
// Headless Chrome does not advance CSS animations inside an iframe with virtual time, so framed
// (and --still) captures ask for reduced motion: every drawing, chart and meter renders final.
$motion = $framed || isset($options['still']) ? ['--force-prefers-reduced-motion'] : [];

$png = $dir . '/' . $name . '.png';
@unlink($png);
$runBrowser(array_merge($motion, [$budget, '--window-size=' . $windowWidth . ',' . $height, '--screenshot=' . $png, $target]));

$failures = 0;
if ($qa) {
    // The QA copy always runs framed, in an iframe of exactly --width: with --dump-dom, headless Chrome
    // loses ~18px of the window to chrome (a 768 window measured 750), while an iframe's width is its
    // viewport. (Screenshots are unaffected: --screenshot lays out at the true --width.) The report is a
    // JSON <pre> in the dumped DOM (the harness collects it from the frame with postMessage).
    $qaPage = $name . '-qa';
    $qaTarget = $harness($qaPage, $qaPage . '-frame', true);
    // Each readout check takes about half a second of virtual time (scroll, settle, focus, read): the budget
    // grows with the number of chart layers on the page (a first and a last point each).
    $layers = substr_count($html, ' chart-hits"') + substr_count($html, ' data-hits ');
    $dom = $runBrowser([
        '--force-prefers-reduced-motion',
        '--virtual-time-budget=' . ($waitMs + 4000 + 2 * 600 * $layers),
        '--window-size=' . $windowWidth . ',' . $height,
        '--dump-dom',
        $serverBase . '/_snap/' . rawurlencode($qaTarget) . '.html',
    ]);
    $report = null;
    if (preg_match('#<pre id="snapshot-qa"[^>]*>(.*?)</pre>#s', $dom, $match) === 1) {
        $report = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true);
    }
    if (!is_array($report)) {
        echo "qa: no report (the page did not finish loading within the virtual time budget)\n";
        $failures++;
    } else {
        $sideways = $report['scrollWidth'] <= $report['width'] ? 'no sideways scroll' : 'SCROLLS SIDEWAYS';
        printf("qa: viewport %dpx, page %dpx wide -> %s\n", $report['width'], $report['scrollWidth'], $sideways);
        printf(
            "qa: page %dpx tall, window %dpx (the width media queries see)\n",
            (int) ($report['pageHeight'] ?? 0),
            (int) ($report['innerWidth'] ?? 0),
        );
        printf("qa: %d chart readouts checked, %d outside their figure\n", $report['checked'], count($report['failures']));
        foreach ($report['failures'] as $failure) {
            echo '    - ' . $failure . "\n";
        }
        $failures += count($report['failures']) + ($report['scrollWidth'] <= $report['width'] ? 0 : 1);
    }
}

$pdf = null;
if ($print) {
    $pdf = $dir . '/' . $name . '.pdf';
    @unlink($pdf);
    $runBrowser([$budget, '--no-pdf-header-footer', '--print-to-pdf=' . $pdf, $serverBase . '/_snap/' . rawurlencode($name) . '.html']);
}

$status = proc_get_status($server);
if ($status['running']) {
    PHP_OS_FAMILY === 'Windows' ? exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL') : proc_terminate($server);
}
proc_close($server);

// Phone-width captures are cropped back to the requested width.
if ($width < $frameBelow && is_file($png) && function_exists('imagecreatefrompng')) {
    $shot = imagecreatefrompng($png);
    if ($shot !== false) {
        $crop = imagecreatetruecolor($width, min($height, imagesy($shot)));
        imagecopy($crop, $shot, 0, 0, 0, 0, $width, min($height, imagesy($shot)));
        imagepng($crop, $png);
    }
}

echo is_file($png) ? "screenshot {$png} ({$width}x{$height}" . ($offset > 0 ? ", from {$offset}px" : '') . ")\n"
    : "screenshot FAILED (see storage/snapshots/server.log)\n";
if ($pdf !== null) {
    echo is_file($pdf) ? "print {$pdf}\n" : "print FAILED\n";
}
exit($failures > 0 ? 1 : 0);
