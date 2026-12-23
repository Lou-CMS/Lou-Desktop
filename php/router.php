<?php

declare(strict_types=1);

/*
 * Router of a site window's local server:
 *   php -S 127.0.0.1:<port> -t <working copy>/var/desktop-docroot router.php
 * with LOU_DESKTOP_SITE (working copy), LOU_DESKTOP_CORE (Lou core), LOU_DESKTOP_KEY (per-launch key),
 * LOU_DESKTOP_VIEW_KEY, LOU_DESKTOP_MCP_KEY (assistants, see Mcp\Stdio) and LOU_DESKTOP_PORT in the environment. Every request comes here, static files included, so Gate sees all of them.
 */

use Lou\Admin\AdminApp;
use Lou\Admin\Endpoint;
use Lou\Admin\NativeSession;
use Lou\App;
use Lou\Build\ErrorPages;
use Lou\Db\Database;
use Lou\Http\Request;
use LouDesktop\Gate;
use LouDesktop\Mcp\SiteCall;
use LouDesktop\StaticFiles;

if (PHP_SAPI !== 'cli-server') {
    exit(1);
}
require __DIR__ . '/autoload.php';
header_remove('X-Powered-By');

$root = (string) getenv('LOU_DESKTOP_SITE');
$gate = new Gate((string) getenv('LOU_DESKTOP_KEY'), (int) getenv('LOU_DESKTOP_PORT'), (string) getenv('LOU_DESKTOP_VIEW_KEY'));
$path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];

if ($path === Gate::MCP_PATH) {
    // an assistant's tool call, passed on by `lou-desktop mcp`: its own key in a header, never from a browser
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$gate->mcpAllowed((string) ($_SERVER['HTTP_HOST'] ?? ''), (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
        (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', Gate::MCP_HEADER))] ?? ''), (string) getenv('LOU_DESKTOP_MCP_KEY'))) {
        http_response_code(403);
        echo 'Forbidden';
        return true;
    }
    \Lou\Problems\ErrorHandler::install($root, 'mcp');
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    try {
        $app = new App($root);
        echo json_encode(SiteCall::run($app, (string) file_get_contents('php://input'), $app->siteUrl(Request::fromGlobals())), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        Endpoint::after($app, $root);
    } catch (\Throwable $e) {
        (new \Lou\Problems\ProblemLog($root))->exception('mcp', $e);
        echo json_encode(['ok' => false, 'error' => 'Lou Desktop hit an error; the details are on the Site health page.']);
    }
    return true;
}

if ($path === '/_lou-desktop/publish.css' || $path === '/_lou-desktop/publish.js') {
    // the Publish pages' stylesheet and script: the app's own files, the same for every site
    header('Content-Type: ' . (str_ends_with($path, '.js') ? 'text/javascript' : 'text/css') . '; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile(__DIR__ . '/plugins/publish/' . basename($path));
    return true;
}

$deny = $gate->check((string) ($_SERVER['HTTP_HOST'] ?? ''), $path, $_GET, $_COOKIE);
if ($deny !== null) {
    http_response_code($deny['status']);
    foreach ($deny['headers'] ?? [] as $k => $v) {
        header("$k: $v");
    }
    echo $deny['body'] ?? '';
    return true;
}

\Lou\Problems\ErrorHandler::install($root, 'admin');
$app = new App($root);
$admin = $app->adminPath();

if ($path === $admin && $gate->viewOnly($_COOKIE)) {
    // a browser opened with "Open the site in your browser" sees the site, never the admin
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "The admin opens only in Lou Desktop's own window.\n";
    return true;
}

if ($path === $admin) {
    try {
        // the working copy is in Lou's desktop profile: the admin signs in as its desktop account by itself, and Gate
        // above has already checked this launch's key
        $session = new NativeSession($app->varDir . '/sessions', false);
        (new AdminApp($app, new Database($app->databaseFile()), $session))->handle(Request::fromGlobals())->send();
        Endpoint::after($app, $root);
    } catch (\Throwable $e) {
        (new \Lou\Problems\ProblemLog($root))->exception('admin', $e);
        ErrorPages::response($app, 500)->send();
    }
    return true;
}

// the form, MCP and OAuth endpoints are for servers: a static site has none of them
$endpoint = $app->endpoint();
if (str_starts_with($path, $endpoint . '/') && str_ends_with(strtolower(rtrim($path, '/')), '.php')) {
    ErrorPages::response($app, 404)->send();
    return true;
}

// the local build, as a static host would serve it
$file = (new StaticFiles($app->outputDir()))->resolve($path);
if ($file === null) {
    ErrorPages::response($app, 404)->send();
    return true;
}
header('Content-Type: ' . StaticFiles::type($file));
header('Content-Length: ' . filesize($file));
header('Cache-Control: no-cache');
readfile($file);
return true;
