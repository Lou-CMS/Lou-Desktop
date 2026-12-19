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
use LouDesktop\Deploy\Deployer;
use LouDesktop\Deploy\DeployException;
use LouDesktop\Deploy\FolderTransport;
use LouDesktop\Deploy\Transport;
use LouDesktop\Export;
use LouDesktop\Files;
use LouDesktop\Gate;
use LouDesktop\Secrets;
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
    check($gate->check('127.0.0.1:4000', '/x', [], [Gate::COOKIE => 'nope'])['status'] === 403, 'gate: wrong cookie is refused');
    check($gate->check('127.0.0.1:4000', '/x', [], [Gate::COOKIE => $key]) === null, 'gate: right cookie passes');
    check($gate->check('localhost:4000', '/x', [], [Gate::COOKIE => $key])['status'] === 403, 'gate: other Host (DNS rebinding) is refused');
    check($gate->check('127.0.0.1:4001', '/x', [], [Gate::COOKIE => $key])['status'] === 403, 'gate: other port is refused');
    $r = $gate->check('127.0.0.1:4000', '/a', [Gate::PARAM => $key, 'r' => 'pages'], []);
    check($r['status'] === 303 && $r['headers']['Location'] === '/a?r=pages', 'gate: key in the address sets the cookie and redirects without it');
    check(str_contains($r['headers']['Set-Cookie'], 'HttpOnly') && str_contains($r['headers']['Set-Cookie'], 'SameSite=Strict'), 'gate: cookie is HttpOnly + Strict');
    check($gate->check('127.0.0.1:4000', '/a', [Gate::PARAM => 'wrong'], [])['status'] === 403, 'gate: wrong key in the address is refused');
    throws(static fn () => new Gate('short', 1), 'gate: short key is refused');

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
    check(is_file("$work/site/config.php") && is_file("$work/public/index.html"), 'open: unpacks and builds');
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
    check(is_file("$tmp/work2/site/config.php") && !is_file("$tmp/work2/README.md"), 'open: finds site/ one folder down, ignores the rest');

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
    foreach (['a/b.html', 'index.html'] as $p) {
        check(Deployer::safeRel($p), "deploy: safe path $p");
    }
    foreach (['../x', 'a/../../x', '/etc/x', 'C:/x', 'a\\b', ''] as $p) {
        check(!Deployer::safeRel($p), 'deploy: refuses ' . json_encode($p));
    }
    $targets->delete($zid, $sec);
    check($targets->get($zid) === null && $targets->manifest($zid) === null && is_file("$tmp/site-export.zip"), 'deploy: removing a target deletes nothing where it published');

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
    check(in_array('site/config.php', $names, true) && in_array('.lou/site.json', $names, true), 'import: site/ and a new .lou/');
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

    // ---------------------------------------------------------------- the local server, as the app runs it
    $port = (static function (): int {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    })();
    $key = bin2hex(random_bytes(32));
    $t = hrtime(true);
    Files::ensureDir("$work/var/desktop-docroot");
    $env = getenv() + ['LOU_DESKTOP_SITE' => $work, 'LOU_DESKTOP_KEY' => $key, 'LOU_DESKTOP_PORT' => (string) $port, 'LOU_DESKTOP_CORE' => LOU_DESKTOP_CORE];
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
    check(str_contains($dash['body'], 'r=publish'), 'publish: in the admin menu');
    $pub = $http('GET', "$admin?r=publish", $cookie());
    check($pub['status'] === 200 && str_contains($pub['body'], 'Publish to the web'), 'publish: the screen opens');
    $csrfTok = rawurlencode($m[1] ?? '');
    $origin = ['Origin' => "http://127.0.0.1:$port"];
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
