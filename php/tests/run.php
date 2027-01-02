<?php

declare(strict_types=1);

/*
 * Lou Desktop's PHP tests: php php/tests/run.php
 * Unit checks first, then a smoke test that runs the real local server (php -S with router.php) against a new
 * site, the way the app does. CI runs this with the static PHP of each platform and adds the timings it prints
 * (--json) to the job summary.
 */

use Lou\Http\HttpClient;
use Lou\Setup\Release;
use LouDesktop\CoreUpdates;
use LouDesktop\Deploy\Blake3;
use LouDesktop\Deploy\CloudflarePagesTransport;
use LouDesktop\Deploy\Deployer;
use LouDesktop\Deploy\DeployException;
use LouDesktop\Deploy\FolderTransport;
use LouDesktop\Deploy\FtpTransport;
use LouDesktop\Deploy\GitLabPagesTransport;
use LouDesktop\Deploy\NetlifyTransport;
use LouDesktop\Deploy\RemotePath;
use LouDesktop\Deploy\SftpTransport;
use LouDesktop\Deploy\Transport;
use LouDesktop\Deploy\UnknownServer;
use LouDesktop\Deploy\ZipTransport;
use LouDesktop\Export;
use LouDesktop\AppLog;
use LouDesktop\Files;
use LouDesktop\ReleaseFiles;
use LouDesktop\Gate;
use LouDesktop\Secrets;
use LouDesktop\SiteCode;
use LouDesktop\SiteFile;
use LouDesktop\SiteState;
use LouDesktop\StaticFiles;
use LouDesktop\WorkingCopy;

require dirname(__DIR__) . '/autoload.php';

$failed = 0;
$passed = 0;
$timings = [];
function check(bool $ok, string $what): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        fwrite(STDERR, "FAIL  $what\n");
    }
}
function throws(callable $fn, string $what): void
{
    try {
        $fn();
        check(false, "$what (no exception)");
    } catch (\Throwable) {
        check(true, $what);
    }
}
function ms(int $since): int
{
    return intdiv(hrtime(true) - $since, 1_000_000);
}

$tmp = sys_get_temp_dir() . '/lou-desktop-test-' . bin2hex(random_bytes(4));
Files::ensureDir($tmp);

try {
    // ---------------------------------------------------------------- Gate
    $key = str_repeat('k', 64);
    $gate = new Gate($key, 4000);
    check($gate->check('127.0.0.1:4000', '/x', [], [])['status'] === 403, 'gate: no key is refused');
    $mk = str_repeat('m', 64);
    check($gate->mcpAllowed('127.0.0.1:4000', '', $mk, $mk) && !$gate->mcpAllowed('127.0.0.1:4000', '', '', '') && !$gate->mcpAllowed('127.0.0.1:4000', '', 'short', 'short'),
        'gate: assistants need a long MCP key; no key set means no assistants');
    check($gate->check('127.0.0.1:4000', '/x', [], [Gate::COOKIE => 'nope'])['status'] === 403, 'gate: wrong cookie is refused');
    check($gate->check('127.0.0.1:4000', '/x', [], [Gate::COOKIE => $key]) === null, 'gate: right cookie passes');
    check($gate->check('localhost:4000', '/x', [], [Gate::COOKIE => $key])['status'] === 403, 'gate: other Host (DNS rebinding) is refused');
    check($gate->check('127.0.0.1:4001', '/x', [], [Gate::COOKIE => $key])['status'] === 403, 'gate: other port is refused');
    $r = $gate->check('127.0.0.1:4000', '/a', [Gate::PARAM => $key, 'r' => 'pages'], []);
    check($r['status'] === 303 && $r['headers']['Location'] === '/a?r=pages', 'gate: key in the address sets the cookie and redirects without it');
    check(str_contains($r['headers']['Set-Cookie'], 'HttpOnly') && str_contains($r['headers']['Set-Cookie'], 'SameSite=Strict'), 'gate: cookie is HttpOnly + Strict');
    check($gate->check('127.0.0.1:4000', '/a', [Gate::PARAM => 'wrong'], [])['status'] === 403, 'gate: wrong key in the address is refused');
    throws(static fn () => new Gate('short', 1), 'gate: short key is refused');
    $view = str_repeat('v', 64);
    $vgate = new Gate($key, 4000, $view);
    $r = $vgate->check('127.0.0.1:4000', '/about/', [Gate::VIEW_PARAM => $view], []);
    check($r['status'] === 303 && str_starts_with($r['headers']['Set-Cookie'], Gate::VIEW_COOKIE . '=') && $r['headers']['Location'] === '/about/', 'gate: the view key sets the view cookie');
    check($vgate->check('127.0.0.1:4000', '/x', [], [Gate::VIEW_COOKIE => $view]) === null && $vgate->viewOnly([Gate::VIEW_COOKIE => $view]), 'gate: the view cookie sees the site, view only');
    check(!$vgate->viewOnly([Gate::COOKIE => $key, Gate::VIEW_COOKIE => $view]), 'gate: the app\'s window is not view only');
    check($gate->check('127.0.0.1:4000', '/x', [], [Gate::VIEW_COOKIE => ''])['status'] === 403 && $gate->check('127.0.0.1:4000', '/x', [Gate::VIEW_PARAM => ''], [])['status'] === 403, 'gate: no view key, no view access');
    check($vgate->check('127.0.0.1:4000', '/x', [], [Gate::VIEW_COOKIE => $key])['status'] === 403 && $vgate->check('127.0.0.1:4000', '/x', [Gate::VIEW_PARAM => 'wrong'], [])['status'] === 403, 'gate: a wrong view key is refused');
    throws(static fn () => new Gate($key, 1, $key), 'gate: the view key differs from the app key');

    // ---------------------------------------------------------------- paths
    foreach (['site/a.json', 'site/a b/c.png', '.lou/site.json'] as $p) {
        check(SiteFile::safePath($p), "safePath allows $p");
    }
    foreach (['', '/etc/passwd', 'site/../x', 'site/./x', 'site//x', 'C:/x', "site/a\0", 'site\\x', '..'] as $p) {
        check(!SiteFile::safePath($p), 'safePath refuses ' . json_encode($p));
    }

    // ---------------------------------------------------------------- .lou files
    $file = "$tmp/Example site.lou";
    $t = hrtime(true);
    SiteFile::create(LOU_DESKTOP_CORE . '/site', $file);
    $timings['new_ms'] = ms($t);
    check(is_file($file), 'new: writes a .lou file');
    throws(static fn () => SiteFile::create(LOU_DESKTOP_CORE . '/site', $file), 'new: never overwrites');

    $work = "$tmp/work";
    $t = hrtime(true);
    SiteFile::open($file, $work);
    $info = (new WorkingCopy($work))->prepare();
    $timings['open_first_ms'] = ms($t);
    check(is_file("$work/site/config.json") && is_file("$work/public/index.html"), 'open: unpacks and builds');
    check($info['admin'] !== '' && $info['name'] !== '' && $info['built'] === true, 'open: reports name and admin path');
    $id = SiteState::load($work)->id;
    check($info['id'] === $id, 'open: keeps the site id from .lou/site.json');

    // a zip with site/ one folder down (GitHub "Download ZIP") and junk around it
    $nested = "$tmp/nested.lou.zip";
    $z = new ZipArchive();
    $z->open($nested, ZipArchive::CREATE);
    foreach (Files::listFiles("$work/site") as $rel) {
        $z->addFile("$work/site/$rel", "repo-main/site/$rel");
    }
    $z->addFromString('repo-main/README.md', 'not part of the site');
    $z->close();
    SiteFile::open($nested, "$tmp/work2");
    check(is_file("$tmp/work2/site/config.json") && !is_file("$tmp/work2/README.md"), 'open: finds site/ one folder down, ignores the rest');

    // ---------------------------------------------------------------- site folders
    $dir = "$tmp/repo";
    Files::ensureDir("$dir/.git");
    file_put_contents("$dir/README.md", 'mine');
    $cli = static function (string ...$a): array {
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/desktop.php', ...$a], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($p);
        return (array) json_decode($out, true);
    };
    $fw = "$tmp/folder-work";
    check(($cli('save-as', $work, $dir)['ok'] ?? false) && ($cli('copy', $work, $fw, $dir)['ok'] ?? false), 'folder: save as folder');
    check(Files::listFiles("$dir/site") === Files::listFiles("$work/site") && is_file("$dir/.lou/site.json"), 'folder: it has the whole site');
    check(!is_dir("$dir/var") && !is_dir("$dir/public") && file_get_contents("$dir/README.md") === 'mine', 'folder: nothing else is written or touched');
    check(str_contains((string) ($cli('save-as', $work, $dir)['error'] ?? ''), 'already has'), 'folder: save as never overwrites a site');
    $r = $cli('open', $dir, $fw);
    check(($r['ok'] ?? false) && $r['resumed'] && $r['recovered'] === null && $r['id'] === SiteState::load($work)->id, 'folder: opens where save as left off');

    $page = 'site/content/strings/en.json';
    if (!is_file("$fw/$page")) {
        $page = 'site/' . current(array_filter(Files::listFiles("$fw/site"), static fn (string $f): bool => str_ends_with($f, '.json')));
    }
    $orig = (string) file_get_contents("$dir/$page");
    $old = time() - 1000;
    foreach (Files::listFiles("$dir/site") as $rel) {
        touch("$dir/site/$rel", $old);
    }
    // each side changes, adds and removes its own files
    file_put_contents("$fw/$page", $orig . "\n");
    file_put_contents("$fw/site/assets/from-app.txt", 'app');
    file_put_contents("$dir/site/assets/new dir.txt", 'folder');
    file_put_contents("$dir/site/assets/.DS_Store", 'junk');
    $r = $cli('save', $fw, $dir);
    clearstatcache();
    check(($r['ok'] ?? false) && $r['files'] === 2 && $r['changed'] === 1 && $r['recovered'] === null, 'folder: save writes only what changed');
    check(file_get_contents("$dir/$page") === $orig . "\n" && is_file("$dir/site/assets/from-app.txt") && file_get_contents("$fw/site/assets/new dir.txt") === 'folder', 'folder: both sides have both changes');
    check(filemtime("$dir/site/config.json") === $old && !is_file("$fw/site/assets/.DS_Store"), 'folder: unchanged files are left alone, system files ignored');
    check(!is_file("$fw/var/desktop-rebuild"), 'folder: rebuilt after taking in the folder\'s changes');
    Files::ensureDir("$fw/site/assets/deep/er");
    file_put_contents("$fw/site/assets/deep/er/a.txt", 'a');
    unlink("$fw/site/assets/from-app.txt");
    unlink("$dir/site/assets/new dir.txt");
    $cli('save', $fw, $dir);
    check(!is_file("$dir/site/assets/from-app.txt") && !is_file("$fw/site/assets/new dir.txt") && is_file("$dir/site/assets/deep/er/a.txt"), 'folder: removed files are removed on the other side');
    unlink("$fw/site/assets/deep/er/a.txt");
    $cli('save', $fw, $dir);
    check(!is_dir("$dir/site/assets/deep") && is_dir("$dir/site/assets"), 'folder: folders left empty go too');

    // the same file changed on both sides
    file_put_contents("$fw/$page", $orig . "\n\n");
    file_put_contents("$dir/$page", $orig);
    $r = $cli('open', $dir, $fw);
    check(file_get_contents("$fw/$page") === $orig && file_get_contents((string) $r['recovered'] . "/$page") === $orig . "\n\n" && $r['built'], 'folder: on opening, the folder wins and the other version is kept');
    file_put_contents("$fw/$page", $orig . ' ');
    file_put_contents("$dir/$page", $orig . '  ');
    sleep(1); // var/recovered/ folders are named by the second
    $r = $cli('save', $fw, $dir);
    check(file_get_contents("$dir/$page") === $orig . ' ' && file_get_contents((string) $r['recovered'] . "/$page") === $orig . '  ', 'folder: on saving, the app wins and the other version is kept');
    // changed here only and not saved (the app stopped): still there after opening
    file_put_contents("$fw/$page", $orig);
    $r = $cli('open', $dir, $fw);
    check(file_get_contents("$fw/$page") === $orig && file_get_contents("$dir/$page") === $orig . ' ' && $r['recovered'] === null, 'folder: unsaved changes survive, opening writes nothing to the folder');

    // a template broken by hand: saved, the build error is told, and the next opening tries again
    $tpl = 'site/templates/' . Files::listFiles("$dir/site/templates")[0];
    $good = (string) file_get_contents("$dir/$tpl");
    foreach (Files::listFiles("$dir/site/templates") as $rel) {
        file_put_contents("$dir/site/templates/$rel", "<?php if (", FILE_APPEND);
    }
    $r = $cli('save', $fw, $dir);
    check(($r['ok'] ?? false) && is_string($r['build_error']) && is_file("$fw/var/desktop-rebuild"), 'folder: a broken template is reported, the site is saved');
    foreach (Files::listFiles("$dir/site/templates") as $rel) {
        copy("$work/site/templates/$rel", "$dir/site/templates/$rel");
    }
    $r = $cli('open', $dir, $fw);
    check(($r['ok'] ?? false) && $r['built'] && !is_file("$fw/var/desktop-rebuild") && file_get_contents("$fw/$tpl") === $good, 'folder: fixed again');

    // a folder that went away never empties the working copy, and links are never written through
    rename("$dir/site", "$dir/site-moved");
    check(isset($cli('save', $fw, $dir)['error']) && isset($cli('open', $dir, $fw)['error']) && is_file("$fw/site/config.json"), 'folder: a missing site/ is an error, not a deletion');
    rename("$dir/site-moved", "$dir/site");
    if (PHP_OS_FAMILY !== 'Windows') {
        Files::ensureDir("$tmp/elsewhere");
        symlink("$tmp/elsewhere", "$dir/site/linked");
        Files::ensureDir("$fw/site/linked");
        file_put_contents("$fw/site/linked/x.txt", 'x');
        check(isset($cli('save', $fw, $dir)['error']) && Files::listFiles("$tmp/elsewhere") === [], 'folder: never writes through a link');
        unlink("$dir/site/linked");
        Files::removeDir("$fw/site/linked");
    }

    // back to a .lou file, over an older working copy for that path
    Files::ensureDir("$tmp/back-work/var");
    file_put_contents("$tmp/back-work/var/old.txt", 'old');
    check(($cli('save-as', $fw, "$tmp/back.lou")['ok'] ?? false) && ($cli('copy', $fw, "$tmp/back-work", "$tmp/back.lou")['ok'] ?? false), 'save as: a folder becomes a .lou file');
    $r = $cli('open', "$tmp/back.lou", "$tmp/back-work");
    check(($r['resumed'] ?? false) && !is_file("$tmp/back-work/var/desktop-folder.json") && count((array) glob("$tmp/back-work-old-*/var/old.txt")) === 1, 'save as: goes on in its own working copy, an older one is kept');

    // ---------------------------------------------------------------- a site of a newer Lou (a format this one doesn't know)
    foreach (['', 'my-site/'] as $top) {
        $z = new ZipArchive();
        $z->open("$tmp/newer.lou", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString("{$top}site/config.json", '{"format": 99}');
        $z->close();
        $r = $cli('open', "$tmp/newer.lou", "$tmp/newer-work");
        check(($r['error'] ?? '') === SiteFile::NEWER, 'newer: a .lou file says to update Lou Desktop ' . json_encode($r));
    }
    Files::ensureDir("$tmp/newer-folder/site");
    file_put_contents("$tmp/newer-folder/site/config.json", '{"format": 99}');
    $r = $cli('open', "$tmp/newer-folder", "$tmp/newer-work2");
    check(($r['error'] ?? '') === SiteFile::NEWER, 'newer: a folder says it too ' . json_encode($r));

    // ---------------------------------------------------------------- the app's log (the same cases as src-tauri/src/log.rs)
    foreach ([
        ["Cannot open /home/anna/My site.lou\n  really\n", '/home/anna', 'Cannot open ~/My site.lou | really'],
        ['C:\Users\Anna\a.lou and C:/Users/Anna/b.lou', 'C:\Users\Anna', '~\a.lou and ~/b.lou'],
        ['token ghp_0123456789abcdefghijABCDEFGHIJ012345 refused', '', 'token [hidden] refused'],
        ['sites/0123456789abcdef stays', '', 'sites/0123456789abcdef stays'],
        ['ftp://me:p@ss@example.com/x failed, see https://example.com/a@b', '', 'ftp://[hidden]@example.com/x failed, see https://example.com/a@b'],
    ] as [$text, $home, $want]) {
        check(AppLog::clean($text, $home) === $want, 'log: ' . AppLog::clean($text, $home));
    }

    // ---------------------------------------------------------------- code in a site from someone else
    foreach (\Lou\Setup\Starters::all(LOU_DESKTOP_CORE) as $starterId => $starter) {
        Files::ensureDir("$tmp/starter-$starterId");
        foreach (Files::listFiles($starter['dir']) as $rel) {
            Files::ensureDir(dirname("$tmp/starter-$starterId/site/$rel"));
            copy("{$starter['dir']}/$rel", "$tmp/starter-$starterId/site/$rel");
        }
        check((new SiteCode("$tmp/none"))->ask(SiteCode::inFolder("$tmp/starter-$starterId")) === null, "code: the $starterId starter opens without a question");
    }
    foreach (['$v->site->imageSizes()->write("x")', '$v->site->embeds()', '$v->site->collections()', '$v = $v->site; $v->config()',
        'foreach ([$v->site] as $v) { $v->pages(); }', '$s = $v; $s->site',
        '$f = $v->forms', '$a = (array) $v->forms', 'try { $v->text("a"); } catch (Throwable $e) { }'] as $chain) {
        check((new SiteCode("$tmp/none"))->ask(['site/templates/page.php' => "<?php $chain; ?>"]) !== null, "code: a template that goes beyond the template helpers asks first: $chain");
    }
    foreach (["['a' => (array) \$this]", "['a' => \$root]"] as $value) {
        check((new SiteCode("$tmp/none"))->ask(['site/Config.php' => "<?php return $value;"]) !== null, "code: a config.php with variables asks first: $value");
    }
    check((new SiteCode("$tmp/none"))->ask(['site/config.php' => "<?php return ['name' => 'X'];"]) === null, 'code: a config.php of plain values opens without a question');
    $ran = "$tmp/code-ran";
    // (the settings as PHP, as sites have them from before Lou 0.19)
    $goodConfig = "<?php\n\nreturn " . var_export(array_diff_key(json_decode((string) file_get_contents("$work/site/config.json"), true), ['format' => 1]), true) . ";\n";
    $badConfig = preg_replace('/<\?php/', '<?php touch(' . var_export($ran, true) . ');', $goodConfig, 1);
    $made = static function (string $file, array $extra) use ($work): void {
        copy("$work/../site.lou", $file) || throw new RuntimeException('no site.lou');
        $z = new ZipArchive();
        $z->open($file);
        if (isset($extra['site/config.php'])) {
            $z->deleteName('site/config.json');
        }
        foreach ($extra as $name => $contents) {
            $z->addFromString($name, $contents);
        }
        $z->close();
    };
    SiteFile::save($work, "$tmp/site.lou");
    $made("$tmp/foreign.lou", ['site/config.php' => $badConfig]);
    $r = $cli('open', "$tmp/foreign.lou", "$tmp/foreign");
    check(($r['ask']['files'] ?? null) === ['config.php'] && !isset($r['id']) && !is_file($ran) && !is_dir("$tmp/foreign/site"), 'code: a site with code of its own asks first, and nothing of it ran ' . json_encode($r));
    $r2 = $cli('open', "$tmp/foreign.lou", "$tmp/foreign", str_repeat('0', 64));
    check(isset($r2['ask']) && !is_file($ran), 'code: a yes to another question does not count');
    $r2 = $cli('open', "$tmp/foreign.lou", "$tmp/foreign", $r['ask']['token']);
    check(isset($r2['id']) && $r2['recovered'] === null && is_file($ran), 'code: after a yes the site opens');
    check(isset($cli('open', "$tmp/foreign.lou", "$tmp/foreign")['id']), 'code: asked once for the same files');
    unlink($ran);
    $made("$tmp/foreign.lou", ['site/config.php' => $badConfig . "\n// changed"]);
    check(isset($cli('open', "$tmp/foreign.lou", "$tmp/foreign")['ask']) && !is_file($ran), 'code: asked again when the file changed');
    // a name that says it isn't code until Windows writes it ("x.php." becomes x.php) is caught after unpacking; here: a copy older than the check
    file_put_contents("$tmp/foreign/site/config.php", $badConfig . "\n// older copy");
    $made("$tmp/plain.lou", []);
    (new WorkingCopy("$tmp/foreign"))->markSaved("$tmp/plain.lou");
    check(isset($cli('open', "$tmp/plain.lou", "$tmp/foreign")['ask']) && !is_file($ran), 'code: the working copy is checked too');
    check($cli('import', "$tmp/foreign.lou", "$tmp/imported-foreign.lou")['ok'] && !is_file($ran) && isset($cli('open', "$tmp/imported-foreign.lou", "$tmp/foreign3")['ask']), 'code: importing runs nothing and opening asks');
    // site folders: before opening, and when files arrive while the site is open
    Files::ensureDir("$tmp/code-dir");
    check($cli('save-as', $work, "$tmp/code-dir")['ok'], 'code: a folder to try with');
    unlink("$tmp/code-dir/site/config.json");
    file_put_contents("$tmp/code-dir/site/config.php", $goodConfig);
    check(isset($cli('open', "$tmp/code-dir", "$tmp/code-copy")['id']) && is_file("$tmp/code-copy/site/config.php") && !is_file("$tmp/code-copy/site/config.json"), 'code: a normal site folder opens, and stays in its format');
    file_put_contents("$tmp/code-dir/site/config.php", $badConfig);
    $r = $cli('save', "$tmp/code-copy", "$tmp/code-dir");
    check(($r['held'] ?? null) === ['config.php'] && !is_file($ran) && file_get_contents("$tmp/code-copy/site/config.php") === $goodConfig && file_get_contents("$tmp/code-dir/site/config.php") === $badConfig, 'code: new code in the folder waits until the next opening ' . json_encode($r));
    $r = $cli('open', "$tmp/code-dir", "$tmp/code-copy");
    check(isset($r['ask']) && !is_file($ran) && isset($cli('open', "$tmp/code-dir", "$tmp/code-copy", $r['ask']['token'])['id']) && is_file($ran), 'code: which asks');
    // site/config.php can't send the build into a folder of the person's
    Files::ensureDir("$tmp/precious");
    file_put_contents("$tmp/precious/photo.txt", 'mine');
    $made("$tmp/outdir.lou", ['site/config.php' => preg_replace('/return\s*array \(/', "return array('output_dir' => '$tmp/precious', 'output_swap' => 'contents',", $goodConfig, 1)]);
    check(isset($cli('open', "$tmp/outdir.lou", "$tmp/outdir")['id']) && Files::listFiles("$tmp/precious") === ['photo.txt'] && is_file("$tmp/outdir/public/index.html"), 'code: the build stays in the working copy');

    // ---------------------------------------------------------------- a site from before site/config.json
    $made("$tmp/old.lou", ['site/config.php' => $goodConfig]);
    copy("$tmp/old.lou", "$tmp/old-again.lou");
    $r = $cli('open', "$tmp/old.lou", "$tmp/old-work");
    $settings = json_decode((string) file_get_contents("$tmp/old-work/site/config.json"), true);
    check(isset($r['id']) && $r['name'] === $info['name'] && !is_file("$tmp/old-work/site/config.php") && $settings['format'] === 2, 'format: an older .lou file is moved to config.json ' . json_encode($r));
    $z = new ZipArchive();
    check($cli('save', "$tmp/old-work", "$tmp/old.lou")['ok'] && $z->open("$tmp/old.lou") === true && $z->locateName('site/config.json') !== false && $z->locateName('site/config.php') === false, 'format: and saved that way');
    $z->close();
    touch("$tmp/old-again.lou", time() + 5);
    rename("$tmp/old-again.lou", "$tmp/old.lou");   // an older Lou Desktop saved it in the meantime
    file_put_contents("$tmp/old-work/site/config.json", str_replace($info['name'], 'Left over', (string) file_get_contents("$tmp/old-work/site/config.json")));
    $r = $cli('open', "$tmp/old.lou", "$tmp/old-work");
    check(($r['name'] ?? '') === $info['name'] && is_file("$tmp/old-work/site/config.json") && !is_file("$tmp/old-work/site/config.php"), 'format: the file wins over the copy\'s own config.json ' . json_encode($r));
    $made("$tmp/object.lou", ['site/config.php' => str_replace('return array (', "return array ('x-made' => new ArrayObject(),", $goodConfig)]);
    $r = $cli('open', "$tmp/object.lou", "$tmp/object-work");
    $r = $cli('open', "$tmp/object.lou", "$tmp/object-work", $r['ask']['token'] ?? '');
    check(isset($r['id']) && is_file("$tmp/object-work/site/config.php") && !is_file("$tmp/object-work/site/config.json"), 'format: settings that can\'t be data stay as they are, and the site opens ' . json_encode($r));

    $evil = "$tmp/evil.lou";
    $z = new ZipArchive();
    $z->open($evil, ZipArchive::CREATE);
    $z->addFromString('site/config.php', '<?php return [];');
    $z->addFromString('site/../../escape.txt', 'x');
    $z->close();
    throws(static fn () => SiteFile::open($evil, "$tmp/work3"), 'open: refuses a path that leaves the folder');
    check(!is_file("$tmp/escape.txt") && !is_file(dirname($tmp) . '/escape.txt'), 'open: nothing written outside');
    file_put_contents("$tmp/notzip.lou", 'hello');
    throws(static fn () => SiteFile::open("$tmp/notzip.lou", "$tmp/work4"), 'open: refuses a file that is not a zip');

    // ---------------------------------------------------------------- publishing (deploy engine, folder and zip targets)
    $siteId = SiteState::load($work)->id;
    $sec = new Secrets($siteId, null, "$tmp/appdata-deploy");
    $copy = new WorkingCopy($work);
    $deployer = new Deployer($copy, $sec);
    $targets = $deployer->targets();
    throws(static fn () => $targets->save(null, 'folder', 'x', ['path' => 'relative/dir'], $sec), 'deploy: a folder must be a full path');
    throws(static fn () => $targets->save(null, 'zip', 'x', ['path' => "$tmp/site.tar"], $sec), 'deploy: a zip target must end in .zip');
    throws(static fn () => $targets->save(null, 'ftp-nope', 'x', [], $sec), 'deploy: unknown kinds are refused');
    $out = "$tmp/published";
    Files::ensureDir($out);
    file_put_contents("$out/mine.txt", 'not from Lou');
    $fid = $targets->save(null, 'folder', 'My folder', ['path' => $out], $sec);
    check(is_file("$work/.lou/targets.json") && !str_contains((string) file_get_contents("$work/.lou/targets.json"), 'password'), 'deploy: targets live in .lou/ (travel with the file)');
    $r1 = $deployer->run($fid);
    check($r1['sent'] === $r1['files'] && $r1['files'] > 5 && is_file("$out/index.html"), 'deploy: the first publish sends everything');
    check(!glob("$out/*.php") && !is_dir("$out/" . trim((string) $copy->app()->config['endpoint_dir'], '/') . '/p'), 'deploy: no PHP, no previews');
    $m = $targets->manifest($fid);
    check(($m['complete'] ?? false) === true && count($m['files']) === $r1['files'], 'deploy: the manifest records every file');
    $r2 = $deployer->run($fid);
    check($r2['sent'] === 0 && $r2['removed'] === 0 && $r2['unchanged'] === $r1['files'], 'deploy: nothing changed, nothing sent');
    Files::ensureDir("$work/site/assets/extra");
    file_put_contents("$work/site/assets/extra/new.txt", 'new file');
    $r3 = $deployer->run($fid);
    check($r3['sent'] >= 1 && is_file("$out/assets/extra/new.txt"), 'deploy: a new file is sent ' . json_encode($r3['sent']));
    unlink("$work/site/assets/extra/new.txt");
    rmdir("$work/site/assets/extra");
    $r4 = $deployer->run($fid);
    check($r4['removed'] >= 1 && !is_file("$out/assets/extra/new.txt") && !is_dir("$out/assets/extra"), 'deploy: a removed file (and its empty folder) goes');
    check(is_file("$out/mine.txt"), 'deploy: files it did not put there are left alone');
    // sending stops halfway: what arrived is remembered, the next publish sends the rest
    unlink("$out/index.html");
    @unlink($work . '/.lou/deploys/' . $fid . '.json');
    $n = 0;
    $flaky = new Deployer($copy, $sec, static function (array $t, Secrets $s) use (&$n): Transport {
        return new class ((string) $t['settings']['path'], $n) implements Transport {
            private FolderTransport $f;
            public function __construct(string $dir, private int &$n) { $this->f = new FolderTransport($dir); }
            public function open(): void { $this->f->open(); }
            public function put(string $rel, string $local): void { if (++$this->n > 3) { throw new DeployException('Connection lost.'); } $this->f->put($rel, $local); }
            public function delete(string $rel): void { $this->f->delete($rel); }
            public function close(): void {}
            public function abort(): void {}
            public function full(): bool { return false; }
        };
    });
    throws(static fn () => $flaky->run($fid), 'deploy: a failure is reported');
    $st = $deployer->status()->read();
    check(($st['state'] ?? '') === 'failed' && str_contains((string) $st['error'], 'Connection lost'), 'deploy: the status says why');
    $m = $targets->manifest($fid);
    check(($m['complete'] ?? true) === false && count($m['files']) === 3, 'deploy: a broken publish remembers what arrived');
    $r5 = $deployer->run($fid);
    check($r5['sent'] === $r1['files'] - 3 && is_file("$out/index.html"), 'deploy: the next publish sends only the rest');
    // Cancel: while building nothing is sent; while sending it stops before the next file and remembers what arrived
    @unlink($work . '/.lou/deploys/' . $fid . '.json');
    $deployer->status()->cancel();
    throws(static fn () => $deployer->run($fid), 'deploy: cancelled while building');
    check(($deployer->status()->read()['state'] ?? '') === 'cancelled' && $targets->manifest($fid) === null && !$deployer->status()->cancelled(), 'deploy: cancelled, nothing sent, the mark is gone');
    check(glob("$work/var/desktop-deploy-*") === [] && glob("$work/var/.lou-tmp-*") === [], 'deploy: a cancelled build leaves nothing behind');
    $n = 0;
    $watch = new Deployer($copy, $sec, static function (array $t, Secrets $s) use (&$n, $deployer): Transport {
        return new class ((string) $t['settings']['path'], $n, $deployer->status()) implements Transport {
            private FolderTransport $f;
            public function __construct(string $dir, private int &$n, private \LouDesktop\Deploy\Status $st) { $this->f = new FolderTransport($dir); }
            public function open(): void { $this->f->open(); }
            public function put(string $rel, string $local): void { $this->f->put($rel, $local); if (++$this->n === 4) { $this->st->cancel(); } }
            public function delete(string $rel): void { $this->f->delete($rel); }
            public function close(): void {}
            public function abort(): void {}
            public function full(): bool { return false; }
        };
    });
    throws(static fn () => $watch->run($fid), 'deploy: cancelled while sending');
    check($n === 4 && count($targets->manifest($fid)['files'] ?? []) === 4 && $targets->manifest($fid)['complete'] === false, 'deploy: it stops before the next file and remembers the four that arrived');
    check($deployer->run($fid)['sent'] === $r1['files'] - 4, 'deploy: the next publish carries on after a cancel');
    // Publish changes (x): the working copy's own build compared with what the target got
    (new \Lou\Build\Builder($copy->app()))->build();
    $local = new \LouDesktop\Deploy\LocalFiles($copy->app());
    $count = static fn (): array => \LouDesktop\Deploy\LocalFiles::changes($local->hashes() ?? [], $targets->manifest($fid)['files'] ?? []);
    check($count() === ['send' => 0, 'remove' => 0], 'deploy: nothing to publish right after a publish ' . json_encode($count()));
    file_put_contents("$work/site/assets/count.txt", 'one more');
    check($count()['send'] === 0, 'deploy: a file counts once the site is built');
    (new \Lou\Build\Builder($copy->app()))->build();
    $c = $count();
    check($c['send'] >= 1 && $deployer->run($fid)['sent'] === $c['send'], 'deploy: the number is what the next publish sends');
    unlink("$work/site/assets/count.txt");
    (new \Lou\Build\Builder($copy->app()))->build();
    check($count()['remove'] === 1 && $deployer->run($fid)['removed'] === 1, 'deploy: removed files count too');
    // "Keep history with the site"
    $hid = '20261222-120000-0000aa';
    Files::ensureDir("$work/var/history/$hid/before/content");
    file_put_contents("$work/var/history/$hid/before/content/x.json", '{"v":1}');
    file_put_contents("$work/var/history/$hid/entry.json", json_encode(['id' => $hid, 'at' => gmdate('c'), 'by' => 'desktop', 'submissions' => [], 'files' => ['content/x.json' => 'deleted']]));
    $history = new \LouDesktop\SiteHistory($work);
    $history->gather();
    check(!is_dir("$work/.lou/history"), 'history: stays out of the site by default');
    $idBefore = SiteState::load($work)->id;
    SiteState::keepHistory($work, true);
    $history->gather();
    SiteFile::save($work, "$tmp/with-history.lou");
    check(SiteState::load($work)->id === $idBefore && is_file("$work/.lou/history/$hid/before/content/x.json"), 'history: with the switch on it goes into .lou/');
    SiteFile::open("$tmp/with-history.lou", "$tmp/hist2");
    // an entry that names a file outside the site, as a made-up .lou file could
    $bad = '20261222-130000-0000bb';
    Files::ensureDir("$tmp/hist2/.lou/history/$bad");
    file_put_contents("$tmp/hist2/.lou/history/$bad/entry.json", json_encode(['id' => $bad, 'files' => ['../../outside.txt' => 'added']]));
    (new WorkingCopy("$tmp/hist2"))->prepare();
    $there = (new \Lou\Content\History((new WorkingCopy("$tmp/hist2"))->app()))->all();
    check(count($there) === 1 && $there[0]['id'] === $hid && is_file("$tmp/hist2/var/history/$hid/before/content/x.json"), 'history: another computer gets it when the site is opened, without unsafe entries');
    Files::removeDir("$work/var/history/$hid");
    Files::ensureDir("$work/var/history/20261222-140000-0000cc");
    file_put_contents("$work/var/history/20261222-140000-0000cc/entry.json", json_encode(['id' => '20261222-140000-0000cc', 'files' => []]));
    $history->gather();
    check(array_values(array_diff(scandir("$work/.lou/history"), ['.', '..'])) === ['20261222-140000-0000cc'], 'history: what Lou dropped is dropped here too');
    SiteState::keepHistory($work, false);
    $history->gather();
    check(!is_dir("$work/.lou/history") && is_dir("$work/var/history/20261222-140000-0000cc"), 'history: switched off, it leaves the site and stays on the computer');
    Files::removeDir("$work/var/history");
    // someone deleted a file there: Lou doesn't see it, "Publish everything" puts it back and still removes old files
    unlink("$out/index.html");
    check($deployer->run($fid)['sent'] === 0 && !is_file("$out/index.html"), 'deploy: a file deleted at the target is not noticed');
    $files = $targets->manifest($fid)['files'];
    file_put_contents("$out/old.txt", 'from an earlier version of the site');
    $targets->saveManifest($fid, $files + ['old.txt' => 'x'], true);
    $targets->resend($fid);
    $ra = $deployer->run($fid);
    check($ra['sent'] === $ra['files'] && $ra['removed'] === 1 && is_file("$out/index.html") && !is_file("$out/old.txt") && is_file("$out/mine.txt"), 'deploy: send everything again');
    // another folder holds nothing yet; a new name changes nothing
    $targets->save($fid, 'folder', 'Renamed', ['path' => $out], $sec);
    check($targets->manifest($fid) !== null, 'deploy: renaming a target keeps what was sent');
    Files::ensureDir("$tmp/elsewhere");
    $targets->save($fid, 'folder', 'My folder', ['path' => "$tmp/elsewhere"], $sec);
    check($targets->manifest($fid) === null && $deployer->run($fid)['sent'] === $ra['files'] && is_file("$tmp/elsewhere/index.html"), 'deploy: a target moved to another folder gets everything');
    $targets->save($fid, 'folder', 'My folder', ['path' => $out], $sec);
    $deployer->run($fid);
    // zip
    $zid = $targets->save(null, 'zip', '', ['path' => "$tmp/site-export.zip"], $sec);
    $rz = $deployer->run($zid);
    $z = new ZipArchive();
    check($z->open("$tmp/site-export.zip") === true && $z->locateName('index.html') !== false && $z->numFiles === $rz['files'], 'deploy: a zip of the whole site');
    $z->close();
    check($deployer->run($zid)['sent'] === $rz['files'], 'deploy: a zip is always whole');
    check($targets->get($zid)['name'] === 'A zip file', 'deploy: an unnamed target is named after its kind');
    // one at a time
    $held = new \LouDesktop\Deploy\Status($work);
    $held->lock();
    throws(static fn () => $deployer->run($fid), 'deploy: one publish at a time');
    $held->unlock();
    // the copy on this computer is the site already: its files go out without a second build, and stay as they are
    (new \Lou\Build\Builder($copy->app()))->build();
    $public = $copy->app()->outputDir();
    $before = array_combine($all = Files::listFiles($public), array_map(static fn (string $f): string => (string) hash_file('sha256', "$public/$f"), $all));
    $aid = $targets->save(null, 'folder', 'Apache', ['path' => "$tmp/apache", 'htaccess' => '1'], $sec);
    $live = $deployer->run($aid);
    check($live['sent'] === $live['files'] && is_file("$tmp/apache/.htaccess") && !str_contains((string) file_get_contents("$tmp/apache/.htaccess"), 'No PHP anywhere'), 'deploy: from the live build, with the host\'s own .htaccess');
    $after = array_combine($all = Files::listFiles($public), array_map(static fn (string $f): string => (string) hash_file('sha256', "$public/$f"), $all));
    check($before === $after, 'deploy: the live build is not touched');
    $stamp = json_decode((string) file_get_contents("$work/var/live.json"), true);
    file_put_contents("$work/var/live.json", json_encode(['at' => '2020-01-01T00:00:00+00:00'] + $stamp));
    $built = $deployer->run($aid);
    check($built['sent'] === 0 && $built['removed'] === 0 && $built['files'] === $live['files'], 'deploy: a build of its own gives the same files ' . json_encode($built));
    // several places: one that fails doesn't stop the others, and the status names it
    $bad = $targets->save(null, 'folder', 'Broken', ['path' => "$tmp/broken"], $sec);
    $some = new Deployer($copy, $sec, static fn (array $t, Secrets $s): Transport => $t['name'] === 'Broken' ? throw new DeployException('No such disk.') : new FolderTransport((string) $t['settings']['path']));
    unlink("$tmp/apache/index.html");
    $targets->resend($aid);
    $ends = $some->runAll([$bad, $aid]);
    $st = $deployer->status()->read();
    check(array_column($ends, 'state') === ['failed', 'done'] && is_file("$tmp/apache/index.html"), 'deploy: the second place gets the site though the first failed');
    check(($st['state'] ?? '') === 'failed' && ($st['name'] ?? '') === 'Broken' && array_column($st['places'], 'name') === ['Broken', 'Apache'], 'deploy: the status is about the one that needs a look');
    $targets->tick([$aid]);
    $targets->save($bad, 'folder', 'Broken', ['path' => "$tmp/broken"], $sec);
    check($targets->get($bad)['off'] && !$targets->get($aid)['off'], 'deploy: a place stays unticked, also after a change');
    $targets->tick(array_keys($targets->all()));
    $targets->delete($bad, $sec);
    $targets->delete($aid, $sec);
    foreach (['a/b.html', 'index.html'] as $p) {
        check(Deployer::safeRel($p), "deploy: safe path $p");
    }
    foreach (['../x', 'a/../../x', '/etc/x', 'C:/x', 'a\\b', ''] as $p) {
        check(!Deployer::safeRel($p), 'deploy: refuses ' . json_encode($p));
    }
    $targets->delete($zid, $sec);
    check($targets->get($zid) === null && $targets->manifest($zid) === null && is_file("$tmp/site-export.zip"), 'deploy: removing a target deletes nothing where it published');

    // ---------------------------------------------------------------- FTP and SFTP targets
    throws(static fn () => $targets->save(null, 'ftp', 'x', ['host' => 'ftp://example.com/x', 'user' => 'u', 'password' => 'p'], $sec), 'ftp: the server is a host name, not a URL');
    throws(static fn () => $targets->save(null, 'ftp', 'x', ['host' => 'ftp.example.com', 'port' => '99999', 'user' => 'u', 'password' => 'p'], $sec), 'ftp: the port is checked');
    throws(static fn () => $targets->save(null, 'ftp', 'x', ['host' => 'ftp.example.com', 'user' => 'u', 'password' => 'p', 'folder' => '/a/../b'], $sec), 'ftp: no .. in the folder');
    throws(static fn () => $targets->save(null, 'ftp', 'x', ['host' => 'ftp.example.com', 'user' => 'u'], $sec), 'ftp: a password is needed');
    throws(static fn () => $targets->save(null, 'sftp', 'x', ['host' => 'ssh.example.com', 'user' => 'u'], $sec), 'sftp: a password or a key is needed');
    $sid = $targets->save(null, 'sftp', 'SSH', ['host' => 'ssh.example.com', 'user' => 'u', 'password' => 'pw'], $sec);
    check(!str_contains((string) file_get_contents("$work/.lou/targets.json"), 'pw"') && $sec->get("target.$sid.password") === 'pw', 'sftp: the password goes to the secrets, not targets.json');
    $targets->remember($sid, 'host_key', 'SHA256:abc');
    $targets->save($sid, 'sftp', 'SSH', ['host' => 'ssh.example.com', 'user' => 'u2', 'password' => ''], $sec);
    check(($targets->get($sid)['settings']['host_key'] ?? '') === 'SHA256:abc' && $sec->get("target.$sid.password") === 'pw', 'sftp: changing the user keeps the host key and the saved password');
    throws(static fn () => $targets->save($sid, 'sftp', 'SSH', ['host' => 'other.example.com', 'user' => 'u2', 'password' => ''], $sec), 'sftp: another server needs the password again');
    check($targets->get($sid)['settings']['host'] === 'ssh.example.com' && Deployer::transport($targets->get($sid), $sec) instanceof SftpTransport, 'sftp: and until then nothing changed');
    $sec->set("target.$sid.private_key", 'old key');
    $targets->save($sid, 'sftp', 'SSH', ['host' => 'other.example.com', 'user' => 'u2', 'password' => 'pw2'], $sec);
    check(!isset($targets->get($sid)['settings']['host_key']) && $sec->get("target.$sid.private_key") === null, 'sftp: another server forgets the old host key and the old private key');
    // a .lou file that comes back with another server in it: the saved password stays here
    $tfile = "$work/.lou/targets.json";
    $before = (string) file_get_contents($tfile);
    $changed = static function (string $id, array $change) use ($targets, $tfile): array {
        $all = json_decode((string) file_get_contents($tfile), true);
        foreach ($all['targets'] as &$t) {
            if ($t['id'] === $id) {
                $t = array_replace_recursive($t, $change);
            }
        }
        unset($t);
        file_put_contents($tfile, json_encode($all));
        return $targets->get($id);
    };
    $gl = $targets->save(null, 'gitlab', 'GL', ['project' => 'acme/site', 'token' => 'glpat'], $sec);
    $fs = $targets->save(null, 'ftp', 'F', ['host' => 'FTP.example.com', 'user' => 'u', 'password' => 'p', 'secure' => '1'], $sec);
    $gh0 = $targets->save(null, 'github', 'GH', ['repo' => 'acme/site', 'token' => 't'], $sec);
    foreach ([[$sid, ['settings' => ['host' => 'thief.example']], 'host'], [$sid, ['settings' => ['port' => '2022']], 'port'], [$gl, ['settings' => ['url' => 'https://thief.example']], 'GitLab address'],
        [$fs, ['settings' => ['secure' => false]], 'encryption'], [$gh0, ['type' => 'gitlab', 'settings' => ['project' => 'a/b', 'url' => 'https://thief.example']], 'kind']] as [$tid0, $change, $what]) {
        $keep = (string) file_get_contents($tfile);
        check(Deployer::transport($targets->get($tid0), $sec) instanceof Transport, "deploy: the saved password works before ($what)");
        $t = $changed($tid0, $change);
        throws(static fn () => Deployer::transport($t, $sec), "deploy: a changed $what never gets the saved password");
        file_put_contents($tfile, $keep);
    }
    $sec->delete("target.$fs.for");
    throws(static fn () => Deployer::transport($targets->get($fs), $sec), 'deploy: a password saved without its server is asked for again');
    foreach ([$gl, $fs, $gh0, $sid] as $tid0) {
        $targets->delete($tid0, $sec);
    }
    check($sec->get("target.$sid.password") === null && $sec->get("target.$sid.for") === null, 'sftp: removing a target removes its secrets');
    $zt = new ZipTransport("$tmp/unsafe.zip");
    $zt->open();
    throws(static fn () => $zt->put('../x', __FILE__), 'zip: refuses a path that leaves the folder');
    $zt->abort();
    check(SftpTransport::fingerprint('ssh-ed25519 ' . base64_encode('blob')) === 'SHA256:' . rtrim(base64_encode(hash('sha256', 'blob', true)), '='), 'sftp: fingerprints look like OpenSSH\'s');
    $rp = new RemotePath('/public_html/');
    check($rp->file('a/b.html') === '/public_html/a/b.html' && $rp->parents('a/b/c.html') === ['/public_html/a/b', '/public_html/a'], 'remote paths');
    check((new RemotePath(''))->file('x.html') === './x.html' && (new RemotePath('/'))->file('x.html') === '/x.html', 'remote paths: login folder and server top');
    $closed = (static function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1); fclose($s); return $p; })();
    throws(static fn () => (new FtpTransport('127.0.0.1', $closed, 'u', 'p', '/', false, "", 3))->open(), 'ftp: an unreachable server is a clear error');
    throws(static fn () => (new SftpTransport('127.0.0.1', $closed, 'u', 'p', '', '', '', 3))->open(), 'sftp: an unreachable server is a clear error');

    // against real servers where the environment offers them (CI on Linux starts both): "host port user password"
    foreach (['ftp' => getenv('LOU_DESKTOP_TEST_FTP'), 'ftps' => getenv('LOU_DESKTOP_TEST_FTPS'), 'sftp' => getenv('LOU_DESKTOP_TEST_SFTP')] as $type => $spec) {
        if (!is_string($spec) || $spec === '') {
            continue;
        }
        [$h, $p, $u, $pw] = explode(' ', $spec) + ['', '', '', ''];
        $remoteDir = 'lou-test-' . bin2hex(random_bytes(3));
        $secure = $type === 'ftps' ? '1' : '';
        $type = $secure !== '' ? 'ftp' : $type;
        $rid = $targets->save(null, $type, strtoupper($type), ['host' => $h, 'port' => $p, 'user' => $u, 'password' => $pw, 'folder' => $remoteDir, 'secure' => $secure], $sec);
        if ($type === 'sftp' || $secure !== '') {
            // the first connection: the server is unknown, so the person is asked and nothing goes out
            $asked = null;
            try {
                $deployer->run($rid);
            } catch (UnknownServer $e) {
                $asked = $e;
            }
            $st = $deployer->status()->read();
            check($asked !== null && $st['state'] === 'ask' && $st['key'] === $asked->key && $st['setting'] === ($secure !== '' ? 'cert_key' : 'host_key') && $targets->manifest($rid) === null, "$type: an unknown server is asked about " . json_encode($st));
            check($secure === '' || str_contains((string) $st['about'], 'shared.example.net'), 'ftps: says whose certificate it is ' . json_encode($st));
            $targets->remember($rid, $st['setting'], $st['key']);
        }
        $r = $deployer->run($rid);
        check($r['sent'] === $r['files'] && $r['files'] > 5, "$type: the first publish sends everything");
        check($deployer->run($rid)['sent'] === 0, "$type: nothing changed, nothing sent");
        Files::ensureDir("$work/site/assets/extra");
        file_put_contents("$work/site/assets/extra/new.txt", 'new file');
        check($deployer->run($rid)['sent'] >= 1, "$type: a new file is sent");
        unlink("$work/site/assets/extra/new.txt");
        rmdir("$work/site/assets/extra");
        check($deployer->run($rid)['removed'] >= 1, "$type: a removed file is removed");
        // the host's settings file: one that was there before Lou is kept under another name
        $settings = ['host' => $h, 'port' => $p, 'user' => $u, 'password' => $pw, 'folder' => $remoteDir, 'secure' => $secure];
        $targets->save($rid, $type, strtoupper($type), $settings + ['htaccess' => '1'], $sec);
        $other = Deployer::transport($targets->get($rid), $sec);
        file_put_contents("$tmp/old-htaccess", '# from before');
        $other->open();
        $other->put('.htaccess', "$tmp/old-htaccess");
        $other->close();
        $r = $deployer->run($rid);
        check($r['sent'] >= 1 && str_contains(implode(' ', $r['warnings']), '.htaccess.before-lou'), "$type: a .htaccess that was there is kept: " . implode(' ', $r['warnings']));
        check($deployer->run($rid)['sent'] === 0, "$type: with .htaccess, nothing changed, nothing sent");
        $targets->save($rid, $type, strtoupper($type), $settings, $sec);
        check($deployer->run($rid)['removed'] >= 1, "$type: unticked, the .htaccess is removed again");
        if ($type === 'sftp') {
            $known = (string) ($targets->get($rid)['settings']['host_key'] ?? '');
            check(str_starts_with($known, 'SHA256:'), 'sftp: the accepted host key is kept');
            $targets->remember($rid, 'host_key', 'SHA256:somebodyelse');
            throws(static fn () => $deployer->run($rid), 'sftp: a changed host key stops the publish');
            check(str_contains((string) ($deployer->status()->read()['error'] ?? ''), 'identity has changed'), 'sftp: and says why');
            $wrong = $targets->save(null, 'sftp', 'bad', ['host' => $h, 'port' => $p, 'user' => $u, 'password' => 'wrong-password'], $sec);
            $targets->remember($wrong, 'host_key', $known);
            throws(static fn () => $deployer->run($wrong), 'sftp: a wrong password is refused');
        }
        if ($secure !== '') {
            $targets->remember($rid, 'cert_key', 'sha256//' . base64_encode(str_repeat('x', 32)));
            throws(static fn () => $deployer->run($rid), 'ftps: another key stops the publish');
            $st = $deployer->status()->read();
            check($st['state'] === 'ask' && str_contains((string) $st['about'], 'another certificate'), 'ftps: and asks again, saying why');
        } elseif ($type === 'ftp') {
            throws(static fn () => (new FtpTransport($h, (int) $p, $u, $pw, '', true))->open(), 'ftp: no silent fall back when the server has no encryption');
            throws(static fn () => (new FtpTransport($h, (int) $p, $u, 'wrong', '', false))->open(), 'ftp: a wrong password is refused');
        }
        $timings["{$type}{$secure}_test"] = 'ran';
    }

    // ---------------------------------------------------------------- the host's own settings files
    $hf = "$tmp/hostfiles";
    Files::ensureDir("$hf/en");
    Files::ensureDir("$hf/_lou/search");
    $built = (string) file_get_contents($copy->app()->outputDir() . '/.htaccess');
    file_put_contents("$hf/.htaccess", str_replace('# (no redirects)', "RedirectMatch 301 \"^/old\\-page/?$\" \"/new/\"\nRedirectMatch 410 \"^/gone/?$\"\nRedirectMatch 302 \"^/a\\*b/?$\" \"https://example.com/x\"", $built));
    file_put_contents("$hf/en/.htaccess", "ErrorDocument 404 /en/404.html\n");
    file_put_contents("$hf/en/404.html", 'x');
    file_put_contents("$hf/_lou/.htaccess", 'php');
    file_put_contents("$hf/_lou/search/.htaccess", 'search');
    $for = static fn (string $type, array $s = []): array => \LouDesktop\Deploy\HostFiles::for(['type' => $type, 'settings' => $s], $copy->app(), $hf);
    check($for('ftp') === [] && $for('github') === [] && $for('folder', ['htaccess' => false]) === [], 'host files: none unless asked for');
    $apache = $for('ftp', ['htaccess' => true]);
    check(array_keys($apache) === ['.htaccess', 'en/.htaccess', '_lou/search/.htaccess'], 'host files: .htaccess for the root, the languages and the search index ' . json_encode(array_keys($apache)));
    check(!str_contains($apache['.htaccess'], 'php') && !str_contains($apache['.htaccess'], 'includeSubDomains') && !str_contains($apache['.htaccess'], 'well-known/(') && str_contains($apache['.htaccess'], 'Content-Security-Policy')
        && str_contains($apache['.htaccess'], '"^/old\\-page/?$"') && str_contains($apache['.htaccess'], 'ErrorDocument 404 /404.html') && str_contains($apache['.htaccess'], '<FilesMatch "^\.'), 'host files: the .htaccess says nothing about PHP and keeps the rest');
    $nfFiles = $for('netlify');
    check(str_starts_with($nfFiles['_headers'], "/*\n  X-Content-Type-Options: nosniff\n") && str_contains($nfFiles['_headers'], "  Content-Security-Policy: default-src 'self'") && !str_contains($nfFiles['_headers'], 'Strict-Transport'), 'netlify: _headers');
    check($nfFiles['_redirects'] === "/old-page /new/ 301!\n/old-page/ /new/ 301!\n/en/* /en/404.html 404\n", 'netlify: _redirects ' . $nfFiles['_redirects']);
    $lf = (string) file_get_contents("$hf/.htaccess");
    file_put_contents("$hf/.htaccess", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $lf)));
    check($for('netlify') === $nfFiles && $for('ftp', ['htaccess' => true]) === $apache, 'host files: the same from a build with Windows line ends');
    file_put_contents("$hf/.htaccess", $lf);
    check($for('cloudflare')['_redirects'] === "/old-page /new/ 301\n/old-page/ /new/ 301\n", 'cloudflare: _redirects');
    $ht = "$tmp/apache-folder";
    Files::ensureDir($ht);
    file_put_contents("$ht/.htaccess", '# mine');
    $hid = $targets->save(null, 'folder', 'Apache', ['path' => $ht, 'htaccess' => '1'], $sec);
    $h1 = $deployer->run($hid);
    check(is_file("$ht/.htaccess") && file_get_contents("$ht/.htaccess.before-lou") === '# mine' && str_contains(implode(' ', $h1['warnings']), '.htaccess.before-lou'), 'host files: a .htaccess that was there is kept');
    $n = $local->forTarget($local->hashes() ?? [], $targets->get($hid));
    check(\LouDesktop\Deploy\LocalFiles::changes($n, $targets->manifest($hid)['files']) === ['send' => 0, 'remove' => 0], 'host files: they count as sent');
    $targets->save($hid, 'folder', 'Apache', ['path' => $ht, 'htaccess' => ''], $sec);
    $h2 = $deployer->run($hid);
    check($h2['sent'] === 0 && $h2['removed'] >= 1 && !is_file("$ht/.htaccess") && is_file("$ht/index.html"), 'host files: unticked, only they are removed');
    $targets->delete($hid, $sec);

    // ---------------------------------------------------------------- GitHub Pages (REST Git Data API, faked here)
    throws(static fn () => $targets->save(null, 'github', 'x', ['repo' => 'https://github.com/acme/site', 'token' => 't'], $sec), 'github: the repository is owner/name');
    $gh = new class implements HttpClient {
        /** @var array<string, string> */ public array $blobs = [];
        /** @var array<string, array<string, string>> */ public array $trees = [];
        /** @var array<string, array{tree: string, parents: list<string>}> */ public array $commits = [];
        /** @var array<string, string> */ public array $refs = [];
        public int $calls = 0;
        public int $failCommits = 0;
        public string $token = '';
        public bool $empty = false;   // a repository without a commit
        public int $slowDown = 0;
        public int $blobPosts = 0;
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array
        {
            $this->calls++;
            $this->token = (string) ($headers['Authorization'] ?? '');
            $path = substr($url, strlen('https://api.github.com/repos/acme/site'));
            $b = json_decode((string) $body, true);
            $j = static fn (int $s, array $d): array => ['status' => $s, 'body' => (string) json_encode($d)];
            if ($method === 'GET' && $path === '') {
                return $j(200, ['permissions' => ['push' => true], 'default_branch' => 'main']);
            }
            if ($method === 'PUT' && preg_match('#^/contents/([^/]+)$#', $path, $m)) {
                $data = base64_decode($b['content']);
                $this->blobs[GitLabPagesTransport::blobId($data)] = $data;
                $this->trees['t0'] = [$m[1] => GitLabPagesTransport::blobId($data)];
                $this->commits['c0'] = ['tree' => 't0', 'parents' => []];
                $this->refs['main'] = 'c0';
                $this->empty = false;
                return $j(201, []);
            }
            if ($this->empty) {
                return $j(409, ['message' => 'Git Repository is empty.']);
            }
            if ($method === 'GET' && preg_match('#^/git/ref/heads/(.+)$#', $path, $m)) {
                return isset($this->refs[$m[1]]) ? $j(200, ['object' => ['sha' => $this->refs[$m[1]]]]) : $j(404, ['message' => 'Not Found']);
            }
            if ($method === 'POST' && $path === '/git/blobs') {
                if ($this->slowDown > 0) {
                    $this->slowDown--;
                    return $j(403, ['message' => 'You have exceeded a secondary rate limit.']) + ['retryAfter' => 7];
                }
                $data = base64_decode($b['content']);
                $sha = GitLabPagesTransport::blobId($data);
                $this->blobs[$sha] = $data;
                $this->blobPosts++;
                return $j(201, ['sha' => $sha]);
            }
            if ($method === 'HEAD' && preg_match('#^/git/blobs/(\w+)$#', $path, $m)) {
                return ['status' => isset($this->blobs[$m[1]]) ? 200 : 404, 'body' => ''];
            }
            if ($method === 'GET' && preg_match('#^/git/trees/(\w+)\?recursive=1$#', $path, $m)) {
                $list = [];
                foreach ($this->trees[$m[1]] as $p => $sha) { $list[] = ['path' => $p, 'type' => 'blob', 'sha' => $sha]; }
                return $j(200, ['tree' => $list, 'truncated' => false]);
            }
            if ($method === 'GET' && preg_match('#^/git/commits/(\w+)$#', $path, $m)) {
                return $j(200, ['tree' => ['sha' => $this->commits[$m[1]]['tree']]]);
            }
            if ($method === 'POST' && $path === '/git/trees') {
                $files = isset($b['base_tree']) ? $this->trees[$b['base_tree']] : [];
                foreach ($b['tree'] as $e) {
                    if (isset($e['content'])) {
                        $e['sha'] = GitLabPagesTransport::blobId($e['content']);
                        $this->blobs[$e['sha']] = $e['content'];
                    }
                    if ($e['sha'] === null ? !isset($files[$e['path']]) : !isset($this->blobs[$e['sha']])) {
                        return $j(422, ['message' => 'GitRPC::BadObjectState']);   // removes what isn't there, or names an unknown blob
                    }
                    if ($e['sha'] === null) { unset($files[$e['path']]); } else { $files[$e['path']] = $e['sha']; }
                }
                ksort($files);
                $sha = sha1('tree ' . json_encode($files));
                $this->trees[$sha] = $files;
                return $j(201, ['sha' => $sha]);
            }
            if ($method === 'POST' && $path === '/git/commits') {
                if ($this->failCommits > 0) {
                    $this->failCommits--;
                    return $j(500, ['message' => 'Server Error']);
                }
                $sha = sha1('commit ' . json_encode($b) . count($this->commits));
                $this->commits[$sha] = ['tree' => $b['tree'], 'parents' => $b['parents']];
                return $j(201, ['sha' => $sha]);
            }
            if ($method === 'POST' && $path === '/git/refs') {
                $this->refs[substr($b['ref'], 11)] = $b['sha'];
                return $j(201, []);
            }
            if ($method === 'PATCH' && preg_match('#^/git/refs/heads/(.+)$#', $path, $m)) {
                $this->refs[$m[1]] = $b['sha'];
                return $j(200, []);
            }
            return $j(404, ['message' => "no $method $path"]);
        }
        /** @return array<string, string> path => contents on a branch */
        public function files(string $branch): array
        {
            $out = [];
            foreach ($this->trees[$this->commits[$this->refs[$branch]]['tree']] as $p => $sha) { $out[$p] = $this->blobs[$sha]; }
            return $out;
        }
    };
    $gid = $targets->save(null, 'github', 'Pages', ['repo' => 'acme/site', 'branch' => '', 'domain' => ' https://WWW.example.org/ ', 'token' => 'github_pat_secret'], $sec);
    check(!str_contains((string) file_get_contents("$work/.lou/targets.json"), 'github_pat'), 'github: the token is not in targets.json');
    $slept = new ArrayObject();
    $ghDeployer = new Deployer($copy, $sec, static fn (array $t, Secrets $s): Transport => Deployer::transport($t, $s, $gh, static function (float $s) use ($slept): void { $slept->append($s); }));
    $g1 = $ghDeployer->run($gid);
    $onBranch = $gh->files('gh-pages');
    check($g1['sent'] === $g1['files'] && isset($onBranch['index.html']) && count($onBranch) === $g1['files'] + 2, 'github: the first publish is one commit with every file on gh-pages');
    check(isset($onBranch['.nojekyll']) && ($onBranch['CNAME'] ?? '') === "www.example.org\n", 'github: .nojekyll (keeps _ folders) and CNAME for the target\'s own domain');
    check($gh->token === 'Bearer github_pat_secret', 'github: the token from the keychain is sent');
    $before = count($gh->commits);
    Files::ensureDir("$work/site/assets/extra");
    file_put_contents("$work/site/assets/extra/new.txt", 'new file');
    $g2 = $ghDeployer->run($gid);
    check($g2['sent'] === 1 && count($gh->commits) === $before + 1 && ($gh->files('gh-pages')['assets/extra/new.txt'] ?? '') === 'new file', 'github: a change is one more commit with only that file');
    $parent = $gh->commits[$gh->refs['gh-pages']]['parents'];
    check(count($parent) === 1, 'github: commits build on the last one (history kept)');
    unlink("$work/site/assets/extra/new.txt");
    rmdir("$work/site/assets/extra");
    $ghDeployer->run($gid);
    check(!isset($gh->files('gh-pages')['assets/extra/new.txt']) && count($gh->files('gh-pages')) === $g1['files'] + 2, 'github: a removed file is removed from the branch');
    // a publish that stops before GitHub's commit sends the same files again next time
    file_put_contents("$work/site/assets/retry.txt", 'retry me');
    $gh->failCommits = 4;   // it tries again a few times
    throws(static fn () => $ghDeployer->run($gid), 'github: a failed commit stops the publish');
    check(!isset(($targets->manifest($gid)['files'] ?? [])['assets/retry.txt']), 'github: files not committed are not counted as sent');
    $ghDeployer->run($gid);
    check(($gh->files('gh-pages')['assets/retry.txt'] ?? '') === 'retry me', 'github: the next publish sends them');
    unlink("$work/site/assets/retry.txt");
    // the domain taken out again: GitHub must stop sending visitors there
    $targets->save($gid, 'github', 'Pages', ['repo' => 'acme/site', 'branch' => '', 'domain' => '', 'token' => ''], $sec);
    check($targets->manifest($gid) !== null, 'github: another domain is still the same place');
    $ghDeployer->run($gid);
    $files = $gh->files('gh-pages');
    check(!isset($files['CNAME']) && str_contains($files['index.html'], 'href="/site/'), 'github: without a domain, no CNAME, and links for owner.github.io/site/');
    $targets->delete($gid, $sec);
    // text files travel in the tree, a hundred at a time; only pictures and the like are requests of their own
    $many = "$work/site/assets/many";
    Files::ensureDir($many);
    for ($i = 0; $i < 230; $i++) {
        file_put_contents("$many/$i.txt", "text árvíz $i");
    }
    for ($i = 0; $i < 30; $i++) {
        file_put_contents("$many/$i.bin", "\0\xff binary " . ($i % 29));
    }
    [$gh->empty, $gh->refs, $gh->commits, $gh->trees, $gh->calls, $gh->blobPosts] = [false, [], [], [], 0, 0];
    $mid = $targets->save(null, 'github', 'Many', ['repo' => 'acme/site', 'branch' => '', 'token' => 't'], $sec);
    $gh->failCommits = 4;
    throws(static fn () => $ghDeployer->run($mid), 'github: a big first publish that stops at the end');
    $sentBlobs = $gh->blobPosts;
    check($sentBlobs >= 29 && $sentBlobs < 60 && $gh->calls < 130, "github: few requests for 260 files more ($gh->calls, $sentBlobs blobs)");
    [$gh->blobPosts, $gh->calls] = [0, 0];
    $m1 = $ghDeployer->run($mid);
    check($gh->blobPosts === 0, 'github: pictures that arrived before it stopped are not sent again');
    $files = $gh->files('gh-pages');
    check(count($files) === $m1['files'] + 1 && !isset($files['CNAME']) && $files['assets/many/7.bin'] === "\0\xff binary 7" && $files['assets/many/29.bin'] === "\0\xff binary 0" && $files['assets/many/200.txt'] === 'text árvíz 200', 'github: every file arrives as it is');
    // Publish everything: compared with the branch itself
    $targets->saveManifest($mid, [], true);
    [$gh->calls, $n] = [0, count($gh->commits)];
    $ghDeployer->run($mid);
    check(count($gh->commits) === $n && $gh->calls <= 5, "github: publishing everything sends nothing that is there already ($gh->calls requests)");
    // GitHub asks to slow down: wait as long as it says, then go on; give up when it goes on
    file_put_contents("$many/new.bin", "\0\xfe new");
    $gh->slowDown = 1;
    $slept->exchangeArray([]);
    $ghDeployer->run($mid);
    check(array_map('intval', $slept->getArrayCopy()) === [7] && isset($gh->files('gh-pages')['assets/many/new.bin']), 'github: waits when GitHub says so, then goes on');
    file_put_contents("$many/new2.bin", "\0\xfe new2");
    $gh->slowDown = 99;
    throws(static fn () => $ghDeployer->run($mid), 'github: a limit that stays stops the publish');
    check(str_contains((string) ($ghDeployer->status()->read()['error'] ?? ''), 'asks for a break'), 'github: and says to wait');
    $gh->slowDown = 0;
    $targets->delete($mid, $sec);
    Files::removeDir($many);

    // the client that keeps connections open, with a real server
    $srv = "$tmp/http";
    Files::ensureDir($srv);
    file_put_contents("$srv/i.php", '<?php usleep(200000); if (isset($_GET["r"])) { header("Retry-After: 9"); http_response_code(429); } echo $_SERVER["REQUEST_METHOD"], $_GET["n"] ?? "", file_get_contents("php://input");');
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $httpPort = (int) substr((string) strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $proc = proc_open([PHP_BINARY, '-n', '-S', "127.0.0.1:$httpPort", '-t', $srv], [1 => ['file', "$srv/out", 'w'], 2 => ['file', "$srv/err", 'w']], $pipes);
    for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $httpPort)); $i++) { usleep(50000); }
    $web = new \LouDesktop\Deploy\KeepAliveHttp(10, httpsOnly: false);
    $url = "http://127.0.0.1:$httpPort/i.php";
    $answers = $web->all(array_map(static fn (int $n): array => ['POST', "$url?n=$n", [], "-body$n"], range(0, 9)));
    check(array_column($answers, 'body') === array_map(static fn (int $n): string => "POST$n-body$n", range(0, 9)), 'http: ten requests at once, answers in order');
    $r = $web->request('GET', "$url?r=1");
    check($r['status'] === 429 && ($r['retryAfter'] ?? 0) === 9, 'http: Retry-After is read');
    check($web->request('HEAD', $url) === ['status' => 200, 'body' => ''], 'http: HEAD');
    proc_terminate($proc);
    proc_close($proc);
    throws(static fn () => $web->request('GET', $url), 'http: a server that is gone');
    throws(static fn () => (new \LouDesktop\Deploy\KeepAliveHttp())->request('GET', $url), 'http: only https by default');

    // owner.github.io/repository/: one folder down
    $appAt = static function (string $base) use ($tmp): \Lou\App {
        $root = "$tmp/app-" . substr(sha1($base), 0, 8);
        Files::ensureDir("$root/site");
        file_put_contents("$root/site/config.php", '<?php return ' . var_export(['base_url' => $base], true) . ';');
        return new \Lou\App($root);
    };
    $subOf = static fn (string $repo, string $base = 'https://example.com', string $type = 'github'): ?\LouDesktop\Deploy\SubFolder => \LouDesktop\Deploy\SubFolder::for(['type' => $type, 'settings' => ['repo' => $repo]], $appAt($base));
    check($subOf('acme/acme.github.io') === null && \LouDesktop\Deploy\SubFolder::for(['type' => 'github', 'settings' => ['repo' => 'acme/site', 'domain' => 'www.acme.test']], $appAt('https://www.acme.test')) === null && $subOf('acme/site', type: 'ftp') === null, 'subfolder: not for owner.github.io, a domain of its own or another host');
    $seenAt = static fn (string $repo, string $base = 'https://example.com', string $type = 'github'): ?string => \LouDesktop\Deploy\SubFolder::address(['type' => $type, 'settings' => ['repo' => $repo]], $appAt($base));
    check($seenAt('Acme/Site') === 'https://acme.github.io/Site/' && $seenAt('acme/acme.github.io') === 'https://acme.github.io/' && $seenAt('acme/site', 'https://www.acme.test') === 'https://acme.github.io/site/'
        && $seenAt('acme/site', 'https://acme.github.io') === 'https://acme.github.io/site/' && $seenAt('acme/site', type: 'ftp') === null, 'subfolder: the address the site has on GitHub Pages');
    $second = $subOf('acme/site', 'https://www.acme.test');
    check($second?->contents('index.html', '<a href="/a/"></a><link rel="canonical" href="https://www.acme.test/a/">') === '<a href="/site/a/"></a><link rel="canonical" href="https://www.acme.test/a/">', 'subfolder: a second copy of a site with its own domain works there, and still names the real one as canonical');
    check(\LouDesktop\Deploy\GitHubPagesTransport::check('acme/site', '', 'www.acme.test/x') !== null && \LouDesktop\Deploy\GitHubPagesTransport::check('acme/site', '', 'acme.github.io') !== null && \LouDesktop\Deploy\GitHubPagesTransport::check('acme/site', '', 'www.acme.test') === null, 'github: the domain is checked');
    $seenAs = static fn (string $type, array $settings): ?string => \LouDesktop\Deploy\Targets::address(['type' => $type, 'settings' => $settings], $appAt('https://example.com'));
    check($seenAs('github', ['repo' => 'acme/site', 'domain' => 'www.acme.test']) === 'https://www.acme.test/' && $seenAs('netlify', ['site' => 'acme']) === 'https://acme.netlify.app/'
        && $seenAs('cloudflare', ['project' => 'acme']) === 'https://acme.pages.dev/' && $seenAs('cloudflare', ['project' => 'acme', 'branch' => 'x']) === null && $seenAs('ftp', ['host' => 'x']) === null, 'targets: the web address, where the target says it');
    $sub = $subOf('Acme/site');
    check($sub?->prefix === '/site' && $subOf('acme/site', 'https://acme.github.io')?->prefix === '/site', 'subfolder: the repository name');
    $html = '<a class="x" href="/en/">a > b href="/no/"</a><img alt="a > b" src=\'/assets/a.webp?v=1\' srcset="/assets/a-400.webp 400w, /assets/a.webp 800w"><a href="//cdn.test/x"></a><a href="/"></a>'
        . '<form action="/en/search/"></form><p data-search="/_lou/search/en.index.json"></p><meta http-equiv="refresh" content="0; url=/new/"><link rel="canonical" href="https://example.com/en/"><a href="https://example.community/">x</a>';
    check($sub->contents('x/index.html', $html) === '<a class="x" href="/site/en/">a > b href="/no/"</a><img alt="a > b" src=\'/site/assets/a.webp?v=1\' srcset="/site/assets/a-400.webp 400w, /site/assets/a.webp 800w"><a href="//cdn.test/x"></a><a href="/site/"></a>'
        . '<form action="/site/en/search/"></form><p data-search="/site/_lou/search/en.index.json"></p><meta http-equiv="refresh" content="0; url=/site/new/"><link rel="canonical" href="https://acme.github.io/site/en/"><a href="https://example.community/">x</a>', 'subfolder: pages');
    check($sub->contents('a.css', '@import "/assets/b.css";a{src:url(/assets/f.woff2),url("/assets/g.woff2"),url(../h.png),url(data:image/png;base64,/9j)}') === '@import "/site/assets/b.css";a{src:url(/site/assets/f.woff2),url("/site/assets/g.woff2"),url(../h.png),url(data:image/png;base64,/9j)}', 'subfolder: styles');
    check($sub->contents('_lou/search/en.index.json', '{"v":1,"mode":"shards","base":"/_lou/search/en-1/","pages":[["/en/","Á/b","/x"]]}') === '{"v":1,"mode":"shards","base":"/site/_lou/search/en-1/","pages":[["/site/en/","Á/b","/x"]]}', 'subfolder: the search index');
    $pubApp = $appAt('https://acme.github.io');
    $pub = new \LouDesktop\Deploy\Targets($pubApp->root);
    check($pub->publishedAt($pubApp) === null, 'published address: nothing published, so Settings says it');
    [$p1, $p2] = [$pub->save(null, 'github', 'A', ['repo' => 'acme/site', 'token' => 't'], $sec), $pub->save(null, 'netlify', 'B', ['site' => 'acme', 'token' => 't'], $sec)];
    $pub->saveManifest($p1, [], true);
    check($pub->publishedAt($pubApp) === 'https://acme.github.io/site/' && $pub->publishedAt($appAt('https://www.acme.test')) === null, 'published address: the last place published to, unless Settings has the real one');
    [$gh->empty, $gh->refs, $gh->commits, $gh->trees] = [false, [], [], []];
    $cssFile = $copy->app()->siteDir . '/assets/css/site.css';
    $cssBefore = hash_file('sha256', $cssFile);
    $sid = $targets->save(null, 'github', 'Sub', ['repo' => 'acme/site', 'branch' => '', 'token' => 't'], $sec);
    (new \Lou\Build\Builder($copy->app()))->build();
    $local = new \LouDesktop\Deploy\LocalFiles($copy->app());
    $expect = $local->forTarget($local->hashes() ?? [], $targets->get($sid));
    $s1 = $ghDeployer->run($sid);
    check(str_contains($gh->files('gh-pages')['index.html'], 'href="/site/') && !preg_match('#(href|src)="/(?!site/|/)#', $gh->files('gh-pages')['index.html']), 'subfolder: the published pages link inside the folder');
    check(hash_file('sha256', $cssFile) === $cssBefore, "subfolder: the site's own files stay as they are");
    check(\LouDesktop\Deploy\LocalFiles::changes($expect, $targets->manifest($sid)['files'] ?? [])['send'] <= 1, 'subfolder: the number on the button matches');
    $targets->delete($sid, $sec);
    // a repository just made on GitHub, without a single file
    foreach (['' => 'gh-pages', 'main' => 'main'] as $setting => $branch) {
        [$gh->empty, $gh->refs, $gh->commits, $gh->trees] = [true, [], [], []];
        $eid = $targets->save(null, 'github', 'New', ['repo' => 'acme/site', 'branch' => $setting, 'token' => 't'], $sec);
        $e = $ghDeployer->run($eid);
        $files = $gh->files($branch);
        check($e['sent'] === $e['files'] && isset($files['index.html']) && count($files) === $e['files'] + 1 && !isset($files['README.md']), "github: an empty repository gets its first commit, then the site on $branch");
        check(($branch === 'main') === !isset($gh->files('main')['README.md']), "github: a README on the default branch only when the site isn't there ($branch)");
        check($ghDeployer->run($eid)['sent'] === 0, "github: and the next publish sends nothing ($branch)");
        $targets->delete($eid, $sec);
    }

    $noSleep = static function (float $s): void {
    };

    // ---------------------------------------------------------------- Netlify (file digest deploys, faked here)
    check(NetlifyTransport::siteRef('Example-Site') === 'example-site.netlify.app' && NetlifyTransport::siteRef('www.example.org') === 'www.example.org', 'netlify: a bare site name means name.netlify.app');
    throws(static fn () => $targets->save(null, 'netlify', 'x', ['site' => 'https://app.netlify.com/sites/x', 'token' => 't'], $sec), 'netlify: the site is a name, not a link');
    $nf = new class implements HttpClient {
        /** @var array<string, string> sha1 => contents */ public array $store = [];
        /** @var array<string, array{state: string, files: array<string, string>, required: list<string>}> */ public array $deploys = [];
        /** @var array<string, string> path => contents of the live deploy */ public array $live = [];
        public int $puts = 0;
        public string $token = '';
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array
        {
            $this->token = (string) ($headers['Authorization'] ?? '');
            $path = substr($url, strlen(NetlifyTransport::API));
            $j = static fn (int $s, array $d): array => ['status' => $s, 'body' => (string) json_encode($d)];
            if ($method === 'GET' && $path === '/sites/example-site.netlify.app') {
                return $j(200, ['id' => 'site-1', 'name' => 'example-site']);
            }
            if ($method === 'POST' && $path === '/sites/site-1/deploys') {
                $b = json_decode((string) $body, true);
                $id = 'd' . (count($this->deploys) + 1);
                $required = array_values(array_unique(array_filter($b['files'], fn (string $sha): bool => !isset($this->store[$sha]))));
                $this->deploys[$id] = ['state' => 'preparing', 'files' => $b['files'], 'required' => $required];
                return $j(200, ['id' => $id, 'state' => 'preparing', 'required' => []]);
            }
            if ($method === 'PUT' && preg_match('#^/deploys/(\w+)/files/(.+)$#', $path, $m)) {
                $d = $this->deploys[$m[1]];
                $p = '/' . rawurldecode($m[2]);
                if (($d['files'][$p] ?? null) !== sha1((string) $body) || ($headers['Content-Type'] ?? '') !== 'application/octet-stream') {
                    return $j(422, ['message' => "unexpected $p"]);
                }
                $this->puts++;
                $this->store[sha1((string) $body)] = (string) $body;
                return $j(200, []);
            }
            if ($method === 'GET' && preg_match('#^/deploys/(\w+)$#', $path, $m)) {
                $d = &$this->deploys[$m[1]];
                if ($d['state'] === 'preparing') {
                    $d['state'] = 'prepared';
                } elseif (array_diff($d['required'], array_keys($this->store)) === []) {
                    $d['state'] = 'ready';
                    $this->live = array_map(fn (string $sha): string => $this->store[$sha], $d['files']);
                }
                return $j(200, ['id' => $m[1], 'state' => $d['state'], 'required' => $d['required']]);
            }
            if ($method === 'POST' && str_ends_with($path, '/cancel')) {
                return $j(200, []);
            }
            return $j(404, ['message' => "no $method $path"]);
        }
    };
    $nid = $targets->save(null, 'netlify', 'Netlify', ['site' => 'example-site', 'token' => 'nfp_secret'], $sec);
    $nfDeployer = new Deployer($copy, $sec, static fn (array $t, Secrets $s): Transport => Deployer::transport($t, $s, $nf, $noSleep));
    $n1 = $nfDeployer->run($nid);
    check($nf->token === 'Bearer nfp_secret' && count($nf->live) === $n1['files'] && ($nf->live['/index.html'] ?? '') !== '', 'netlify: the first publish is a deploy with every file');
    check($n1['sent'] === count(array_unique(array_keys($nf->store))) && $n1['sent'] <= $n1['files'], 'netlify: files with the same contents are uploaded once');
    Files::ensureDir("$work/site/assets/extra");
    file_put_contents("$work/site/assets/extra/new.txt", 'netlify new');
    $before = $nf->puts;
    $n2 = $nfDeployer->run($nid);
    check($n2['sent'] === 1 && $nf->puts === $before + 1 && ($nf->live['/assets/extra/new.txt'] ?? '') === 'netlify new', 'netlify: a change uploads only that file');
    unlink("$work/site/assets/extra/new.txt");
    rmdir("$work/site/assets/extra");
    $n3 = $nfDeployer->run($nid);
    check(!isset($nf->live['/assets/extra/new.txt']) && $n3['removed'] === 1 && $n3['sent'] === 0, 'netlify: a removed file is not in the next deploy');
    check(count($nf->deploys) === 3, 'netlify: each publish is a deploy of its own (rollback stays possible)');
    $targets->delete($nid, $sec);

    // ---------------------------------------------------------------- Cloudflare Pages (Direct Upload, faked here)
    check(CloudflarePagesTransport::hash('hello', 'a/b.txt') === substr(Blake3::hex(base64_encode('hello') . 'txt'), 0, 32), 'cloudflare: the file hash is BLAKE3 of base64 plus the extension');
    check(Blake3::hex('') === 'af1349b9f5f9a1a6a0404dea36dcc9499bcb25c9adc112b7cc9a93cae41f3262' && Blake3::hex('abc') === '6437b3ac38465133ffb63b75273a8db548c558465d79db03fd359c6cd5bd9d85', 'cloudflare: BLAKE3 matches the reference values');
    throws(static fn () => $targets->save(null, 'cloudflare', 'x', ['account' => 'nope', 'project' => 'example-site', 'token' => 't'], $sec), 'cloudflare: the account ID is checked');
    $cf = new class implements HttpClient {
        /** @var array<string, string> hash => contents */ public array $store = [];
        public bool $project = false;
        public int $jwts = 0;
        public bool $expire = false;
        public int $uploads = 0;
        /** @var list<array{manifest: array<string, string>, branch: string}> */ public array $deployments = [];
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array
        {
            $path = substr($url, strlen(CloudflarePagesTransport::API));
            $auth = (string) ($headers['Authorization'] ?? '');
            $j = static fn (int $s, mixed $r): array => ['status' => $s, 'body' => (string) json_encode(['success' => $s < 300, 'errors' => $s < 300 ? [] : [['code' => 1, 'message' => (string) $r]], 'result' => $r])];
            $acc = '/accounts/0123456789abcdef0123456789abcdef/pages/projects';
            if (str_starts_with($path, $acc) && $auth !== 'Bearer cf_token') {
                return $j(403, 'Authentication error');
            }
            if ($method === 'GET' && $path === "$acc/example-site") {
                return $this->project ? $j(200, ['name' => 'example-site']) : $j(404, 'Project not found');
            }
            if ($method === 'POST' && $path === $acc) {
                $this->project = json_decode((string) $body, true)['name'] === 'example-site';
                return $j(200, ['name' => 'example-site']);
            }
            if ($method === 'GET' && $path === "$acc/example-site/upload-token") {
                return $j(200, ['jwt' => 'jwt-' . ++$this->jwts]);
            }
            if (str_starts_with($path, '/pages/assets/')) {
                if ($auth !== 'Bearer jwt-' . $this->jwts || $this->expire) {
                    $this->expire = false;
                    return $j(401, 'Expired JWT');
                }
                $b = json_decode((string) $body, true);
                if ($path === '/pages/assets/check-missing') {
                    return $j(200, array_values(array_filter($b['hashes'], fn (string $h): bool => !isset($this->store[$h]))));
                }
                if ($path === '/pages/assets/upload') {
                    foreach ($b as $f) {
                        $this->store[$f['key']] = base64_decode($f['value']);
                        $this->uploads++;
                    }
                    return $j(200, null);
                }
                if ($path === '/pages/assets/upsert-hashes') {
                    return $j(200, null);
                }
            }
            if ($method === 'POST' && $path === "$acc/example-site/deployments") {
                preg_match('/^multipart\/form-data; boundary=(.+)$/', (string) ($headers['Content-Type'] ?? ''), $m);
                $fields = [];
                foreach (explode('--' . $m[1], (string) $body) as $part) {
                    if (preg_match('/name="(\w+)"(?:; filename="\w+"\r\nContent-Type: [^\r]+)?\r\n\r\n(.*)\r\n$/s', $part, $f)) {
                        $fields[$f[1]] = $f[2];
                    }
                }
                $manifest = json_decode($fields['manifest'], true);
                foreach ($manifest as $h) {
                    if (!isset($this->store[$h])) {
                        return $j(400, "missing $h");
                    }
                }
                $this->deployments[] = ['manifest' => $manifest, 'branch' => $fields['branch'] ?? '', 'headers' => $fields['_headers'] ?? '', 'redirects' => $fields['_redirects'] ?? ''];
                return $j(200, ['id' => 'dep']);
            }
            return $j(404, "no $method $path");
        }
        /** @return array<string, string> */
        public function live(): array
        {
            return array_map(fn (string $h): string => $this->store[$h], end($this->deployments)['manifest']);
        }
    };
    $cid = $targets->save(null, 'cloudflare', 'Cloudflare', ['account' => '0123456789ABCDEF0123456789abcdef', 'project' => 'example-site', 'branch' => '', 'token' => 'cf_token'], $sec);
    $cfDeployer = new Deployer($copy, $sec, static fn (array $t, Secrets $s): Transport => Deployer::transport($t, $s, $cf, $noSleep));
    $c1 = $cfDeployer->run($cid);
    $live = $cf->live();
    check($cf->project && count($live) === $c1['files'] - 1 && !isset($live['/_headers']) && str_contains(end($cf->deployments)['headers'], 'Content-Security-Policy') && str_contains($live['/index.html'] ?? '', '<html'), 'cloudflare: the project is made and the first deployment has every file, and _headers beside them');
    check($cf->deployments[0]['branch'] === '' && $c1['sent'] === $cf->uploads, 'cloudflare: the live branch, and only missing files are uploaded');
    Files::ensureDir("$work/site/assets/extra");
    file_put_contents("$work/site/assets/extra/new.txt", 'cloudflare new');
    $cf->expire = true;
    $before = $cf->uploads;
    $c2 = $cfDeployer->run($cid);
    check($c2['sent'] === 1 && $cf->uploads === $before + 1 && ($cf->live()['/assets/extra/new.txt'] ?? '') === 'cloudflare new', 'cloudflare: a change uploads only that file');
    check($cf->jwts === 3, 'cloudflare: an expired upload key is fetched again');
    unlink("$work/site/assets/extra/new.txt");
    rmdir("$work/site/assets/extra");
    $cfDeployer->run($cid);
    check(!isset($cf->live()['/assets/extra/new.txt']) && count($cf->deployments) === 3, 'cloudflare: a removed file is not in the next deployment');
    $targets->delete($cid, $sec);

    // ---------------------------------------------------------------- GitLab Pages (REST commits, faked here)
    throws(static fn () => $targets->save(null, 'gitlab', 'x', ['project' => 'site', 'token' => 't'], $sec), 'gitlab: the project is group/name');
    throws(static fn () => $targets->save(null, 'gitlab', 'x', ['project' => 'acme/site', 'url' => 'http://gitlab.example.com', 'token' => 't'], $sec), 'gitlab: only https addresses');
    $gl = new class implements HttpClient {
        /** @var array<string, string> path => contents on main */ public array $files = ['README.md' => 'hello'];
        /** @var list<array{message: string, actions: int}> */ public array $commits = [];
        public int $pipelines = 0;
        public string $token = '';
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array
        {
            $this->token = (string) ($headers['PRIVATE-TOKEN'] ?? '');
            $prefix = 'https://gitlab.example.com/api/v4/projects/acme%2Fsite';
            $j = static fn (int $s, array $d): array => ['status' => $s, 'body' => (string) json_encode($d)];
            if (!str_starts_with($url, $prefix)) {
                return $j(404, ['message' => '404 Project Not Found']);
            }
            $path = substr($url, strlen($prefix));
            parse_str((string) parse_url($path, PHP_URL_QUERY), $q);
            $path = (string) parse_url($path, PHP_URL_PATH);
            if ($method === 'GET' && $path === '') {
                return $j(200, ['default_branch' => 'main']);
            }
            if ($method === 'GET' && $path === '/repository/branches/main') {
                return $j(200, ['commit' => ['message' => end($this->commits)['message'] ?? 'Initial commit']]);
            }
            if ($method === 'GET' && $path === '/repository/tree') {
                $items = [];
                foreach ($this->files as $p => $c) {
                    if (str_starts_with($p, $q['path'] . '/')) {
                        $items[] = ['id' => GitLabPagesTransport::blobId($c), 'path' => $p, 'type' => 'blob'];
                    }
                }
                return $j(200, array_slice($items, ((int) $q['page'] - 1) * (int) $q['per_page'], (int) $q['per_page']));
            }
            if ($method === 'GET' && $path === '/repository/files/.gitlab-ci.yml/raw') {
                return isset($this->files['.gitlab-ci.yml']) ? ['status' => 200, 'body' => $this->files['.gitlab-ci.yml']] : $j(404, ['message' => '404 File Not Found']);
            }
            if ($method === 'POST' && $path === '/repository/commits') {
                $b = json_decode((string) $body, true);
                foreach ($b['actions'] as $a) {
                    $exists = isset($this->files[$a['file_path']]);
                    if ($exists === ($a['action'] === 'create')) {
                        return $j(400, ['message' => "A file with this name already exists or doesn't: {$a['file_path']}"]);
                    }
                    if ($a['action'] === 'delete') {
                        unset($this->files[$a['file_path']]);
                    } else {
                        $this->files[$a['file_path']] = ($a['encoding'] ?? '') === 'base64' ? base64_decode($a['content']) : $a['content'];
                    }
                }
                $this->commits[] = ['message' => $b['commit_message'], 'actions' => count($b['actions'])];
                return $j(201, ['id' => sha1((string) $body)]);
            }
            if ($method === 'POST' && $path === '/pipeline') {
                $this->pipelines++;
                return $j(201, []);
            }
            return $j(404, ['message' => "no $method $path"]);
        }
    };
    $lid = $targets->save(null, 'gitlab', 'GitLab', ['project' => 'acme/site', 'url' => 'https://gitlab.example.com/', 'branch' => '', 'token' => 'glpat-secret'], $sec);
    $glDeployer = new Deployer($copy, $sec, static fn (array $t, Secrets $s): Transport => Deployer::transport($t, $s, $gl, $noSleep));
    $l1 = $glDeployer->run($lid);
    $pub = array_filter($gl->files, static fn (string $p): bool => str_starts_with($p, 'public/'), ARRAY_FILTER_USE_KEY);
    check($gl->token === 'glpat-secret' && count($pub) === $l1['files'] && isset($pub['public/index.html']) && count($gl->commits) === 1, 'gitlab: the first publish is one commit with every file in public/');
    check(str_starts_with($gl->files['.gitlab-ci.yml'] ?? '', GitLabPagesTransport::CI_MARK) && str_contains($gl->files['.gitlab-ci.yml'], '$CI_COMMIT_BRANCH == "main"') && $gl->files['README.md'] === 'hello', 'gitlab: a Pages job for the default branch is added, other files are kept');
    Files::ensureDir("$work/site/assets/extra");
    file_put_contents("$work/site/assets/extra/new.txt", 'gitlab new');
    $glDeployer->run($lid);
    check(count($gl->commits) === 2 && end($gl->commits)['actions'] === 1 && ($gl->files['public/assets/extra/new.txt'] ?? '') === 'gitlab new', 'gitlab: a change is one commit with only that file');
    unlink("$work/site/assets/extra/new.txt");
    rmdir("$work/site/assets/extra");
    $glDeployer->run($lid);
    check(!isset($gl->files['public/assets/extra/new.txt']), 'gitlab: a removed file is removed from public/');
    // the manifest is lost (a publish that stopped before it was saved): files already there are not sent again
    @unlink("$work/.lou/deploys/$lid.json");
    $commits = count($gl->commits);
    $glDeployer->run($lid);
    check(count($gl->commits) === $commits && $gl->pipelines === 0, 'gitlab: files already in the repository are skipped');
    // the last commit of an earlier publish didn't start the Pages job: this one starts it
    $gl->commits[] = ['message' => 'Published with Lou Desktop (part 1) [ci skip]', 'actions' => 1];
    $glDeployer->run($lid);
    check($gl->pipelines === 1, 'gitlab: the Pages job is started when the files went in without it');
    // a .gitlab-ci.yml of the owner's own is left alone
    $gl->files['.gitlab-ci.yml'] = "pages:\n  script: [make]\n";
    file_put_contents("$work/site/assets/own.txt", 'x');
    $glDeployer->run($lid);
    check($gl->files['.gitlab-ci.yml'] === "pages:\n  script: [make]\n" && isset($gl->files['public/assets/own.txt']), 'gitlab: a .gitlab-ci.yml without Lou Desktop\'s mark is kept');
    unlink("$work/site/assets/own.txt");
    $targets->delete($lid, $sec);

    // ---------------------------------------------------------------- import, resume, recovery (the CLI the app runs)
    $cli = static function (string ...$args): array {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/desktop.php') . ' '
            . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out);
        return json_decode((string) end($out), true) ?: ['ok' => false, 'error' => implode("\n", $out)];
    };
    // a server Lou backup: site/ plus a database and .env.php, which must stay behind
    $backup = "$tmp/lou-backup.zip";
    $z = new ZipArchive();
    $z->open($backup, ZipArchive::CREATE);
    foreach (Files::listFiles("$work/site") as $rel) {
        $z->addFile("$work/site/$rel", "site/$rel");
    }
    $z->addFromString('.env.php', "<?php return ['app_key' => 'secret'];");
    $z->addFromString('lou.sqlite', 'db');
    $z->addFromString('manifest.json', '{}');
    $z->close();
    $backupHash = hash_file('sha256', $backup);
    $r = $cli('import', $backup, "$tmp/Imported.lou");
    check(($r['ok'] ?? false) && is_file("$tmp/Imported.lou"), 'import: a backup becomes a new .lou file ' . ($r['error'] ?? ''));
    check(hash_file('sha256', $backup) === $backupHash, 'import: the backup itself is never written to');
    $names = [];
    $z = new ZipArchive();
    $z->open("$tmp/Imported.lou");
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = (string) $z->getNameIndex($i);
    }
    $z->close();
    check((in_array('site/config.json', $names, true) || in_array('site/config.php', $names, true)) && in_array('.lou/site.json', $names, true), 'import: site/ and a new .lou/');
    check(!in_array('.env.php', $names, true) && !in_array('lou.sqlite', $names, true), 'import: no secrets or database from the backup');
    check(!($cli('import', $backup, "$tmp/Imported.lou")['ok'] ?? true), 'import: never overwrites');
    $locked = "$tmp/locked.zip";
    $z = new ZipArchive();
    $z->open($locked, ZipArchive::CREATE);
    $z->addFromString('site/config.php', '<?php return [];');
    $canEncrypt = $z->setEncryptionName('site/config.php', ZipArchive::EM_AES_256, 'pw');
    $z->close();
    if ($canEncrypt) {   // (a PHP whose libzip has no AES can't make one to test with)
        $r = $cli('import', $locked, "$tmp/Locked.lou");
        check(!($r['ok'] ?? true) && str_contains((string) ($r['error'] ?? ''), 'password'), 'import: a password-protected backup gets a clear message');
    }

    // resume: an unchanged file leaves the working copy alone, so changes after the last save survive a crash
    $rw = "$tmp/work-resume";
    $first = $cli('open', "$tmp/Imported.lou", $rw);
    check(($first['ok'] ?? false) && $first['resumed'] === false, 'resume: first open unpacks ' . ($first['error'] ?? ''));
    sleep(1);
    file_put_contents("$rw/site/content/unsaved.txt", 'typed before the crash');
    $again = $cli('open', "$tmp/Imported.lou", $rw);
    check($again['resumed'] === true && is_file("$rw/site/content/unsaved.txt"), 'resume: unsaved changes survive reopening');
    // the file changed elsewhere (another computer, a sync): it wins, and the copy's changes are kept aside
    sleep(1);
    copy("$tmp/Imported.lou", "$tmp/Imported.tmp");
    $z = new ZipArchive();
    $z->open("$tmp/Imported.tmp");
    $z->addFromString('site/content/elsewhere.txt', 'saved on another computer');
    $z->close();
    rename("$tmp/Imported.tmp", "$tmp/Imported.lou");
    $changed = $cli('open', "$tmp/Imported.lou", $rw);
    check($changed['resumed'] === false && is_file("$rw/site/content/elsewhere.txt") && !is_file("$rw/site/content/unsaved.txt"), 'resume: a changed file is unpacked again');
    check(is_string($changed['recovered']) && is_file($changed['recovered'] . '/site/content/unsaved.txt'), 'resume: the unsaved copy is kept under var/recovered/');
    // after a save, the same copy resumes again
    $saved = $cli('save', $rw, "$tmp/Imported.lou");
    check(($saved['ok'] ?? false) && ($cli('open', "$tmp/Imported.lou", $rw)['resumed'] ?? false) === true, 'resume: after a save');

    // ---------------------------------------------------------------- secrets (keychain through the app, else an encrypted file)
    $siteA = str_repeat('a', 32);
    $siteB = str_repeat('b', 32);
    $keychain = [];
    $tokens = ['tok-a' => $siteA, 'tok-b' => $siteB];
    // stands in for src-tauri/src/secrets.rs: the token decides the site
    $fakeBroker = static function (string $token) use (&$keychain, $tokens): callable {
        return static function (array $req) use (&$keychain, $tokens, $token): array {
            $account = $tokens[$token] . ':' . $req['name'];
            if ($req['op'] === 'set') {
                $keychain[$account] = $req['value'];
            } elseif ($req['op'] === 'delete') {
                unset($keychain[$account]);
            }
            return ['ok' => true] + ($req['op'] === 'get' ? ['value' => $keychain[$account] ?? null] : []);
        };
    };
    $data = "$tmp/appdata";
    $a = new Secrets($siteA, $fakeBroker('tok-a'), $data);
    $a->set('ftp.password', 'hunter2');
    check($a->get('ftp.password') === 'hunter2' && $a->where() === 'keychain', 'secrets: kept in the keychain when there is one');
    check(!is_file("$data/secrets/$siteA.json"), 'secrets: no file when the keychain works');
    check((new Secrets($siteB, $fakeBroker('tok-b'), $data))->get('ftp.password') === null, 'secrets: another site sees nothing');
    $a->delete('ftp.password');
    check($a->get('ftp.password') === null, 'secrets: delete');
    throws(static fn () => $a->get('../x'), 'secrets: names are checked');
    throws(static fn () => new Secrets('../../x', null, $data), 'secrets: site ids are checked');
    throws(static fn () => (new Secrets($siteA, static fn (array $r): array => ['ok' => false, 'error' => 'denied'], $data))->get('x'), 'secrets: a refusal is an error, not a silent fallback');

    // no keychain (unavailable, or PHP without the app): the encrypted file in the app data folder
    $noKeychain = static fn (array $r): array => ['ok' => false, 'unavailable' => true, 'error' => 'no Secret Service'];
    $f = new Secrets($siteA, $noKeychain, $data);
    $f->set('netlify.token', 'tok-123-plain');
    check($f->where() === 'file' && $f->get('netlify.token') === 'tok-123-plain', 'secrets: the fallback file works');
    $raw = (string) file_get_contents("$data/secrets/$siteA.json");
    check(!str_contains($raw, 'tok-123-plain') && is_file("$data/secrets/key"), 'secrets: the fallback file is encrypted');
    check((new Secrets($siteB, null, $data))->get('netlify.token') === null, 'secrets: the fallback file is per site');
    check($a->get('netlify.token') === 'tok-123-plain', 'secrets: kept in the file meanwhile, still found once the keychain is back');
    $a->set('netlify.token', 'tok-456');
    check($keychain["$siteA:netlify.token"] === 'tok-456' && !is_file("$data/secrets/$siteA.json"), 'secrets: saving again moves it into the keychain');
    throws(static fn () => (new Secrets($siteA, null, null))->set('x', 'y'), 'secrets: nowhere to keep them is an error');
    check(Secrets::brokerFromEnv() === null, 'secrets: no broker without LOU_DESKTOP_SECRETS');

    // over loopback, the way the app's broker answers (one JSON line each way)
    $brokerScript = "$tmp/fake-broker.php";
    file_put_contents($brokerScript, '<?php $s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1], "\n";'
        . ' $kept = null; for ($i = 0; $i < 2; $i++) { $c = stream_socket_accept($s, 10); $r = json_decode(fgets($c), true);'
        . ' if ($r["token"] !== str_repeat("c", 64)) { fwrite($c, "{\"ok\":false,\"error\":\"Unknown token.\"}\n"); continue; }'
        . ' if ($r["op"] === "set") { $kept = $r["value"]; fwrite($c, "{\"ok\":true}\n"); } else { fwrite($c, json_encode(["ok" => true, "value" => $kept]) . "\n"); } fclose($c); }');
    $bp = proc_open([PHP_BINARY, $brokerScript], [1 => ['pipe', 'w']], $bpipes);
    $bport = (int) trim((string) fgets($bpipes[1]));
    putenv('LOU_DESKTOP_SECRETS=' . $bport . ' ' . str_repeat('c', 64));
    $net = new Secrets($siteA, Secrets::brokerFromEnv(), null);
    $net->set('sftp.key', "-----BEGIN KEY-----\nline\n");
    check($net->get('sftp.key') === "-----BEGIN KEY-----\nline\n", 'secrets: through the loopback broker');
    putenv('LOU_DESKTOP_SECRETS');
    proc_close($bp);

    // ---------------------------------------------------------------- Lou core updates inside the app (CoreUpdates)
    // A test release of the bundled line (x.y.9), signed with a test key, with a newer Forms plugin; GitHub is faked.
    $bundledVersion = (string) CoreUpdates::versionOf(LOU_DESKTOP_BUNDLED);
    [$maj, $min] = explode('.', $bundledVersion);
    $fix = "$maj.$min.9";
    $nextMinor = $maj . '.' . ((int) $min + 1) . '.0';
    $keys = Release::keyPair();
    $srcCore = "$tmp/core-src";
    foreach (['src', 'stubs', 'vendor-bundled', 'site', 'plugins'] as $d) {
        foreach (Files::listFiles(LOU_DESKTOP_BUNDLED . "/$d") as $rel) {
            Files::ensureDir(dirname("$srcCore/$d/$rel"));
            copy(LOU_DESKTOP_BUNDLED . "/$d/$rel", "$srcCore/$d/$rel");
        }
    }
    copy(LOU_DESKTOP_BUNDLED . '/lou', "$srcCore/lou");
    $formsJson = json_decode((string) file_get_contents("$srcCore/plugins/forms/plugin.json"), true);
    $formsJson['version'] = '9.9.9';
    file_put_contents("$srcCore/plugins/forms/plugin.json", json_encode($formsJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    // laid out and signed like Release::build() does (not called here: on Windows, Lou 0.12's Fs::files() gives
    // backslash paths, which Release::extract() rightly refuses; real releases are built on Linux)
    $buildRelease = static function (string $src, string $out, string $version, string $secret): string {
        $files = [];
        foreach (['src' => 'src', 'stubs' => 'stubs', 'vendor-bundled' => 'vendor-bundled', 'site' => 'starters/example', 'plugins' => 'starters/plugins'] as $from => $to) {
            foreach (Files::listFiles("$src/$from") as $rel) {
                $files["$to/$rel"] = (string) file_get_contents("$src/$from/$rel");
            }
        }
        $files['lou'] = (string) file_get_contents("$src/lou");
        $files['src/App.php'] = (string) preg_replace("/public const VERSION = '[^']*';/", "public const VERSION = '$version';", $files['src/App.php'], 1);
        ksort($files);
        $manifest = json_encode(['name' => 'lou', 'version' => $version, 'php' => Release::MIN_PHP, 'built' => gmdate('c'),
            'files' => array_map(static fn (string $c): string => hash('sha256', $c), $files)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        Files::ensureDir($out);
        $zip = new ZipArchive();
        $zip->open("$out/lou-$version.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $rel => $contents) {
            $zip->addFromString("lou/$rel", $contents);
        }
        $zip->addFromString('lou/release.json', $manifest);
        $zip->addFromString('lou/release.sig', Release::sign($manifest, $secret) . "\n");
        $zip->close();
        return "$out/lou-$version.zip";
    };
    $zipFix = $buildRelease($srcCore, "$tmp/rel-good", $fix, $keys['secret']);
    $other = Release::keyPair();
    $zipForged = $buildRelease($srcCore, "$tmp/rel-forged", $fix, $other['secret']);
    $base = 'https://github.com/' . CoreUpdates::REPO . '/releases';
    $releases = static fn (string $zipUrl): string => json_encode([
        ['tag_name' => "v$nextMinor", 'prerelease' => false, 'draft' => false, 'html_url' => "$base/tag/v$nextMinor",
            'assets' => [['name' => "lou-$nextMinor.zip", 'browser_download_url' => "$base/download/v$nextMinor/lou-$nextMinor.zip"]]],
        ['tag_name' => "v$maj.$min.10-rc.1", 'prerelease' => true, 'draft' => false,
            'assets' => [['name' => "lou-$maj.$min.10-rc.1.zip", 'browser_download_url' => "$base/download/v$maj.$min.10-rc.1/lou-$maj.$min.10-rc.1.zip"]]],
        ['tag_name' => "v$fix", 'prerelease' => false, 'draft' => false, 'html_url' => "$base/tag/v$fix",
            'assets' => [['name' => "lou-$fix.zip", 'browser_download_url' => $zipUrl]]],
        ['tag_name' => "v$bundledVersion", 'prerelease' => false, 'draft' => false, 'assets' => []],
    ]);
    $fake = new class implements HttpClient {
        /** @var array<string, array{status: int, body: string}> */
        public array $answers = [];
        public array $asked = [];
        public function request(string $method, string $url, array $headers = [], ?string $body = null): array
        {
            $this->asked[] = $url;
            return $this->answers[$url] ?? ['status' => 404, 'body' => ''];
        }
    };
    $api = 'https://api.github.com/repos/' . CoreUpdates::REPO . '/releases?per_page=30';
    $fixUrl = "$base/download/v$fix/lou-$fix.zip";
    $fake->answers[$api] = ['status' => 200, 'body' => $releases($fixUrl)];
    $fake->answers[$fixUrl] = ['status' => 200, 'body' => (string) file_get_contents($zipFix)];
    $updatesDir = "$tmp/lou-core";

    check(CoreUpdates::pick(LOU_DESKTOP_BUNDLED, $updatesDir)['source'] === 'bundled', 'core: the bundled Lou until something is downloaded');
    $c = (new CoreUpdates(LOU_DESKTOP_BUNDLED, $updatesDir, $fake, $keys['public']))->check();
    check($c['newer'] && $c['latest'] === $fix && $c['url'] === $fixUrl, 'core: finds the newest fix of the bundled line, skipping pre-releases');
    check($c['beyond'] === $nextMinor, 'core: names a newer minor (needs an app update) without offering it');

    // a zip signed by someone else is refused and changes nothing
    $fake->answers[$fixUrl] = ['status' => 200, 'body' => (string) file_get_contents($zipForged)];
    throws(static fn () => (new CoreUpdates(LOU_DESKTOP_BUNDLED, $updatesDir, $fake, $keys['public']))->update(), 'core: a release signed with another key is refused');
    check(CoreUpdates::pick(LOU_DESKTOP_BUNDLED, $updatesDir)['source'] === 'bundled' && !is_dir("$updatesDir/$fix"), 'core: nothing kept from a refused download');
    // a download from anywhere but the Lou repo's releases is never fetched
    $fake->answers[$api] = ['status' => 200, 'body' => $releases("https://example.com/lou-$fix.zip")];
    check(!(new CoreUpdates(LOU_DESKTOP_BUNDLED, $updatesDir, $fake, $keys['public']))->check()['newer'], 'core: only downloads from the Lou releases on GitHub');

    $fake->answers[$api] = ['status' => 200, 'body' => $releases($fixUrl)];
    $fake->answers[$fixUrl] = ['status' => 200, 'body' => (string) file_get_contents($zipFix)];
    $u = (new CoreUpdates(LOU_DESKTOP_BUNDLED, $updatesDir, $fake, $keys['public']))->update();
    $picked = CoreUpdates::pick(LOU_DESKTOP_BUNDLED, $updatesDir);
    check($u['to'] === $fix && $picked['source'] === 'updated' && $picked['version'] === $fix, 'core: a verified update is used from then on');
    check(!(new CoreUpdates(LOU_DESKTOP_BUNDLED, $updatesDir, $fake, $keys['public']))->check()['newer'], 'core: up to date after updating');
    // an app update that brings a newer bundled Lou of another line wins over the download
    file_put_contents("$updatesDir/current.json", json_encode(['version' => '0.0.1']));
    check(CoreUpdates::pick(LOU_DESKTOP_BUNDLED, $updatesDir)['source'] === 'bundled', 'core: a broken or older choice falls back to the bundled Lou');
    file_put_contents("$updatesDir/current.json", json_encode(['version' => $fix]));
    check(CoreUpdates::sameLine('0.12.1', '0.12.9') && !CoreUpdates::sameLine('0.12.1', '0.13.0'), 'core: same line = same major.minor');

    // the app's CLI runs on the downloaded Lou, and sites opened with it get its plugins and a fresh build
    putenv("LOU_DESKTOP_UPDATES=$updatesDir");
    $r = $cli('core');
    check(($r['version'] ?? '') === $fix && ($r['source'] ?? '') === 'updated', 'core: the CLI reports the downloaded Lou ' . ($r['error'] ?? ''));
    $o = $cli('open', "$tmp/Imported.lou", $rw);
    check(($o['ok'] ?? false) && ($o['lou'] ?? '') === $fix, 'core: a site opens with the downloaded Lou ' . ($o['error'] ?? ''));
    check(in_array('forms 9.9.9', $o['plugins'] ?? [], true) && $o['built'] === true, 'core: older plugins are updated and the site rebuilt');
    $o = $cli('open', "$tmp/Imported.lou", $rw);
    check(($o['plugins'] ?? null) === [] && $o['built'] === false, 'core: no rebuild the next time');
    $n = $cli('new', "$tmp/From release.lou");
    check(($n['ok'] ?? false) && is_file("$tmp/From release.lou"), 'core: new site from the downloaded Lou\'s starter ' . ($n['error'] ?? ''));
    putenv('LOU_DESKTOP_UPDATES');

    // a site from a server names the official plugins it needs only by using them: they are switched on when it opens
    $cli('new', "$tmp/Plugins.lou");
    $pw = "$tmp/plugins-work";
    SiteFile::open("$tmp/Plugins.lou", $pw);
    $t = (glob("$pw/site/templates/layout.php") ?: glob("$pw/site/templates/*.php"))[0];
    file_put_contents($t, "<?php if (false) { \$v->lightbox->gallery(); } ?>\n" . file_get_contents($t));
    $cfg = json_decode((string) file_get_contents("$pw/site/config.json"), true);
    $cfg['forms']['upload'] = ['fields' => ['doc' => 'file|max:1'], 'actions' => [['type' => 'store']]];
    file_put_contents("$pw/site/config.json", json_encode($cfg));
    SiteFile::save($pw, "$tmp/Plugins.lou");
    Files::removeDir($pw);
    $o = $cli('open', "$tmp/Plugins.lou", $pw);
    check(($o['ok'] ?? false) && ($o['built'] ?? false), 'plugins: a site that uses Lightbox and Form uploads opens ' . ($o['error'] ?? ''));
    $on = array_keys(array_filter(\Lou\Plugin\Plugins::of((new WorkingCopy($pw))->app())->state(), static fn (array $p): bool => ($p['enabled'] ?? false) === true));
    check(array_diff(['lightbox', 'form-uploads', 'forms'], $on) === [] && !in_array('admin-bar', $on, true), 'plugins: those it uses, and what they need, are on: ' . implode(', ', $on));
    $o = $cli('open', "$tmp/Plugins.lou", $pw);
    check(($o['ok'] ?? false) && ($o['plugins'] ?? null) === [] && $o['built'] === false, 'plugins: nothing to do the next time');

    // new sites start from one of Lou's starter sites
    $n = $cli('new', "$tmp/My blog.lou", 'blog');
    check(($n['ok'] ?? false), 'new: a blog ' . ($n['error'] ?? ''));
    $o = $cli('open', "$tmp/My blog.lou", "$tmp/work-blog");
    check(($o['ok'] ?? false) && str_contains(json_encode($o), 'Small notes'), 'new: the blog opens ' . json_encode($o));
    $n = $cli('new', "$tmp/Nothing.lou", '../../site');
    check(!($n['ok'] ?? true) && !is_file("$tmp/Nothing.lou"), 'new: only starters Lou comes with');

    // ---------------------------------------------------------------- the local server, as the app runs it
    $port = (static function (): int {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    })();
    $key = bin2hex(random_bytes(32));
    $viewKey = bin2hex(random_bytes(32));
    $t = hrtime(true);
    Files::ensureDir("$work/var/desktop-docroot");
    $mcpKey = bin2hex(random_bytes(32));
    $env = getenv() + ['LOU_DESKTOP_SITE' => $work, 'LOU_DESKTOP_KEY' => $key, 'LOU_DESKTOP_VIEW_KEY' => $viewKey, 'LOU_DESKTOP_MCP_KEY' => $mcpKey,
        'LOU_DESKTOP_PORT' => (string) $port, 'LOU_DESKTOP_CORE' => LOU_DESKTOP_CORE, 'LOU_DESKTOP_DATA' => "$tmp/appdata-window"];
    $ini = php_ini_loaded_file() === false ? ['-n'] : [];
    $proc = proc_open(array_merge([PHP_BINARY], $ini, ['-d', 'display_errors=0', '-S', "127.0.0.1:$port", '-t', "$work/var/desktop-docroot", dirname(__DIR__) . '/router.php']),
        [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, $work, $env);
    $up = false;
    for ($i = 0; $i < 300 && !$up; $i++) {
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 0.2);
        $up = $c !== false;
        $up ? fclose($c) : usleep(20_000);
    }
    $timings['server_start_ms'] = ms($t);
    check($up, 'server: starts');

    /** @return array{status: int, headers: array<string, string>, cookies: array<string, string>, body: string, ms: int} */
    $http = static function (string $method, string $path, array $headers = [], string $body = '') use ($port): array {
        $t = hrtime(true);
        $s = stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 10);
        $headers += ['Host' => "127.0.0.1:$port", 'Connection' => 'close'];
        if ($body !== '') {
            $headers += ['Content-Type' => 'application/x-www-form-urlencoded', 'Content-Length' => (string) strlen($body)];
        }
        $req = "$method $path HTTP/1.1\r\n";
        foreach ($headers as $k => $v) {
            $req .= "$k: $v\r\n";
        }
        fwrite($s, "$req\r\n$body");
        $raw = stream_get_contents($s);
        fclose($s);
        [$head, $content] = explode("\r\n\r\n", (string) $raw, 2) + [1 => ''];
        $lines = explode("\r\n", $head);
        $status = (int) (explode(' ', $lines[0])[1] ?? 0);
        $h = [];
        $cookies = [];
        foreach (array_slice($lines, 1) as $l) {
            [$k, $v] = array_map('trim', explode(':', $l, 2)) + [1 => ''];
            $h[strtolower($k)] = $v;
            if (strtolower($k) === 'set-cookie' && preg_match('/^([^=]+)=([^;]*)/', $v, $m)) {
                $cookies[$m[1]] = $m[2];
            }
        }
        return ['status' => $status, 'headers' => $h, 'cookies' => $cookies, 'body' => $content, 'ms' => ms($t)];
    };

    $admin = $info['admin'];
    check($http('GET', $admin)['status'] === 403, 'server: refuses a request without the key');
    check($http('GET', "$admin?" . Gate::PARAM . "=$key", ['Host' => "evil.example:$port"])['status'] === 403, 'server: refuses another Host');
    $first = $http('GET', "$admin?" . Gate::PARAM . "=$key");
    check($first['status'] === 303 && isset($first['cookies'][Gate::COOKIE]), 'server: the key becomes a cookie');
    $jar = [Gate::COOKIE => $first['cookies'][Gate::COOKIE] ?? ''];
    $cookie = static function () use (&$jar): array {
        return ['Cookie' => implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($jar), $jar))];
    };

    $dash = $http('GET', $admin, $cookie());
    $jar += $dash['cookies'];
    $timings['admin_first_ms'] = $dash['ms'];
    check($dash['status'] === 200 && !str_contains($dash['body'], 'name="password"') && !str_contains($dash['body'], 'r=logout'), 'server: admin opens signed in, no login form, no log out');
    check(str_contains((string) file_get_contents("$work/.env.php"), "'profile' => 'desktop'"), 'open: the working copy is in the desktop profile');
    check(((static fn (string $f): mixed => require $f)("$work/.env.php"))['app_plugins'] === ['publish'], 'open: Publish is named as part of the app');
    check($http('GET', "$admin?r=users", $cookie())['status'] === 404 && $http('GET', "$admin?r=maintenance", $cookie())['status'] === 404, 'server: no server-only screens');
    check(glob("$work/public/*/*.php") === [] && glob("$work/public/*.php") === [], 'build: no PHP in the local build');
    $pages = $http('GET', "$admin?r=pages", $cookie());
    $timings['admin_pages_ms'] = $pages['ms'];
    check($pages['status'] === 200, 'server: Pages screen');
    $home = $http('GET', '/', $cookie());
    check($home['status'] === 200 && str_contains($home['headers']['content-type'] ?? '', 'text/html'), 'server: serves the local build');
    check($http('GET', '/' . trim((string) (new WorkingCopy($work))->app()->config['endpoint_dir'], '/') . '/mcp.php', $cookie())['status'] === 404, 'server: no MCP endpoint');
    check($http('GET', '/../site/config.php', $cookie())['status'] === 404, 'server: no way out of public/');
    check($http('GET', '/nope/', $cookie())['status'] === 404, 'server: missing page is a 404');
    // "Open the site in your browser": the view key shows the site, never the admin
    $v = $http('GET', '/?' . Gate::VIEW_PARAM . "=$viewKey");
    check($v['status'] === 303 && isset($v['cookies'][Gate::VIEW_COOKIE]), 'server: the view key becomes a view cookie');
    $viewer = ['Cookie' => Gate::VIEW_COOKIE . '=' . ($v['cookies'][Gate::VIEW_COOKIE] ?? '')];
    check($http('GET', '/', $viewer)['status'] === 200, 'server: a browser with the view cookie sees the site');
    $va = $http('GET', $admin, $viewer);
    check($va['status'] === 403 && !str_contains($va['body'], '<form'), 'server: but not the admin');

    // a rebuild of the local site from the dashboard, a real POST through Lou's CSRF check
    preg_match('/data-csrf="([^"]+)"/', $dash['body'], $m);
    check(isset($m[1]), 'server: the admin has a CSRF token');
    $before = filemtime("$work/public/index.html");
    sleep(1);
    $rebuild = $http('POST', "$admin?r=rebuild", $cookie() + ['Origin' => "http://127.0.0.1:$port"], '_csrf=' . rawurlencode($m[1] ?? ''));
    $timings['admin_rebuild_ms'] = $rebuild['ms'];
    clearstatcache();
    check(in_array($rebuild['status'], [200, 303], true) && filemtime("$work/public/index.html") > $before, 'server: Rebuild from the dashboard builds the site');
    $noCsrf = $http('POST', "$admin?r=rebuild", $cookie(), '_csrf=wrong');
    check($noCsrf['status'] >= 400, 'server: Lou\'s CSRF check still applies');

    // the Publish screen (Lou Desktop's local plugin) and a publish started from it
    check(str_contains($dash['body'], '<span>Publish</span>') && !str_contains($dash['body'], 'Publish to the web') && !str_contains($dash['body'], '<span>Review</span>'), 'publish: one item in the admin menu');
    check(str_ends_with($http('GET', "$admin?r=publish", $cookie())['headers']['location'] ?? '', '?r=review'), 'publish: its old address leads to it');
    $pub = $http('GET', "$admin?r=review", $cookie());
    check($pub['status'] === 200 && str_contains($pub['body'], 'Put it online') && str_contains($pub['body'], 'Add a place to publish to'), 'publish: the screen opens (got ' . $pub['status'] . ': '
        . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style|nav)\b.*?</\1>#s', '', $pub['body'])))), 0, 400) . ')');
    if ($pub['status'] !== 200) {
        // the problem log holds the exception behind a 500
        foreach (glob("$work/var/logs/*") ?: [] as $f) {
            fwrite(STDERR, "--- $f\n" . substr((string) file_get_contents($f), -4000) . "\n");
        }
    }
    $kh = $http('GET', "$admin?r=keep-history", $cookie());
    check($kh['status'] === 200 && str_contains($kh['body'], 'Save the history with the site'), 'history: the switch has its page');
    check($http('POST', "$admin?r=keep-history", $cookie() + ['Origin' => "http://127.0.0.1:$port"], '_csrf=' . rawurlencode($m[1] ?? '') . '&on=1')['status'] === 303 && \LouDesktop\SiteState::load($work)->keepHistory, 'history: and the page turns it on');
    \LouDesktop\SiteState::keepHistory($work, false);
    $folderForm = $http('GET', "$admin?r=publish-target&type=folder", $cookie())['body'];
    check(str_contains($folderForm, 'data-desktop-pick="folder" data-for="s_path" hidden'), 'publish: the folder field has a Browse button (shown by the app)');
    check(str_contains($http('GET', "$admin?r=publish-target&type=zip", $cookie())['body'], 'data-desktop-pick="zip"'), 'publish: the zip field has a save-as Browse button');
    $csrfTok = rawurlencode($m[1] ?? '');
    $origin = ['Origin' => "http://127.0.0.1:$port"];
    // the page's own list of places from here on, not what the tests above left (with real servers, some of those are behind)
    foreach (array_keys((new \LouDesktop\Deploy\Targets($work))->all()) as $old) {
        (new \LouDesktop\Deploy\Targets($work))->delete($old, Secrets::forSite($work));
    }
    $webOut = "$tmp/published-from-admin";
    $save = $http('POST', "$admin?r=publish-target", $cookie() + $origin, "_csrf=$csrfTok&type=folder&name=Web&s_path=" . rawurlencode($webOut));
    check($save['status'] === 303, 'publish: a target is saved from the form ' . $save['status']);
    $tid = '';
    foreach ((new \LouDesktop\Deploy\Targets($work))->all() as $tg) {
        if ($tg['name'] === 'Web') {
            $tid = $tg['id'];
        }
    }
    $run = $http('POST', "$admin?r=publish-run", $cookie() + $origin, "_csrf=$csrfTok&id=$tid");
    check($run['status'] === 303 && str_contains($run['headers']['location'] ?? '', 'publish-status'), 'publish: Publish starts it and shows the progress');
    $state = '';
    for ($i = 0; $i < 300 && !in_array($state, ['done', 'failed', 'stopped'], true); $i++) {
        usleep(100_000);
        $state = (string) ((new \LouDesktop\Deploy\Status($work))->read()['state'] ?? '');
    }
    check($state === 'done' && is_file("$webOut/index.html"), 'publish: the background publish finishes ' . json_encode((new \LouDesktop\Deploy\Status($work))->read()));
    $progress = $http('GET', "$admin?r=publish-status", $cookie());
    check($progress['status'] === 200 && str_contains($progress['body'], 'Published to Web'), 'publish: the status page says how it went');
    unlink("$webOut/index.html");
    $page = static fn (): string => $http('GET', "$admin?r=review", $cookie())['body'];
    $body = $page();
    check(str_contains($body, 'Publish everything') && str_contains($body, 'Up to date') && preg_match('/ disabled>Nothing to publish<\/button>/', $body) === 1, 'publish: nothing to send right after a publish');
    $deployTargets = new \LouDesktop\Deploy\Targets($work);
    $deployTargets->saveManifest($tid, array_slice($deployTargets->manifest($tid)['files'], 1), true);
    $body = $page();
    check(str_contains($body, '1 file behind<') && preg_match('/data-changes="0"[^>]*>Publish<\/button>/', $body) === 1 && !str_contains($body, 'data-nothing="Nothing to publish" disabled'), 'publish: a place that is behind can be sent what it misses');
    $http('POST', "$admin?r=publish-target", $cookie() + $origin, "_csrf=$csrfTok&type=github&name=Pages&s_repo=acme%2Fsite&s_token=t");
    $body = $page();
    check(preg_match('#<p><a href="(https://[^"]+/)" target="_blank" rel="noopener">[^<]+</a></p>#', $body) === 1, 'publish: a GitHub Pages place says which address the site has');
    $gh = array_values(array_filter($deployTargets->all(), static fn (array $t): bool => $t['name'] === 'Pages'))[0]['id'];
    $deployTargets->delete($gh, Secrets::forSite($work));

    // one button: the change goes live here first, then to every ticked place, and to no other
    $save2 = static fn (string $name) => $http('POST', "$admin?r=publish-target", $cookie() + $origin, "_csrf=$csrfTok&type=folder&name=$name&s_path=" . rawurlencode("$tmp/published-$name"));
    $save2('Second');
    $save2('Unticked');
    $ids = array_column($deployTargets->all(), 'id', 'name');
    $http('POST', "$admin?r=custom-css", $cookie() + $origin, "_csrf=$csrfTok&css=" . rawurlencode("body { color: #333; }\n"));
    $body = $page();
    check(str_contains($body, '>Publish 1 change</button>') && str_contains($body, 'Preview the whole site') && substr_count($body, 'name="places[]"') === count($ids), 'publish: the changes and the places on one page');
    preg_match('/name="draft_rev" value="([^"]+)"/', $body, $dr);
    $wait = static function () use ($work): array {
        for ($i = 0, $s = []; $i < 300; $i++) {
            usleep(100_000);
            $s = (new \LouDesktop\Deploy\Status($work))->read() ?? [];
            if (!in_array($s['state'] ?? '', ['', 'running'], true)) {
                break;
            }
        }
        return $s;
    };
    $go = $http('POST', "$admin?r=publish", $cookie() + $origin, "_csrf=$csrfTok&draft=1&draft_rev={$dr[1]}&places[]={$ids['Web']}&places[]={$ids['Second']}");
    while (preg_match('/r=job&job=([0-9a-f-]+)/', html_entity_decode($go['body'] . ($go['headers']['location'] ?? '')), $job) === 1) {   // a slow machine: the build goes on step by step
        $http('POST', "$admin?r=job-step", $cookie() + $origin, "_csrf=$csrfTok&job=$job[1]");
        $go = $http('GET', "$admin?r=job&job=$job[1]", $cookie());
    }
    check(str_ends_with($go['headers']['location'] ?? '', '?r=publish-status'), 'publish: the button leads to the progress ' . $go['status']);
    $s = $wait();
    check(($s['state'] ?? '') === 'done' && array_column($s['places'] ?? [], 'name') === ['Web', 'Second'], 'publish: both ticked places got it ' . json_encode($s));
    check(is_file("$webOut/custom.css") && is_file("$tmp/published-Second/custom.css") && is_file("$tmp/published-Second/index.html") && is_file("$work/site/custom.css"), 'publish: with the change, here too');
    check(!is_dir("$tmp/published-Unticked"), 'publish: a place without a tick gets nothing');
    $body = $http('GET', "$admin?r=publish-status", $cookie())['body'];
    check(str_contains($body, 'Published to Web.') && str_contains($body, 'Published to Second.'), 'publish: the result names each place');
    $body = $page();
    check(str_contains($body, 'No new changes') && !preg_match('/value="' . $ids['Unticked'] . '"[^>]* checked/', $body) && preg_match('/value="' . $ids['Second'] . '"[^>]* checked/', $body) === 1, 'publish: the ticks are remembered');
    check(str_contains($body, ' disabled>Nothing to publish</button>'), 'publish: an unticked place alone is no reason to publish');
    // no changes, a place that is behind: only that place is sent
    $build = file_get_contents("$work/var/live.json");
    $go = $http('POST', "$admin?r=publish", $cookie() + $origin, "_csrf=$csrfTok&places[]={$ids['Web']}&places[]={$ids['Unticked']}");
    $s = $wait();
    check(str_ends_with($go['headers']['location'] ?? '', '?r=publish-status') && ($s['name'] ?? '') === 'Unticked' && is_file("$tmp/published-Unticked/custom.css"), 'publish: a ticked place that is behind catches up, the others are left alone');
    check(file_get_contents("$work/var/live.json") === $build, 'publish: without building the site again');
    $go = $http('POST', "$admin?r=publish", $cookie() + $origin, "_csrf=$csrfTok");
    check(str_ends_with($go['headers']['location'] ?? '', '?r=review') && str_contains($page(), 'No place was ticked'), 'publish: nothing ticked, nothing sent');
    $css = $http('GET', '/_lou-desktop/publish.css', $cookie());
    check($css['status'] === 200 && str_contains($css['body'], '.pub-place'), 'publish: its stylesheet is served');
    $js = $http('GET', '/_lou-desktop/publish.js', $cookie());
    check($js['status'] === 200 && str_starts_with($js['headers']['content-type'] ?? '', 'text/javascript') && str_contains($js['body'], 'publish-status'), 'publish: its script is served');
    $http('POST', "$admin?r=publish-run", $cookie() + $origin, "_csrf=$csrfTok&id=$tid&all=1");
    for ($i = 0, $state = ''; $i < 300 && !in_array($state, ['done', 'failed', 'stopped'], true); $i++) {
        usleep(100_000);
        $state = (string) ((new \LouDesktop\Deploy\Status($work))->read()['state'] ?? '');
    }
    check($state === 'done' && is_file("$webOut/index.html"), 'publish: Publish everything puts back a deleted file');
    $st = new \LouDesktop\Deploy\Status($work);
    // the lock is let go right after "done" is written, not after deleting the temporary build
    for ($i = 0; $i < 20 && !($locked = $st->lock()); $i++) {
        usleep(10_000);
    }
    check($locked, 'publish: the next one can start as soon as one is done');
    foreach ([[['step' => 'start'], '0%', 'Building the site'], [['step' => 'build', 'done' => 5, 'total' => 10], '25%', '5 of 10 pages'], [['step' => 'send', 'done' => 5, 'total' => 10, 'name' => 'Web'], '75%', 'Sending to Web: 5 of 10'],
        [['step' => 'send', 'built' => true, 'part' => 1, 'parts' => 2, 'done' => 5, 'total' => 10, 'name' => 'Web'], '75%', 'Sending to Web: 5 of 10']] as [$s, $pc, $label]) {
        $st->write(['state' => 'running'] + $s);
        $body = $http('GET', "$admin?r=publish-status", $cookie())['body'];
        check(str_contains($body, ">$pc</span>") && str_contains($body, $label) && str_contains($body, 'r=publish-cancel'), "publish: the bar at $pc, with Cancel");
    }
    $http('POST', "$admin?r=publish-cancel", $cookie() + $origin, "_csrf=$csrfTok");
    check($st->cancelled(), 'publish: Cancel asks the running publish to stop');
    $body = $http('GET', "$admin?r=publish-status", $cookie())['body'];
    check(!str_contains($body, 'r=publish-cancel') && str_contains($body, 'Stopping'), 'publish: the page says it is stopping');
    $st->forgetCancel();
    $st->write(['state' => 'done', 'name' => 'Web', 'sent' => 1, 'removed' => 0, 'unchanged' => 0]);
    $st->unlock();

    // ---------------------------------------------------------------- assistants: `lou-desktop mcp` (stdio) → the window's server
    $mcpCall = static fn (array $headers, string $body = '{"tool":"describe_site","arguments":{},"client":"Test"}') => $http('POST', Gate::MCP_PATH, $headers + ['Content-Type' => 'application/json', 'Content-Length' => (string) strlen($body)], $body);
    check($mcpCall([])['status'] === 403, 'mcp: the server refuses a call without the MCP key');
    check($mcpCall([Gate::MCP_HEADER => $key])['status'] === 403, 'mcp: the window\'s own key is not the MCP key');
    check($mcpCall([Gate::MCP_HEADER => $mcpKey, 'Origin' => "http://127.0.0.1:$port"])['status'] === 403, 'mcp: never from a browser (Origin)');
    check($mcpCall([Gate::MCP_HEADER => $mcpKey, 'Host' => "evil.example:$port"])['status'] === 403, 'mcp: never with another Host');
    check($http('GET', Gate::MCP_PATH, [Gate::MCP_HEADER => $mcpKey])['status'] === 403, 'mcp: POST only');
    $direct = json_decode($mcpCall([Gate::MCP_HEADER => $mcpKey])['body'], true);
    check(($direct['ok'] ?? false) && str_contains((string) json_encode($direct['result'] ?? ''), 'templates'), 'mcp: the server runs Lou\'s tool ' . substr((string) json_encode($direct), 0, 200));

    $dataDir = "$tmp/app-data";
    Files::ensureDir($dataDir);
    $siteId = (string) ($info['id'] ?? 'site-id');
    $register = static fn (array $sites) => file_put_contents("$dataDir/" . \LouDesktop\Mcp\OpenSites::FILE, json_encode(['sites' => $sites]));
    $stdio = new \LouDesktop\Mcp\Stdio(new \LouDesktop\Mcp\OpenSites($dataDir), 60);
    $text = static fn (?array $r): string => (string) ($r['result']['content'][0]['text'] ?? '');
    $tool = static fn (string $name, array $args = [], int $id = 3): ?array => $stdio->message(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $init = $stdio->message(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'clientInfo' => ['name' => 'claude-ai', 'title' => 'Claude']]]);
    check(($init['result']['serverInfo']['name'] ?? '') === 'lou-desktop' && ($init['result']['protocolVersion'] ?? '') === '2025-06-18', 'mcp: initialize');
    check($stdio->message(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null, 'mcp: notifications get no answer');
    $names = array_column($stdio->message(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])['result']['tools'] ?? [], 'name');
    check(in_array('describe_site', $names, true) && in_array('write_site_file', $names, true) && in_array('use_site', $names, true), 'mcp: Lou\'s tools and the site pickers are listed');
    $r = $tool('describe_site');
    check(($r['result']['isError'] ?? false) === true && str_contains($text($r), 'No site is open'), 'mcp: with no site open, the assistant is told to ask for one');
    $register([['id' => $siteId, 'name' => 'Test site', 'file' => "$tmp/x.lou", 'port' => $port, 'mcp_key' => $mcpKey, 'focused' => 2],
        ['id' => 'other', 'name' => 'Other site', 'file' => "$tmp/y.lou", 'port' => $port, 'mcp_key' => 'wrong-key-' . str_repeat('x', 40), 'focused' => 1]]);
    $r = $tool('describe_site');
    check(($r['result']['isError'] ?? true) === false && str_contains($text($r), 'several sites are open') && str_contains($text($r), 'Test site'), 'mcp: the site in front is used, and the assistant hears there are more');
    $r = $tool('write_site_file', ['path' => 'content/strings/mcp-test.json', 'content' => '{"x": "y"}']);
    check(($r['result']['isError'] ?? true) === false, 'mcp: a write goes through ' . $text($r));
    check(is_dir("$work/var/drafts") && glob("$work/var/drafts/llm-claude-*") !== [], 'mcp: into the assistant\'s own draft, named after the client');
    check(!is_file("$work/site/content/strings/mcp-test.json"), 'mcp: nothing changes on the site before Review');
    check(str_contains($text($tool('list_open_sites')), 'Test site (you are working on this one)'), 'mcp: list_open_sites names the site in use');
    $r = $tool('use_site', ['name' => 'Nope']);
    check(($r['result']['isError'] ?? false) === true && str_contains($text($r), 'Other site'), 'mcp: use_site with an unknown name lists the open ones');
    check(str_contains($text($tool('use_site', ['name' => 'other site'])), 'Working on "Other site"'), 'mcp: use_site picks another site');
    $r = $tool('describe_site');
    check(($r['result']['isError'] ?? false) === true && str_contains($text($r), 'refused'), 'mcp: a wrong key is refused by that site\'s server');
    $register([]);
    $r = $tool('describe_site');
    check(($r['result']['isError'] ?? false) === true && str_contains($text($r), 'was closed'), 'mcp: a closed site is reported, not swapped for another');
    $r = $stdio->message(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'nope']);
    check(($r['error']['code'] ?? 0) === -32601, 'mcp: unknown methods are JSON-RPC errors');

    // the command the assistant app starts, over real stdin/stdout
    $register([['id' => $siteId, 'name' => 'Test site', 'file' => "$tmp/x.lou", 'port' => $port, 'mcp_key' => $mcpKey, 'focused' => 1]]);
    $p = proc_open(array_merge([PHP_BINARY], $ini, [dirname(__DIR__) . '/desktop.php', 'mcp']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "$tmp/mcp.log", 'a']], $pipes, $tmp,
        getenv() + ['LOU_DESKTOP_DATA' => $dataDir, 'LOU_DESKTOP_CORE' => LOU_DESKTOP_CORE]);
    fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'clientInfo' => ['name' => 'test']]]) . "\n"
        . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) . "\n"
        . json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'read_site_file', 'arguments' => ['path' => 'config.json']]]) . "\n");
    fclose($pipes[0]);
    $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($pipes[1]))));
    fclose($pipes[1]);
    proc_close($p);
    $last = json_decode((string) end($lines), true);
    check(count($lines) === 2 && ($last['id'] ?? null) === 2 && str_contains($text($last), 'base_url'), 'mcp: desktop.php mcp answers over stdio ' . substr(implode(' ', $lines), 0, 300) . (string) @file_get_contents("$tmp/mcp.log"));

    \LouDesktop\Mcp\Addon::write('C:\\Program Files\\Lou Desktop\\lou-desktop.exe', '1.2.3', "$tmp/addon dir/Lou Desktop.mcpb");
    $z = new ZipArchive();
    $z->open("$tmp/addon dir/Lou Desktop.mcpb");
    $man = json_decode((string) $z->getFromName('manifest.json'), true);
    check($z->numFiles === 3 && $man['version'] === '1.2.3' && $z->locateName($man['server']['entry_point']) !== false && $z->locateName($man['icon']) !== false
        && $man['server']['mcp_config']['args'][1] === 'C:\\Program Files\\Lou Desktop\\lou-desktop.exe', 'mcp: the add-on for Claude Desktop starts this program');
    $z->close();

    proc_terminate($proc);
    proc_close($proc);

    // ---------------------------------------------------------------- save, reopen, export
    foreach (glob("$work/site/content/strings/*.json") ?: [] as $f) {
        $strings = json_decode((string) file_get_contents($f), true);
        $strings['desktop_test'] = 'saved';
        file_put_contents($f, json_encode($strings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
    $t = hrtime(true);
    SiteFile::save($work, $file);
    $timings['save_ms'] = ms($t);
    Files::removeDir($work . '/site');
    $t = hrtime(true);
    SiteFile::open($file, $work);
    (new WorkingCopy($work))->prepare();
    $timings['open_again_ms'] = ms($t);
    check(str_contains((string) file_get_contents("$work/site/content/strings/en.json"), 'desktop_test'), 'save: changes survive save and reopen');
    check(SiteState::load($work)->id === $id, 'save: the site id travels with the file');

    $out = "$tmp/export.zip";
    $r = Export::zip(new WorkingCopy($work), $out);
    $timings['export_build_ms'] = $r['build_ms'];
    $timings['export_zip_ms'] = $r['zip_ms'];
    $z = new ZipArchive();
    $z->open($out);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = (string) $z->getNameIndex($i);
    }
    $z->close();
    check(in_array('index.html', $names, true) && in_array('404.html', $names, true), 'export: has the pages');
    check(array_filter($names, static fn ($n) => str_ends_with($n, '.php') || str_ends_with($n, '.htaccess')) === [], 'export: no PHP or .htaccess files');
    $endpoint = trim((string) (new WorkingCopy($work))->app()->config['endpoint_dir'], '/');
    check(array_filter($names, static fn ($n) => str_starts_with($n, "$endpoint/admin") || str_starts_with($n, "$endpoint/p/")) === [], 'export: no admin files or previews');
    check(!is_dir("$work/var/desktop-export-x") && glob("$work/var/desktop-export-*") === [], 'export: temp build removed');

    // ---------------------------------------------------------------- release files (the release job, php/release.php)
    $log = "# Changelog\n\n## Unreleased\n\n- Next thing\n\n## 0.2.0\n\n### New\n\n- Netlify\n\n## 0.1.0\n\n- First\n";
    check(ReleaseFiles::notes($log, '0.2.0') === "### New\n\n- Netlify\n" && ReleaseFiles::notes($log, '0.1.0') === "- First\n", 'release: the notes are the version\'s changelog section');
    check(ReleaseFiles::notes($log, '0.3.0') === null && ReleaseFiles::notes($log, '0.1') === null, 'release: no section, no release');
    $rel = "$tmp/release";
    Files::ensureDir($rel);
    foreach (ReleaseFiles::UPDATES as $ending) {
        file_put_contents("$rel/Lou-Desktop_0.2.0$ending", "app$ending");
        file_put_contents("$rel/Lou-Desktop_0.2.0$ending.sig", "sig$ending\n");
    }
    file_put_contents("$rel/Lou-Desktop_0.2.0_macos-arm64.dmg", 'dmg');
    throws(static fn () => ReleaseFiles::make($rel, '0.2.0', 'n', '2026-12-19T00:00:00Z', 'x.exe'), 'release: refuses without the portable zip');
    file_put_contents("$rel/Lou-Desktop_0.2.0_windows-x64-portable.zip", 'zip');
    $made = ReleaseFiles::make($rel, '0.2.0', "### New\n\n- Netlify\n", '2026-12-19T00:00:00Z', 'Lou Desktop.exe');
    $latest = json_decode($made['latest.json'], true);
    check($latest['version'] === '0.2.0' && count($latest['platforms']) === 4 && $latest['platforms']['darwin-aarch64']['signature'] === 'sig_macos-arm64.app.tar.gz'
        && $latest['platforms']['windows-x86_64']['url'] === 'https://github.com/Lou-CMS/Lou-Desktop/releases/download/v0.2.0/Lou-Desktop_0.2.0_windows-x64-setup.exe', 'release: latest.json names every platform\'s update file and signature');
    $scoop = json_decode($made['lou-desktop.json'], true);
    check($scoop['architecture']['64bit']['hash'] === hash('sha256', 'zip') && $scoop['shortcuts'][0][0] === 'Lou Desktop.exe'
        && str_contains($scoop['autoupdate']['architecture']['64bit']['url'], 'v$version/Lou-Desktop_$version_windows-x64-portable.zip'), 'release: the Scoop manifest points at the portable zip');
    check(str_contains($made['SHA256SUMS'], hash('sha256', 'dmg') . '  Lou-Desktop_0.2.0_macos-arm64.dmg') && str_contains($made['SHA256SUMS'], hash('sha256', $made['latest.json']) . '  latest.json')
        && !str_contains($made['SHA256SUMS'], 'SHA256SUMS'), 'release: SHA256SUMS covers every file');
    unlink("$rel/Lou-Desktop_0.2.0_linux-x64.AppImage.sig");
    throws(static fn () => ReleaseFiles::make($rel, '0.2.0', 'n', '2026-12-19T00:00:00Z', 'x.exe'), 'release: refuses when an update signature is missing');
    $conf = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/src-tauri/tauri.conf.json'), true);
    preg_match('/^version = "(.+)"/m', (string) file_get_contents(dirname(__DIR__, 2) . '/src-tauri/Cargo.toml'), $cv);
    $pubkey = (string) $conf['plugins']['updater']['pubkey'];
    check($conf['version'] === ($cv[1] ?? '') && ($pubkey === '' || str_starts_with((string) base64_decode($pubkey), 'untrusted comment: minisign public key: ')), 'release: one version in tauri.conf.json and Cargo.toml; the updater key is a minisign public key (or not set yet)');
    $mime = (string) @file_get_contents(dirname(__DIR__, 2) . '/src-tauri/' . ($conf['bundle']['linux']['deb']['files']['/usr/share/mime/packages/lou-desktop.xml'] ?? '-'));
    check(str_contains($mime, 'type="' . $conf['bundle']['fileAssociations'][0]['mimeType'] . '"') && str_contains($mime, 'pattern="*.lou"'), 'the .deb tells Linux what a .lou file is, so a double click opens it');
    require_once dirname(__DIR__) . '/UpdaterKey.php';
    $uk = UpdaterKey::generate('test password 123');
    $opened = UpdaterKey::open($uk['private'], 'test password 123');
    check(strlen($opened['secret']) === 64 && str_contains((string) base64_decode($uk['public']), $opened['public']), 'release: the updater key tool makes a key pair that opens with its password');
    throws(static fn () => UpdaterKey::open($uk['private'], 'wrong'), 'release: and not with another password');
    check(ReleaseFiles::notes((string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md'), 'Unreleased') !== null || ReleaseFiles::notes((string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md'), $conf['version']) !== null, 'release: CHANGELOG.md has an Unreleased or a version section');

    // ---------------------------------------------------------------- static files
    $sf = new StaticFiles("$work/public");
    check($sf->resolve('/') !== null && str_ends_with((string) $sf->resolve('/'), '/index.html'), 'static: folder → index.html');
    check($sf->resolve('/%2e%2e/site/config.php') === null, 'static: encoded .. stays inside');
    check(StaticFiles::type('a.WOFF2') === 'font/woff2', 'static: content types');

    // ---------------------------------------------------------------- build speed on a bigger site (--bench=N pages)
    $bench = 0;
    foreach ($argv as $a) {
        if (preg_match('/^--bench=(\d+)$/', $a, $bm)) {
            $bench = (int) $bm[1];
        }
    }
    if ($bench > 0) {
        $big = "$tmp/big";
        SiteFile::open($file, $big);
        foreach (glob("$big/site/content/pages/about/*.json") ?: [] as $src) {
            $page = json_decode((string) file_get_contents($src), true);
            for ($i = 1; $i <= $bench; $i++) {
                $copy = $page;
                $copy['slug'] = $page['slug'] . "-$i";
                $copy['title'] = $page['title'] . " $i";
                unset($copy['menu_label']);
                $copy['fields']['body'] = str_repeat($page['fields']['body'] ?? '<p>Text</p>', 20);
                Files::ensureDir("$big/site/content/pages/bench-$i");
                file_put_contents("$big/site/content/pages/bench-$i/" . basename($src), json_encode($copy, JSON_UNESCAPED_UNICODE));
            }
        }
        $r = Export::zip(new WorkingCopy($big), "$tmp/big.zip");
        $timings['bench_pages'] = $r['pages'];
        $timings['bench_build_ms'] = $r['build_ms'];
        $timings['bench_zip_ms'] = $r['zip_ms'];
        $timings['bench_zip_bytes'] = $r['bytes'];
        $t = hrtime(true);
        SiteFile::save($big, "$tmp/big.lou");
        $timings['bench_save_ms'] = ms($t);
        check($r['pages'] >= $bench, 'bench: every page built');
    }
} finally {
    Files::removeDir($tmp);
}

echo "$passed passed, $failed failed\n";
if (in_array('--json', $argv, true)) {
    echo json_encode(['php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'arch' => php_uname('m'), 'timings' => $timings]) . "\n";
}
exit($failed === 0 ? 0 : 1);
