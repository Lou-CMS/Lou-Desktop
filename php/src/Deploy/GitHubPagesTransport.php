<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * GitHub Pages, through GitHub's REST API (no Git needed): every changed file becomes a blob, and one publish is one
 * commit on the Pages branch (gh-pages unless set otherwise), made from the previous tree plus the changes. The
 * token needs "Contents: read and write" on that one repository (a fine-grained token).
 *
 * The branch gets a .nojekyll file (else GitHub's Jekyll would drop folders starting with "_", such as Lou's _lou/)
 * and, for a site address of its own, a CNAME file with that host.
 */
final class GitHubPagesTransport implements CommitsAtClose
{
    public const API = 'https://api.github.com';

    private ?string $head = null;
    /** @var list<array{path: string, mode: string, type: string, sha: ?string}> */
    private array $changes = [];
    private bool $opened = false;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $repo,
        private readonly string $branch,
        private readonly string $token,
        private readonly string $siteHost = '',
    ) {
    }

    public static function check(string $repo, string $branch): ?string
    {
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            return 'Give the repository as owner/name, for example acme/example-site.';
        }
        if ($branch !== '' && !preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
            return 'That is not a branch name.';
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
            usleep(500_000);
        }
    }

    public function put(string $rel, string $localFile): void
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        $blob = $this->api('POST', "/repos/$this->repo/git/blobs", ['content' => base64_encode((string) file_get_contents($localFile)), 'encoding' => 'base64'], [201]);
        $this->changes[] = ['path' => $rel, 'mode' => '100644', 'type' => 'blob', 'sha' => (string) $blob['json']['sha']];
    }

    public function delete(string $rel): void
    {
        if ($this->head !== null) {   // on a new branch there is nothing to remove
            $this->changes[] = ['path' => $rel, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
    }

    public function close(): void
    {
        if (!$this->opened) {
            return;
        }
        $extra = [['.nojekyll', '']];
        if ($this->siteHost !== '' && !str_ends_with($this->siteHost, '.github.io')) {
            $extra[] = ['CNAME', $this->siteHost . "\n"];
        }
        $base = null;
        if ($this->head !== null) {
            $commit = $this->api('GET', "/repos/$this->repo/git/commits/$this->head", null, [200]);
            $base = (string) $commit['json']['tree']['sha'];
        }
        foreach ($extra as [$path, $content]) {
            $blob = $this->api('POST', "/repos/$this->repo/git/blobs", ['content' => base64_encode($content), 'encoding' => 'base64'], [201]);
            $this->changes[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => (string) $blob['json']['sha']];
        }
        $tree = $this->api('POST', "/repos/$this->repo/git/trees", array_filter(['base_tree' => $base, 'tree' => $this->changes], static fn ($v): bool => $v !== null), [201]);
        $commit = $this->api('POST', "/repos/$this->repo/git/commits", [
            'message' => 'Published with Lou Desktop',
            'tree' => (string) $tree['json']['sha'],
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
        $this->changes = [];
        $this->opened = false;
    }

    public function abort(): void
    {
        $this->changes = [];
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
        try {
            $res = $this->http->request($method, self::API . $path, [
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer ' . $this->token,
                'X-GitHub-Api-Version' => '2022-11-28',
                'Content-Type' => 'application/json',
            ], $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            throw new DeployException('Cannot reach GitHub. Check the internet connection.');
        }
        $json = json_decode($res['body'], true);
        if (!in_array($res['status'], $ok, true)) {
            $msg = is_array($json) && is_string($json['message'] ?? null) ? rtrim($json['message'], '.') : "HTTP {$res['status']}";
            throw new DeployException(match (true) {
                $res['status'] === 401 => 'GitHub did not accept the token (expired or mistyped?).',
                $res['status'] === 403 || $res['status'] === 404 => "GitHub refused: $msg. Does the token have Contents read and write on {$this->repo}?",
                default => "GitHub refused: $msg.",
            });
        }
        return ['status' => $res['status'], 'json' => is_array($json) ? $json : []];
    }
}
