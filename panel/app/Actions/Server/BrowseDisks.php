<?php

namespace App\Actions\Server;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/** The server's own data disks and the folders on them, for a form that picks one. */
class BrowseDisks
{
    public function __construct(
        private readonly AgentClient $agent,
    ) {}

    /**
     * @return list<array{mount: string, free: int}>
     *
     * @throws AgentException
     */
    public function disks(): array
    {
        return array_values($this->agent->call('disk.browse')['disks'] ?? []);
    }

    /**
     * @return array{path: string, disk: string, free: int, dirs: list<string>, taken: list<array{name: string, by: string}>, skipped: int, more: bool}
     *
     * @throws AgentException
     */
    public function folders(string $path): array
    {
        $out = $this->agent->call('disk.browse', ['path' => $path]);

        return ['path' => (string) ($out['path'] ?? $path), 'disk' => (string) ($out['disk'] ?? $path), 'free' => (int) ($out['free'] ?? 0),
            'dirs' => $out['dirs'] ?? [], 'taken' => $out['taken'] ?? [], 'skipped' => (int) ($out['skipped'] ?? 0), 'more' => (bool) ($out['more'] ?? false)];
    }
}
