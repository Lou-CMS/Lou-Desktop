<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * GitLab Pages, through GitLab's REST API (no Git needed): the site's files go into the public/ folder of a
 * repository with commits, and a small .gitlab-ci.yml makes GitLab publish that folder (GitLab Pages always comes
 * from a CI job). Works with gitlab.com and with a GitLab of your own.
 *
 * Files already in the repository with the same contents are skipped (the comparison uses Git's own file ids), so a
 * publish that stopped halfway carries on cleanly. A big publish is split into several commits; only the last one
 * starts the Pages job. The token is a project access token with the api scope and the Maintainer role (pushing to
 * the default branch needs it).
 */
final class GitLabPagesTransport implements CommitsAtClose
{
    public const DEFAULT_URL = 'https://gitlab.com';
    public const FOLDER = 'public';
    public const CI_FILE = '.gitlab-ci.yml';
    public const CI_MARK = '# Written by Lou Desktop';
    private const COMMIT_BYTES = 30 * 1024 * 1024;

    private readonly HostApi $api;
    private string $branchName = '';
    private ?string $startBranch = null;
    private bool $branchExists = false;
    private bool $headSkippedCi = false;
    /** @var array<string, string> repository path => Git blob id */
    private array $existing = [];
    private ?string $ciFile = null;
    /** @var list<array<string, string>> */
    private array $actions = [];
    private int $bytes = 0;
    private int $commits = 0;
    private bool $opened = false;

    public function __construct(
        HttpClient $http,
        private readonly string $url,
        private readonly string $project,
        private readonly string $branch,
        private readonly string $token,
        ?\Closure $sleep = null,
    ) {
        $this->api = new HostApi($http, 'GitLab', sleep: $sleep);
    }

    public static function check(string $url, string $project, string $branch): ?string
    {
        if ($url !== '' && !preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~-]+)*/?$#', $url)) {
            return 'Give the GitLab address as https://gitlab.example.com, or leave it empty for gitlab.com.';
        }
        if (!preg_match('#^([A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)+|\d+)$#', $project)) {
            return 'Give the project as group/name, for example acme/example-site.';
        }
        if ($branch !== '' && !preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
            return 'That is not a branch name.';
        }
        return null;
    }

    /** The .gitlab-ci.yml Lou Desktop writes: one job that publishes public/ from the branch. */
    public static function ciFile(string $branch): string
    {
        return self::CI_MARK . ": publishes the site in public/ with GitLab Pages.\n"
            . "# Lou Desktop keeps this file up to date while the line above is here. Remove that line to keep your own version.\n"
            . "pages:\n  stage: deploy\n  image: alpine:latest\n  script:\n    - echo \"The site is in public/\"\n"
            . "  artifacts:\n    paths:\n      - public\n  rules:\n    - if: \$CI_COMMIT_BRANCH == " . json_encode($branch) . "\n";
    }

    /** Git's id for a file's contents (what GitLab lists for each file). */
    public static function blobId(string $contents): string
    {
        return sha1('blob ' . strlen($contents) . "\0" . $contents);
    }

    public function open(): void
    {
        $project = $this->call('GET', '', null, [200, 404]);
        if ($project['status'] === 404) {
            throw new DeployException("GitLab has no project {$this->project} that this token can see. Create the project on GitLab first.");
        }
        $default = is_string($project['json']['default_branch'] ?? null) ? $project['json']['default_branch'] : '';
        $this->branchName = $this->branch !== '' ? $this->branch : ($default !== '' ? $default : 'main');
        $branch = $this->call('GET', '/repository/branches/' . rawurlencode($this->branchName), null, [200, 404]);
        $this->branchExists = $branch['status'] === 200;
        $this->startBranch = !$this->branchExists && $default !== '' && $default !== $this->branchName ? $default : null;
        $this->headSkippedCi = $this->branchExists && str_contains((string) ($branch['json']['commit']['message'] ?? ''), '[ci skip]');
        if ($this->branchExists) {
            $this->existing = $this->tree();
            $ci = $this->call('GET', '/repository/files/' . rawurlencode(self::CI_FILE) . '/raw?ref=' . rawurlencode($this->branchName), null, [200, 404], raw: true);
            $this->ciFile = $ci['status'] === 200 ? $ci['body'] : null;
        }
        $this->opened = true;
    }

    public function put(string $rel, string $localFile): void
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        $contents = (string) file_get_contents($localFile);
        $path = self::FOLDER . '/' . $rel;
        if (($this->existing[$path] ?? null) === self::blobId($contents)) {
            return;   // already there (an earlier publish that stopped halfway)
        }
        $this->add(['action' => isset($this->existing[$path]) ? 'update' : 'create', 'file_path' => $path,
            'content' => base64_encode($contents), 'encoding' => 'base64'], strlen($contents));
        $this->existing[$path] = self::blobId($contents);
    }

    public function delete(string $rel): void
    {
        $path = self::FOLDER . '/' . $rel;
        if (isset($this->existing[$path])) {
            $this->add(['action' => 'delete', 'file_path' => $path], 0);
            unset($this->existing[$path]);
        }
    }

    public function close(): void
    {
        if (!$this->opened) {
            return;
        }
        $ci = self::ciFile($this->branchName);
        if ($this->ciFile === null || (str_starts_with($this->ciFile, self::CI_MARK) && $this->ciFile !== $ci)) {
            $this->actions[] = ['action' => $this->ciFile === null ? 'create' : 'update', 'file_path' => self::CI_FILE, 'content' => $ci];
        }
        if ($this->actions !== []) {
            $this->commit(false);
        } elseif ($this->commits > 0 || $this->headSkippedCi) {
            // the files went in with commits that don't start the Pages job: start it now
            $this->call('POST', '/pipeline?ref=' . rawurlencode($this->branchName), null, [200, 201]);
        }
        $this->opened = false;
    }

    public function abort(): void
    {
        $this->actions = [];
        $this->opened = false;
    }

    public function full(): bool
    {
        return false;
    }

    /** @param array<string, string> $action */
    private function add(array $action, int $size): void
    {
        if ($this->actions !== [] && ($this->bytes + $size > self::COMMIT_BYTES || count($this->actions) >= 1000)) {
            $this->commit(true);
        }
        $this->actions[] = $action;
        $this->bytes += $size;
    }

    private function commit(bool $more): void
    {
        $body = ['branch' => $this->branchName, 'commit_message' => 'Published with Lou Desktop' . ($more ? ' (part ' . ($this->commits + 1) . ') [ci skip]' : ''),
            'actions' => $this->actions];
        if (!$this->branchExists && $this->startBranch !== null) {
            $body['start_branch'] = $this->startBranch;
        }
        $this->call('POST', '/repository/commits', $body, [200, 201]);
        $this->branchExists = true;
        $this->commits++;
        $this->actions = [];
        $this->bytes = 0;
    }

    /** @return array<string, string> files under public/ on the branch, path => blob id */
    private function tree(): array
    {
        $out = [];
        for ($page = 1; ; $page++) {
            $res = $this->call('GET', '/repository/tree?' . http_build_query(['path' => self::FOLDER, 'recursive' => 'true',
                'ref' => $this->branchName, 'per_page' => 100, 'page' => $page]), null, [200, 404]);
            $items = $res['status'] === 200 && array_is_list($res['json']) ? $res['json'] : [];
            foreach ($items as $item) {
                if (is_array($item) && ($item['type'] ?? '') === 'blob' && is_string($item['path'] ?? null) && is_string($item['id'] ?? null)) {
                    $out[$item['path']] = $item['id'];
                }
            }
            if (count($items) < 100) {
                return $out;
            }
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<int> $ok
     * @return array{status: int, json: array<mixed>, body: string}
     */
    private function call(string $method, string $path, ?array $body, array $ok, bool $raw = false): array
    {
        $base = rtrim($this->url !== '' ? $this->url : self::DEFAULT_URL, '/');
        $res = $this->api->call($method, "$base/api/v4/projects/" . rawurlencode($this->project) . $path,
            ['PRIVATE-TOKEN' => $this->token, 'Content-Type' => 'application/json', 'Accept' => $raw ? '*/*' : 'application/json'],
            $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_SLASHES));
        if (!in_array($res['status'], $ok, true)) {
            $json = is_array($res['json']) ? $res['json'] : [];
            $msg = $json['message'] ?? $json['error'] ?? "HTTP {$res['status']}";
            $msg = is_string($msg) ? $msg : (string) json_encode($msg, JSON_UNESCAPED_SLASHES);
            throw new DeployException(match ($res['status']) {
                401 => 'GitLab did not accept the token (expired or mistyped?).',
                403 => "GitLab refused: $msg. The token needs the api scope and the Maintainer role on {$this->project}.",
                default => "GitLab refused: $msg.",
            });
        }
        return ['status' => $res['status'], 'json' => is_array($res['json']) ? $res['json'] : [], 'body' => $res['body']];
    }
}
