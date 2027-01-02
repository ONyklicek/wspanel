<?php

namespace App\Actions\Server;

use App\Actions\Sites\ManageFiles;
use App\Models\AgentTask;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use RuntimeException;

/**
 * The files on the server's data disks (administrators only). The agent
 * decides what may be opened: never the system disk nor the folders WSPanel
 * keeps its data in, and nothing is written until it is allowed for the disk.
 */
class ManageDiskFiles
{
    public const DELETE = 'disk.file_delete';

    public function __construct(private readonly AgentClient $agent, private readonly ManageFiles $files) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    private function call(string $disk, string $action, string $path, array $more = []): array
    {
        return $this->agent->call('disk.files', ['disk' => $disk, 'action' => $action, 'path' => $path] + $more);
    }

    /**
     * @return array{entries: list<array<string, mixed>>, locked: list<string>, sites: array<string, string>, writable: bool} sites: folder => the site it is connected to
     *
     * @throws AgentException
     */
    public function list(string $disk, string $path): array
    {
        $out = $this->call($disk, 'list', $path);

        return ['entries' => $out['entries'] ?? [], 'locked' => $out['locked'] ?? [], 'sites' => (array) ($out['sites'] ?? []), 'writable' => (bool) ($out['writable'] ?? false)];
    }

    /**
     * @return array{size: int, files: int, partial: bool} partial: counting took too long, it is more
     *
     * @throws AgentException
     */
    public function size(string $disk, string $path): array
    {
        $out = $this->call($disk, 'size', $path);

        return ['size' => (int) ($out['size'] ?? 0), 'files' => (int) ($out['files'] ?? 0), 'partial' => (bool) ($out['partial'] ?? false)];
    }

    /** @throws AgentException */
    public function mkdir(string $disk, string $path): void
    {
        $this->call($disk, 'mkdir', $path);
    }

    /** @throws AgentException */
    public function move(string $disk, string $path, string $to): void
    {
        $this->call($disk, 'rename', $path, ['to' => $to]);
    }

    /** @throws AgentException|RuntimeException */
    public function upload(string $disk, string $localPath, string $path, bool $replace = false): void
    {
        $name = $this->files->handOver($localPath);
        try {
            $this->call($disk, 'upload', $path, ['upload' => $name, 'replace' => $replace]);
        } finally {
            $this->files->takeBack($name);
        }
    }

    /**
     * @return string a local file with the content (delete it after sending)
     *
     * @throws AgentException|RuntimeException
     */
    public function download(string $disk, string $path): string
    {
        return $this->files->fetched($this->call($disk, 'download', $path));
    }

    /**
     * In the background: a folder may hold very many files.
     *
     * @throws AgentException
     */
    public function delete(string $disk, string $path): AgentTask
    {
        $full = ['path' => rtrim($disk, '/').'/'.$path];

        return AgentTasks::start($this->agent->call(self::DELETE, ['disk' => $disk, 'path' => $path]), self::DELETE, [
            'title' => __('Mazání :path', $full), 'done' => __('Smazáno: :path', $full),
        ]);
    }

    /** @throws AgentException */
    public function allowWriting(string $disk, bool $on): void
    {
        $this->agent->call('disk.files_write', ['disk' => $disk, 'on' => $on]);
    }
}
