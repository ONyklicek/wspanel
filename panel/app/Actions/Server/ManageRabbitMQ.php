<?php

namespace App\Actions\Server;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use Illuminate\Support\Facades\Cache;

/**
 * RabbitMQ: one broker on this server (a module), and per site a virtual host
 * of its own with a user that may use only it, the credentials written into
 * the site's .env.
 */
class ManageRabbitMQ
{
    /** A site's limits on the broker. */
    public const MAX_CONNECTIONS = 50;

    public const MAX_QUEUES = 200;

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, running?: bool, version?: string, sites?: int} */
    public function status(): array
    {
        return Cache::remember('rabbitmq.status', 30, fn () => rescue(fn () => $this->agent->call('rabbitmq.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(): AgentTask
    {
        Cache::forget('rabbitmq.status');

        return AgentTasks::start($this->agent->call('rabbitmq.install'), 'rabbitmq.install', [
            'title' => __('Instalace RabbitMQ'),
            'done' => __('RabbitMQ nainstalován'),
            'body' => __('Web ho zapne v Nastavení → Fronty (RabbitMQ).'),
        ], self::class.'@changed', key: 'rabbitmq');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('rabbitmq.status');

        return AgentTasks::start($this->agent->call('rabbitmq.uninstall'), 'rabbitmq.uninstall', [
            'title' => __('Odinstalace RabbitMQ'),
            'done' => __('RabbitMQ odinstalován'),
        ], self::class.'@changed', key: 'rabbitmq');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('rabbitmq.status');
    }

    /**
     * The site's virtual host on or off; its credentials go into its .env.
     *
     * @throws AgentException
     */
    public function set(Site $site, bool $enabled): void
    {
        $this->agent->call('site.rabbitmq', ['domain' => $site->domain, 'enabled' => $enabled,
            'max_connections' => self::MAX_CONNECTIONS, 'max_queues' => self::MAX_QUEUES]);
        $site->update(['rabbitmq' => $enabled]);
        Cache::forget('rabbitmq.status');
    }

    /**
     * @return array{enabled: bool, vhost?: string, queues: list<array{name: string, messages: int, unacked: int, consumers: int, memory: int}>}
     *
     * @throws AgentException
     */
    public function siteStatus(Site $site): array
    {
        return $this->agent->call('site.rabbitmq_status', ['domain' => $site->domain]);
    }
}
