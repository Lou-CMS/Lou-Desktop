<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * GitHub Pages, through GitHub's REST API (no Git needed): one publish is one commit on the Pages branch (gh-pages
 * unless set otherwise), made from the previous tree plus the changes. The token needs "Contents: read and write" on
 * that one repository (a fine-grained token).
 *
 * GitHub allows about 80 writes a minute and 500 an hour, so files travel together where they can: text files are
 * written into the tree itself, up to a hundred in one request. Only pictures and other binary files need a request
 * each (a blob), several at a time. Files GitHub has already are skipped, by Git's own file ids: those on the branch,
 * and pictures an earlier publish sent before it stopped.
 *
 * The branch gets a .nojekyll file (else GitHub's Jekyll would drop folders starting with "_", such as Lou's _lou/)
 * and, when the target has a domain of its own, a CNAME file with it. Without one there is no CNAME: GitHub would send
 * every visitor of owner.github.io/repository/ to that domain.
 */
final class GitHubPagesTransport implements CommitsAtClose
{
    public const API = 'https://api.github.com';

    private const TREE_FILES = 100;
    private const TREE_BYTES = 1024 * 1024;
    private const BLOBS = 12;
    private const BLOB_BYTES = 12 * 1024 * 1024;
    private const TRIES = 4;
    private const LONGEST_WAIT = 120;

    private ?string $head = null;
    private ?string $tree = null;
    /** @var array<string, string>|null path => Git id of the files on the branch; null when GitHub can't list them all */
    private ?array $existing = [];
    /** @var list<array{path: string, mode: string, type: string, sha?: ?string, content?: string}> */
    private array $changes = [];
    private int $bytes = 0;
    private bool $changed = false;
    /** @var array<string, array{file: string, sha: string}> path => a binary file still to send */
    private array $binary = [];
    private int $binaryBytes = 0;
    private \Closure $sleep;
    private bool $opened = false;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $repo,
        private readonly string $branch,
        private readonly string $token,
        private readonly string $domain = '',
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $s): void {
            usleep((int) ($s * 1_000_000));
        };
    }

    public static function check(string $repo, string $branch, string $domain = ''): ?string
    {
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            return 'Give the repository as owner/name, for example acme/example-site.';
        }
        if ($branch !== '' && !preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
            return 'That is not a branch name.';
        }
        if ($domain !== '' && (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/i', $domain) || str_ends_with($domain, '.github.io'))) {
            return 'Give a domain of your own without a path, for example www.example.com, or leave it empty.';
        }
        return null;
    }

    public function open(): void
    {
        $repo = $this->api('GET', "/repos/$this->repo", null, [200, 401, 403, 404]);
        if ($repo['status'] === 401) {
            throw new DeployException('GitHub did not accept the token (expired or mistyped?).');
        }
        if ($repo['status'] !== 200) {
            throw new DeployException("GitHub has no repository {$this->repo} that this token can see.");
        }
        if (!(($repo['json']['permissions']['push'] ?? true))) {
            throw new DeployException("The token can read {$this->repo} but not write to it: give it Contents read and write.");
        }
        $ref = $this->ref($this->branch);
        if ($ref['status'] === 409) {
            $this->firstCommit((string) ($repo['json']['default_branch'] ?? 'main'));
            $ref = $this->ref($this->branch);
        }
        $this->head = $ref['status'] === 200 ? (string) ($ref['json']['object']['sha'] ?? '') : null;
        [$this->tree, $this->existing] = [null, []];
        if ($this->head !== null) {
            $commit = $this->api('GET', "/repos/$this->repo/git/commits/$this->head", null, [200]);
            $this->tree = (string) $commit['json']['tree']['sha'];
            $list = $this->api('GET', "/repos/$this->repo/git/trees/$this->tree?recursive=1", null, [200])['json'];
            if (($list['truncated'] ?? false) === true) {
                $this->existing = null;
            } else {
                foreach ($list['tree'] ?? [] as $f) {
                    if (($f['type'] ?? '') === 'blob') {
                        $this->existing[(string) $f['path']] = (string) $f['sha'];
                    }
                }
            }
        }
        $this->opened = true;
    }

    /** @return array{status: int, json: array<string, mixed>} 404: no such branch, 409: the repository has no commit at all */
    private function ref(string $branch): array
    {
        return $this->api('GET', "/repos/$this->repo/git/ref/heads/$branch", null, [200, 404, 409]);
    }

    /**
     * A new repository without a single file: GitHub takes no blobs, trees or commits for it until it has a first
     * commit, and only the contents API can make that one (on the default branch).
     */
    private function firstCommit(string $default): void
    {
        [$file, $text] = $this->branch === $default ? ['.nojekyll', "\n"]
            : ['README.md', "This repository holds a website published with Lou Desktop. The site is on the `$this->branch` branch.\n"];
        $this->api('PUT', "/repos/$this->repo/contents/$file", ['message' => 'First commit, by Lou Desktop', 'content' => base64_encode($text)], [201]);
        for ($i = 0; $i < 5 && $this->ref($default)['status'] !== 200; $i++) {   // it can take GitHub a moment
            ($this->sleep)(0.5);
        }
    }

    public function put(string $rel, string $localFile): void
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        $contents = (string) file_get_contents($localFile);
        $sha = GitLabPagesTransport::blobId($contents);
        if (($this->existing[$rel] ?? null) === $sha) {
            return;
        }
        if (strlen($contents) <= self::TREE_BYTES && !str_contains($contents, "\0") && mb_check_encoding($contents, 'UTF-8')) {
            $this->text($rel, $contents);
            return;
        }
        if ($this->binary !== [] && $this->binaryBytes + strlen($contents) > self::BLOB_BYTES) {
            $this->sendBinary();
        }
        $this->binary[$rel] = ['file' => $localFile, 'sha' => $sha];
        $this->binaryBytes += strlen($contents);
        if (count($this->binary) >= self::BLOBS) {
            $this->sendBinary();
        }
    }

    private function text(string $rel, string $contents): void
    {
        if ($this->bytes + strlen($contents) > self::TREE_BYTES) {
            $this->sendTree();
        }
        $this->change(['path' => $rel, 'mode' => '100644', 'type' => 'blob', 'content' => $contents]);
        $this->bytes += strlen($contents);
    }

    /** @param array{path: string, mode: string, type: string, sha?: ?string, content?: string} $change */
    private function change(array $change): void
    {
        $this->changes[] = $change;
        if (count($this->changes) >= self::TREE_FILES) {
            $this->sendTree();
        }
    }

    /** Pictures and other binary files, several at a time; first a look at which ones GitHub has already. */
    private function sendBinary(): void
    {
        $blobs = "/repos/$this->repo/git/blobs";
        $files = $this->binary;
        [$this->binary, $this->binaryBytes] = [[], 0];
        $shas = array_values(array_unique(array_column($files, 'sha')));
        $there = $this->calls(array_map(static fn (string $sha): array => ['HEAD', "$blobs/$sha", null], $shas), [200, 404]);
        $missing = [];
        foreach ($shas as $i => $sha) {
            if ($there[$i]['status'] !== 200) {
                $missing[$sha] = true;
            }
        }
        $posts = [];
        foreach ($files as $f) {
            if (isset($missing[$f['sha']])) {
                unset($missing[$f['sha']]);
                $posts[] = ['POST', $blobs, ['content' => base64_encode((string) file_get_contents($f['file'])), 'encoding' => 'base64']];
            }
        }
        $this->calls($posts, [201]);
        foreach ($files as $rel => $f) {
            $this->change(['path' => $rel, 'mode' => '100644', 'type' => 'blob', 'sha' => $f['sha']]);
        }
    }

    /** The changes so far, on top of the last tree. Nothing shows on the branch before the commit. */
    private function sendTree(): void
    {
        if ($this->changes === []) {
            return;
        }
        $tree = $this->api('POST', "/repos/$this->repo/git/trees", ($this->tree !== null ? ['base_tree' => $this->tree] : []) + ['tree' => $this->changes], [201]);
        $this->tree = (string) $tree['json']['sha'];
        $this->changed = true;
        [$this->changes, $this->bytes] = [[], 0];
    }

    public function delete(string $rel): void
    {
        if ($this->head !== null && ($this->existing === null || isset($this->existing[$rel]))) {   // GitHub refuses to remove what isn't there
            $this->change(['path' => $rel, 'mode' => '100644', 'type' => 'blob', 'sha' => null]);
        }
    }

    public function close(): void
    {
        if (!$this->opened) {
            return;
        }
        $extra = [['.nojekyll', '']];
        if ($this->domain !== '') {
            $extra[] = ['CNAME', $this->domain . "\n"];
        } elseif (isset($this->existing['CNAME'])) {
            $this->delete('CNAME');
        }
        $this->sendBinary();
        foreach ($extra as [$path, $content]) {
            if (($this->existing[$path] ?? null) !== GitLabPagesTransport::blobId($content)) {
                $this->text($path, $content);
            }
        }
        $this->sendTree();
        if ($this->head !== null && !$this->changed) {
            $this->abort();   // the branch has exactly this already
            return;
        }
        $commit = $this->api('POST', "/repos/$this->repo/git/commits", [
            'message' => 'Published with Lou Desktop',
            'tree' => (string) $this->tree,
            'parents' => $this->head !== null ? [$this->head] : [],
        ], [201]);
        $sha = (string) $commit['json']['sha'];
        if ($this->head !== null) {
            $res = $this->api('PATCH', "/repos/$this->repo/git/refs/heads/" . $this->branch, ['sha' => $sha, 'force' => false], [200, 422]);
            if ($res['status'] === 422) {
                throw new DeployException("The {$this->branch} branch changed on GitHub while publishing. Publish again.");
            }
        } else {
            $this->api('POST', "/repos/$this->repo/git/refs", ['ref' => 'refs/heads/' . $this->branch, 'sha' => $sha], [201]);
        }
        $this->abort();
    }

    public function abort(): void
    {
        [$this->changes, $this->bytes, $this->binary, $this->binaryBytes] = [[], 0, [], 0];
        [$this->tree, $this->existing, $this->changed] = [null, [], false];
        $this->opened = false;
    }

    public function full(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<int> $ok
     * @return array{status: int, json: array<string, mixed>}
     */
    private function api(string $method, string $path, ?array $body, array $ok): array
    {
        return $this->calls([[$method, $path, $body]], $ok)[0];
    }

    /**
     * Several requests at once, where the client can. A busy or impatient GitHub is asked again after a pause.
     * @param list<array{0: string, 1: string, 2: array<string, mixed>|null}> $calls
     * @param list<int> $ok
     * @return list<array{status: int, json: array<string, mixed>}>
     */
    private function calls(array $calls, array $ok): array
    {
        $todo = [];
        foreach ($calls as $i => [$method, $path, $body]) {
            $todo[$i] = [$method, self::API . $path, [
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer ' . $this->token,
                'X-GitHub-Api-Version' => '2022-11-28',
                'Content-Type' => 'application/json',
            ], $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
        $out = [];
        for ($try = 1; $todo !== []; $try++) {
            try {
                $answers = $this->http instanceof ParallelHttp ? $this->http->all(array_values($todo))
                    : array_map(fn (array $r): array => $this->http->request(...$r), array_values($todo));
            } catch (\Throwable) {
                if ($try < self::TRIES) {
                    ($this->sleep)(2 ** $try);
                    continue;
                }
                throw new DeployException('Cannot reach GitHub. Check the internet connection.');
            }
            $wait = 0;
            foreach (array_combine(array_keys($todo), $answers) as $i => $res) {
                $json = json_decode($res['body'], true);
                $json = is_array($json) ? $json : [];
                $slow = $res['status'] === 429 || ($res['status'] === 403 && (isset($res['retryAfter']) || stripos((string) ($json['message'] ?? ''), 'rate limit') !== false));
                if (in_array($res['status'], $ok, true)) {
                    $out[$i] = ['status' => $res['status'], 'json' => $json];
                    unset($todo[$i]);
                } elseif ($slow) {
                    $wait = max($wait, $res['retryAfter'] ?? 60);
                    if ($try >= self::TRIES || $wait > self::LONGEST_WAIT) {
                        throw new DeployException('GitHub asks for a break: too many files in a short time. Publish again in an hour; pictures that arrived are not sent again.');
                    }
                } elseif (in_array($res['status'], [500, 502, 503, 504], true) && $try < self::TRIES) {
                    $wait = max($wait, 2 ** $try);
                } else {
                    throw new DeployException($this->refusal($res['status'], $json));
                }
            }
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** @param array<string, mixed> $json */
    private function refusal(int $status, array $json): string
    {
        $msg = is_string($json['message'] ?? null) ? rtrim($json['message'], '.') : "HTTP $status";
        return match ($status) {
            401 => 'GitHub did not accept the token (expired or mistyped?).',
            403, 404 => "GitHub refused: $msg. Does the token have Contents read and write on {$this->repo}?",
            default => "GitHub refused: $msg.",
        };
    }
}
