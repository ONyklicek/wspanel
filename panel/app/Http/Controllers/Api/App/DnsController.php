<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Dns\ManageDnsZones;
use App\Actions\Dns\ManageSiteDns;
use App\Enums\DnsProvider;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\AgentTask;
use App\Models\DnsZone;
use App\Services\Agent\AgentException;
use App\Services\Dns\DnsAdvisor;
use App\Support\AgentTasks;
use App\Support\Domains;
use App\Support\RunningTasks;
use App\Wire\Dns\RecordForm;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Mobile API: DNS zones and their records (PowerDNS here, or Cloudflare). */
class DnsController
{
    use DescribesTasks;

    public function __construct(private readonly ManageDnsZones $zones) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => DnsZone::query()->orderBy('domain')->get()->map(fn (DnsZone $z) => $this->zone($z))->all(),
            'meta' => ['local' => Gate::allows('admin') && ManageSiteDns::localAvailable(), 'nameservers' => DnsAdvisor::defaultNameservers()]]);
    }

    public function store(Request $request): JsonResponse
    {
        if (is_string($request->input('domain'))) {
            $request->merge(['domain' => Domains::normalize($request->input('domain'))]);
        }
        $data = $request->validate([
            'domain' => ['required', 'string', function (string $a, mixed $v, Closure $fail) {
                if (! Domains::isValid((string) $v)) {
                    $fail(__('Neplatná doména.'));
                } elseif (DnsZone::acrossClients()->where('domain', $v)->exists()) {
                    $fail(__('Tato zóna už v panelu je.'));
                }
            }],
            'provider' => ['required', Rule::in([DnsProvider::Cloudflare->value, ...(Gate::allows('admin') && ManageSiteDns::localAvailable() ? [DnsProvider::Local->value] : [])])],
            'cloudflare_token' => ['nullable', 'required_if:provider,cloudflare', 'string', 'max:255'],
            'recommended' => ['nullable', 'boolean'],
        ]);
        $zone = $this->zones->create(['domain' => $data['domain'], 'provider' => $data['provider'], 'cloudflare_token' => $data['cloudflare_token'] ?? null, 'recommended' => false]);
        $task = ($data['recommended'] ?? false) ? $this->fill($zone) : null;

        return response()->json(['data' => $this->zone($zone) + ['task' => $task === null ? null : $this->task($task)]], 201);
    }

    /** From the panel; from this server's DNS too only when said (the domain then stops working). */
    public function destroy(Request $request, int $zone): Response
    {
        $data = $request->validate(['remove' => ['nullable', 'in:0,1']]);
        $this->zones->delete($this->find($zone), ($data['remove'] ?? '0') === '1');

        return response()->noContent();
    }

    public function recommended(int $zone): JsonResponse
    {
        return $this->started($this->fill($this->find($zone)));
    }

    public function records(int $zone): JsonResponse
    {
        $z = $this->find($zone);

        return response()->json(['data' => array_values(array_map(fn (array $s) => ['name' => $s['name'], 'type' => $s['type'], 'ttl' => $s['ttl'], 'editable' => in_array($s['type'], RecordForm::TYPES, true),
            // A TXT value without its quotes, as it is typed.
            'values' => array_map(fn (string $v) => $s['type'] === 'TXT' ? str_replace('" "', '', trim($v, '"')) : $v, array_values($s['records']))], $z->api()->rrsets($z->domain)))]);
    }

    /** All values of one name and type at once: what is not sent is gone. */
    public function setRecord(Request $request, int $zone): JsonResponse
    {
        $z = $this->find($zone);
        $data = $request->validate([
            'name' => ['present', 'nullable', 'string', 'max:253', 'regex:/^[A-Za-z0-9_*@.-]*$/D'],
            'type' => ['required', Rule::in(RecordForm::TYPES)],
            'ttl' => ['required', 'integer', 'between:60,604800'],
            'values' => ['required', 'array', 'max:50'], 'values.*' => ['required', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/'],
        ]);
        $name = RecordForm::fqdn($data['name'], $z->domain);
        $z->api()->set($z->domain, $name, $data['type'], (int) $data['ttl'], array_values($data['values']));

        return response()->json(['data' => ['name' => $name, 'type' => $data['type'], 'ttl' => (int) $data['ttl'], 'values' => array_values($data['values'])]]);
    }

    public function removeRecord(Request $request, int $zone): Response
    {
        $z = $this->find($zone);
        $data = $request->validate(['name' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9_*@.-]+$/D'], 'type' => ['required', Rule::in(RecordForm::TYPES)]]);
        $z->api()->set($z->domain, RecordForm::fqdn($data['name'], $z->domain), $data['type'], 3600, []);

        return response()->noContent();
    }

    private function fill(DnsZone $zone): AgentTask
    {
        if (RunningTasks::has('dns.recommended', $zone)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }

        return AgentTasks::queue('dns.recommended', ['title' => __('Doporučené záznamy :zone', ['zone' => $zone->domain]), 'done' => __('Doporučené záznamy doplněny')],
            ManageDnsZones::class, 'addRecommendedQueued', [$zone], $zone);
    }

    private function find(int $id): DnsZone
    {
        return DnsZone::query()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function zone(DnsZone $z): array
    {
        return ['id' => $z->id, 'domain' => $z->domain, 'provider' => $z->provider->value];
    }
}
