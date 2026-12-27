<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Mail\ManageMailHosting;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RunningTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Mobile API: mail domains, their mailboxes and aliases. */
class MailController
{
    use DescribesTasks;

    private const LOCAL_PART = 'regex:/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/D';

    public function __construct(private readonly ManageMailHosting $mail) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => MailDomain::query()->withCount(['mailboxes', 'aliases'])->orderBy('domain')->get()->map(fn (MailDomain $d) => $this->domain($d))->all(),
            'meta' => ['installed' => $this->mail->installed(), 'host' => ManageMailHosting::mailHost()]]);
    }

    public function show(int $domain): JsonResponse
    {
        $d = $this->find($domain);
        $this->mail->refreshUsage($d);

        return response()->json(['data' => $this->domain($d->loadCount(['mailboxes', 'aliases'])) + [
            'spam' => ['allow' => $d->spam['allow'] ?? [], 'block' => $d->spam['block'] ?? []],
            'client_settings' => (object) ManageMailHosting::clientSettings($d),
            'mailboxes' => $d->mailboxes()->get()->map(fn (Mailbox $m) => $this->mailbox($m))->all(),
            'aliases' => $d->aliases()->get()->map(fn (MailAlias $a) => ['name' => (string) $a->local_part, 'destinations' => $a->destinations])->all(),
        ]]);
    }

    /** For the domain of a site of this user, as in the panel. */
    public function store(Request $request): JsonResponse
    {
        if (! $this->mail->installed()) {
            throw new AgentException('conflict', __('Příjem pošty není nainstalovaný (Server → Moduly).'), 'panel');
        }
        $data = $request->validate(['domain' => ['required', 'string', Rule::in(Site::query()->pluck('domain')->all())]]);
        if (RunningTasks::has('mail-domain:'.$data['domain'])) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }

        return $this->started(AgentTasks::queue('mail.domain.add', ['title' => __('Zřízení pošty pro :domain', ['domain' => $data['domain']]), 'done' => __('Doména přidána')],
            ManageMailHosting::class, 'addDomainQueued', [$data['domain']], key: 'mail-domain:'.$data['domain']));
    }

    public function update(Request $request, int $domain): JsonResponse
    {
        $d = $this->find($domain);
        $data = $request->validate(['webmail' => ['sometimes', 'boolean'], 'autoconfig' => ['sometimes', 'boolean'],
            'spam' => ['sometimes', 'array:allow,block'], 'spam.allow' => ['nullable', 'array', 'max:500'], 'spam.block' => ['nullable', 'array', 'max:500'],
            'spam.allow.*' => ['string', 'max:255', 'regex:/^\S+$/D'], 'spam.block.*' => ['string', 'max:255', 'regex:/^\S+$/D']]);
        if (isset($data['webmail']) || isset($data['autoconfig'])) {
            $this->mail->setFeatures($d, (bool) ($data['webmail'] ?? $d->webmail), (bool) ($data['autoconfig'] ?? $d->autoconfig));
        }
        if (isset($data['spam'])) {
            $lists = ['allow' => array_values($data['spam']['allow'] ?? []), 'block' => array_values($data['spam']['block'] ?? [])];
            $this->mail->setSpam($d, $lists === ['allow' => [], 'block' => []] ? null : $lists);
        }

        return $this->show($d->id);
    }

    public function destroy(int $domain): Response
    {
        $this->mail->removeDomain($this->find($domain));

        return response()->noContent();
    }

    /** Without a password one is made; it is in this answer only. */
    public function addMailbox(Request $request, int $domain): JsonResponse
    {
        $d = $this->find($domain);
        $data = $request->validate(['name' => ['required', 'string', self::LOCAL_PART, Rule::notIn($d->mailboxes()->pluck('local_part')->all())],
            'password' => ['nullable', 'string', 'min:10', 'max:200'], 'quota_mb' => ['required', 'integer', 'between:10,1048576']]);
        $made = blank($data['password'] ?? null) ? ManageMailHosting::randomPassword() : null;
        $box = $this->mail->saveMailbox($d, $data['name'], $made ?? $data['password'], (int) $data['quota_mb'], true);

        return response()->json(['data' => $this->mailbox($box) + ['password' => $made]], 201);
    }

    public function updateMailbox(Request $request, int $mailbox): JsonResponse
    {
        $m = $this->findMailbox($mailbox);
        $data = $request->validate([
            'quota_mb' => ['sometimes', 'integer', 'between:10,1048576'], 'enabled' => ['sometimes', 'boolean'],
            'password' => ['sometimes', 'nullable', 'string', 'min:10', 'max:200'], 'generate_password' => ['sometimes', 'boolean'],
            'forward' => ['sometimes', 'array:to,keep_copy'], 'forward.to' => ['required_with:forward', 'array', 'max:50'], 'forward.to.*' => ['string', 'email:strict', 'max:255'], 'forward.keep_copy' => ['nullable', 'boolean'],
            'autoreply' => ['sometimes', 'array:enabled,subject,body,days'], 'autoreply.enabled' => ['required_with:autoreply', 'boolean'],
            'autoreply.subject' => ['nullable', 'required_if:autoreply.enabled,true', 'string', 'max:200'], 'autoreply.body' => ['nullable', 'required_if:autoreply.enabled,true', 'string', 'max:4000'], 'autoreply.days' => ['nullable', 'integer', 'between:1,30'],
        ]);
        $to = array_values(array_unique(array_map(strtolower(...), $data['forward']['to'] ?? [])));
        if (in_array($m->address(), $to, true)) {
            throw ValidationException::withMessages(['forward.to' => __('Schránka nemůže přeposílat sama sobě.')]);
        }
        $made = ($data['generate_password'] ?? false) ? ManageMailHosting::randomPassword() : null;
        $password = $made ?? ($data['password'] ?? null);
        if ($password !== null || isset($data['quota_mb']) || isset($data['enabled'])) {
            $this->mail->saveMailbox($m->mailDomain, $m->local_part, $password, (int) ($data['quota_mb'] ?? $m->quota_mb), (bool) ($data['enabled'] ?? $m->enabled), $m);
        }
        if (isset($data['forward'])) {
            $this->mail->forward($m, $to, (bool) ($data['forward']['keep_copy'] ?? true));
        }
        if (isset($data['autoreply'])) {
            $this->mail->autoreply($m, ['enabled' => (bool) $data['autoreply']['enabled'], 'subject' => (string) ($data['autoreply']['subject'] ?? ''),
                'body' => (string) ($data['autoreply']['body'] ?? ''), 'days' => (int) ($data['autoreply']['days'] ?? 1)]);
        }

        return response()->json(['data' => $this->mailbox($m->refresh()) + ['password' => $made]]);
    }

    /** The mailbox and all the mail in it. */
    public function removeMailbox(int $mailbox): Response
    {
        $this->mail->deleteMailbox($this->findMailbox($mailbox));

        return response()->noContent();
    }

    /** An empty name catches everything that has no mailbox. */
    public function setAlias(Request $request, int $domain): Response
    {
        $d = $this->find($domain);
        $data = $request->validate(['name' => ['present', 'nullable', 'string', self::LOCAL_PART], 'destinations' => ['required', 'array', 'max:50'], 'destinations.*' => ['required', 'string', 'email:strict', 'max:255']]);
        $this->mail->setAliases($d, [(string) $data['name'] => array_values(array_unique(array_map(strtolower(...), $data['destinations'])))] + $this->aliases($d));

        return response()->noContent();
    }

    public function removeAlias(Request $request, int $domain): Response
    {
        $d = $this->find($domain);
        $name = (string) ($request->validate(['name' => ['present', 'nullable', 'string', self::LOCAL_PART]])['name'] ?? '');
        $aliases = $this->aliases($d);
        abort_unless(array_key_exists($name, $aliases), 404);
        unset($aliases[$name]);
        $this->mail->setAliases($d, $aliases);

        return response()->noContent();
    }

    /** @return array<string, list<string>> */
    private function aliases(MailDomain $domain): array
    {
        return $domain->aliases()->get()->mapWithKeys(fn (MailAlias $a) => [(string) $a->local_part => $a->destinations])->all();
    }

    private function find(int $id): MailDomain
    {
        return MailDomain::query()->findOrFail($id);
    }

    private function findMailbox(int $id): Mailbox
    {
        return Mailbox::query()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function domain(MailDomain $d): array
    {
        return ['id' => $d->id, 'domain' => $d->domain, 'mailboxes_count' => (int) $d->mailboxes_count, 'aliases_count' => (int) $d->aliases_count, 'webmail' => (bool) $d->webmail,
            'webmail_url' => $d->webmailUrl(), 'autoconfig' => (bool) $d->autoconfig];
    }

    /** @return array<string, mixed> */
    private function mailbox(Mailbox $m): array
    {
        return ['id' => $m->id, 'name' => $m->local_part, 'address' => $m->address(), 'quota_mb' => $m->quota_mb, 'used_kb' => $m->used_kb, 'enabled' => (bool) $m->enabled,
            'forward' => $m->forward, 'autoreply' => $m->autoreply, 'external' => $m->external !== null];
    }
}
