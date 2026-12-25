<?php

declare(strict_types=1);

namespace LouLocal\Publish;

use Lou\Http\Response;
use Lou\Plugin\AdminContext;
use LouDesktop\Deploy\DeployException;
use LouDesktop\Deploy\Launcher;
use LouDesktop\Deploy\LocalFiles;
use LouDesktop\Deploy\Status;
use LouDesktop\Deploy\Targets;
use LouDesktop\Secrets;
use LouDesktop\SiteHistory;
use LouDesktop\SiteState;

/** Publish: the targets of this site, publishing to one, and how it went. */
final class AdminPages
{
    public function __construct(private readonly AdminContext $a)
    {
    }

    public function rGetPublish(): Response
    {
        $work = $this->work();
        $targets = new Targets($work);
        $app = $this->a->app();
        $all = $targets->all();
        $local = new LocalFiles($app);
        $files = $all === [] ? null : $local->hashes();
        $list = [];
        foreach ($all as $id => $t) {
            $manifest = $targets->manifest($id);
            $list[] = $t + ['manifest' => $manifest, 'address' => Targets::address($t, $app), 'changes' => $files === null ? null : array_sum(LocalFiles::changes($local->forTarget($files, $t), $manifest['files'] ?? []))];
        }
        return $this->a->page($this->a->tr('Publish to the web'), 'publish', [
            'targets' => $list, 'status' => (new Status($work))->read(),
            'baseUrl' => (string) ($app->config['base_url'] ?? ''), 'baseUrlReal' => $app->baseUrlConfigured(),
        ]);
    }

    public function rGetPublishTarget(): Response
    {
        $id = (string) ($this->a->req->query['id'] ?? '');
        $target = $id !== '' ? (new Targets($this->work()))->get($id) : null;
        $type = $target['type'] ?? (string) ($this->a->req->query['type'] ?? '');
        if (!isset(Targets::TYPES[$type])) {
            return $this->a->done('publish', $this->a->tr('Choose what to publish to.'));
        }
        $secretsSaved = [];
        foreach (Targets::TYPES[$type]['settings'] as $field => $def) {
            if ($def[1] === 'secret' && $target !== null) {
                $secretsSaved[$field] = Targets::secret($target, $field, $this->secrets()) !== null;
            }
        }
        return $this->a->page($target ? $this->a->tr('Change {name}', ['name' => $target['name']]) : $this->a->tr('New target'), 'target', [
            'target' => $target, 'type' => $type, 'def' => Targets::TYPES[$type], 'secretsSaved' => $secretsSaved,
            'error' => null, 'input' => [],
        ]);
    }

    public function rPostPublishTarget(): Response
    {
        $req = $this->a->req;
        $id = (string) $req->input('id');
        $type = (string) $req->input('type');
        $input = [];
        foreach (Targets::TYPES[$type]['settings'] ?? [] as $field => $def) {
            $input[$field] = (string) $req->input("s_$field");
        }
        try {
            (new Targets($this->work()))->save($id !== '' ? $id : null, $type, (string) $req->input('name'), $input, $this->secrets());
        } catch (DeployException $e) {
            $target = $id !== '' ? (new Targets($this->work()))->get($id) : null;
            return $this->a->page($this->a->tr('New target'), 'target', [
                'target' => $target, 'type' => $type, 'def' => Targets::TYPES[$type] ?? ['label' => '', 'settings' => []],
                'secretsSaved' => [], 'error' => $e->getMessage(),
                'input' => ['name' => (string) $req->input('name')] + array_filter($input, static fn (string $f): bool => (Targets::TYPES[$type]['settings'][$f][1] ?? '') !== 'secret', ARRAY_FILTER_USE_KEY),
            ], 422);
        }
        return $this->a->done('publish', $this->a->tr('Saved.'));
    }

    public function rPostPublishTargetDelete(): Response
    {
        (new Targets($this->work()))->delete((string) $this->a->req->input('id'), $this->secrets());
        return $this->a->done('publish', $this->a->tr('Removed. Nothing was deleted where it published to.'));
    }

    public function rPostPublishRun(): Response
    {
        $id = (string) $this->a->req->input('id');
        if ((new Targets($this->work()))->get($id) === null) {
            return $this->a->done('publish', $this->a->tr('That target no longer exists.'));
        }
        try {
            if ($this->a->req->input('all') === '1' && !(new Status($this->work()))->running()) {
                (new Targets($this->work()))->resend($id);   // "Publish everything"
            }
            Launcher::start($this->work(), $id);
        } catch (DeployException $e) {
            return $this->a->done('publish', $e->getMessage());
        }
        return $this->a->done('publish-status', '');
    }

    /** "This is my server" after a publish stopped to ask (state "ask"): remember its key and publish. */
    public function rPostPublishTrust(): Response
    {
        $s = (new Status($this->work()))->read() ?? [];
        $id = (string) $this->a->req->input('id');
        // the key comes from the question that was asked, and only while it is still that question
        if (($s['state'] ?? '') !== 'ask' || ($s['target'] ?? null) !== $id || !hash_equals((string) ($s['key'] ?? ''), (string) $this->a->req->input('key'))) {
            return $this->a->done('publish', $this->a->tr('Something changed meanwhile. Publish again.'));
        }
        (new Targets($this->work()))->remember($id, (string) $s['setting'], (string) $s['key']);
        return $this->rPostPublishRun();
    }

    /** Cancel on the progress page. The deploy stops before its next file. */
    public function rPostPublishCancel(): Response
    {
        $status = new Status($this->work());
        if (($status->read()['state'] ?? '') === 'running') {
            $status->cancel();
        }
        // no message: it would push Cancel down until the page's first refresh, just when someone reaches for it
        return $this->a->done('publish-status', '');
    }

    public function rGetPublishStatus(): Response
    {
        $status = new Status($this->work());
        return $this->a->page($this->a->tr('Publishing'), 'status', ['status' => $status->read(), 'stopping' => $status->cancelled()]);
    }

    /** File → Keep history with the site… */
    public function rGetKeepHistory(): Response
    {
        return $this->a->page($this->a->tr('Keep history with the site'), 'keep-history', [
            'on' => SiteState::load($this->work())->keepHistory, 'size' => (new SiteHistory($this->work()))->size(),
        ]);
    }

    public function rPostKeepHistory(): Response
    {
        $on = $this->a->req->input('on') === '1';
        SiteState::keepHistory($this->work(), $on);
        return $this->a->done('keep-history', $on ? $this->a->tr('The history goes with the site from the next save.') : $this->a->tr('The history stays on this computer. The next save takes it out of the site\'s file.'));
    }

    private function work(): string
    {
        return $this->a->app()->root;
    }

    private function secrets(): Secrets
    {
        return Secrets::forSite($this->work());
    }
}
