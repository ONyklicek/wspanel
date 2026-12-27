<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Clients\ManageClients;
use App\Models\Client;
use App\Models\Package;
use App\Services\Agent\AgentException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Mobile API: the hosting's clients (every route has can:clients: an administrator, while the module is on). */
class ClientsController
{
    public function __construct(private readonly ManageClients $clients) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Client::query()->with('package')->withCount(['sites', 'databases'])->orderBy('name')->get()->map(fn (Client $c) => $this->client($c))->all(),
            'meta' => ['packages' => Package::query()->orderBy('name')->get()->map(fn (Package $p) => ['id' => $p->id, 'name' => $p->name])->all()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + ['login_email' => ['required', 'email', 'max:255', 'unique:users,email'], 'login_password' => ['required', 'string', 'min:10', 'max:200']]);

        return response()->json(['data' => $this->client($this->clients->create($data)->loadCount(['sites', 'databases']))], 201);
    }

    /** The whole form: what is not sent is emptied. */
    public function update(Request $request, int $client): JsonResponse
    {
        $c = $this->find($client);
        $this->clients->update($c, $request->validate($this->rules()) + array_fill_keys(['company', 'email', 'phone', 'package_id', 'notes'], null));

        return response()->json(['data' => $this->client($c->fresh()->loadCount(['sites', 'databases']))]);
    }

    /** Its sites answer 503, its people cannot sign in; what did not stop is in failed. */
    public function suspend(int $client): JsonResponse
    {
        $c = $this->find($client);
        if ($c->isSuspended()) {
            throw new AgentException('conflict', __('Klient už je pozastavený.'), 'panel');
        }

        return response()->json(['data' => ['failed' => $this->clients->suspend($c)]]);
    }

    public function resume(int $client): JsonResponse
    {
        $c = $this->find($client);
        if (! $c->isSuspended()) {
            throw new AgentException('conflict', __('Klient není pozastavený.'), 'panel');
        }

        return response()->json(['data' => ['failed' => $this->clients->resume($c)]]);
    }

    public function destroy(int $client): Response
    {
        try {
            $this->clients->delete($this->find($client));
        } catch (AgentException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new AgentException('conflict', $e->getMessage(), 'panel'); // it still owns something
        }

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return ['name' => ['required', 'string', 'max:128'], 'company' => ['nullable', 'string', 'max:128'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:32'],
            'package_id' => ['nullable', 'integer', Rule::exists('packages', 'id')], 'notes' => ['nullable', 'string', 'max:2000']];
    }

    private function find(int $id): Client
    {
        return Client::query()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function client(Client $c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'company' => $c->company, 'email' => $c->email, 'phone' => $c->phone, 'notes' => $c->notes, 'package_id' => $c->package_id, 'package' => $c->package?->name,
            'suspended' => $c->isSuspended(), 'sites' => (int) $c->sites_count, 'databases' => (int) $c->databases_count];
    }
}
