<?php

declare(strict_types=1);

namespace LouLocal\Publish;

use Lou\LouException;
use Lou\Plugin\AdminContext;
use LouDesktop\Deploy\DeployException;
use LouDesktop\Deploy\Launcher;
use LouDesktop\Deploy\LocalFiles;
use LouDesktop\Deploy\Status;
use LouDesktop\Deploy\Targets;

/** The places on Lou's Publish page: the list with its button, which are ticked, and sending the site to them. */
final class Places
{
    private readonly string $work;
    private readonly Targets $targets;

    public function __construct(private readonly AdminContext $a)
    {
        $this->work = $a->app()->root;
        $this->targets = new Targets($this->work);
    }

    /** @param int $changes how many changes are not published yet; $ready: whether they can be */
    public function view(int $changes, bool $ready): string
    {
        $status = (new Status($this->work))->read();
        return $this->a->render('places', ['places' => $this->all(), 'changes' => $changes, 'ready' => $ready, 'status' => $status]);
    }

    /** The places ticked in this request, remembered for the next publish. @return list<string> */
    public function ticked(): array
    {
        if ((new Status($this->work))->running()) {
            throw new LouException($this->a->tr('The site is still being sent. Publish again when that is done.'));
        }
        $ids = array_values(array_intersect(array_keys($this->targets->all()), (array) ($this->a->req->post['places'] ?? [])));
        $this->targets->tick($ids);
        return $ids;
    }

    /**
     * This computer's copy has the changes: send it to the ticked places that lack something.
     * @param list<string> $ids
     * @return array{query: string, message: string}
     */
    public function send(array $ids): array
    {
        $all = $this->all();
        $behind = array_values(array_filter($ids, static fn (string $id): bool => isset($all[$id]) && $all[$id]['behind'] !== 0));
        if ($behind === []) {
            return ['query' => 'r=review', 'message' => match (true) {
                $ids !== []  => $this->a->tr('The ticked places have everything already.'),
                $all === []  => $this->a->tr('This computer\'s copy of the site is up to date. Add a place to put it online.'),
                default      => $this->a->tr('This computer\'s copy of the site is up to date. No place was ticked, so nothing was sent.'),
            }];
        }
        try {
            Launcher::start($this->work, ...$behind);
        } catch (DeployException $e) {
            return ['query' => 'r=review', 'message' => $e->getMessage()];
        }
        return ['query' => 'r=publish-status', 'message' => ''];
    }

    /**
     * Every place, with what it lacks of this computer's copy: "behind" (files; null: not known, no finished build here).
     * @return array<string, array<string, mixed>> by id
     */
    private function all(): array
    {
        $app = $this->a->app();
        $all = $this->targets->all();
        $local = new LocalFiles($app);
        $files = $all === [] ? null : $local->hashes();
        foreach ($all as $id => $t) {
            $manifest = $this->targets->manifest($id);
            $all[$id] += ['manifest' => $manifest, 'address' => Targets::address($t, $app), 'behind' => $files === null ? null
                : array_sum(LocalFiles::changes($local->forTarget($files, $t), $manifest['files'] ?? []))];
        }
        return $all;
    }
}
