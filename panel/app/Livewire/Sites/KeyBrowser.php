<?php

namespace App\Livewire\Sites;

use App\Actions\Sites\BrowseKeyValue;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The keys of a site's Valkey or Redis (Web → Valkey → Klíče): found by a
 * pattern and type, page by page (SCAN), grouped by namespace (the part
 * before ":"), and one key at a time beside them — its value by type, with
 * edits that refuse to overwrite what changed meanwhile.
 *
 * Only the keys found and the selection live in the component; the value
 * shown is read from the server on every render (it may be megabytes, and
 * a queue moves while you look at it).
 */
class KeyBrowser extends Component
{
    /** The site (its key). */
    #[Locked]
    public int $site;

    /** The database, chosen on the page. */
    #[Locked]
    public int $db = 0;

    #[Url(as: 'q', except: '*')]
    public string $match = '*';

    #[Url(as: 'type', except: '')]
    public string $type = '';

    /** @var list<array<string, mixed>> keys found so far */
    public array $keys = [];

    public string $cursor = '0';

    public bool $done = true;

    public int $total = 0;

    public ?string $error = null;

    /** The key open on the right (its id). */
    #[Url(as: 'key', except: '')]
    public string $selected = '';

    /** Paging of the open key's elements. */
    public string $itemCursor = '';

    public int $itemOffset = 0;

    public string $itemMatch = '';

    public bool $rev = false;

    /** How a string is shown: text, json, hex. */
    public string $view = 'text';

    /** The string or JSON document being edited (null: not editing). */
    public ?string $editValue = null;

    public string $editSum = '';

    public bool $editAsJson = false;

    /** The editor shows the JSON pretty-printed: saved compact again, as the app wrote it. */
    public bool $editPretty = false;

    /**
     * The element being added or changed: kind (new|edit), and its parts.
     *
     * @var array<string, mixed>|null
     */
    public ?array $item = null;

    public string $newName = '';

    public string $ttl = '';

    public bool $ttlOpen = false;

    public function mount(): void
    {
        $this->search();
    }

    public function getSite(): Site
    {
        return Site::findOrFail($this->site);
    }

    private function browse(): BrowseKeyValue
    {
        return app(BrowseKeyValue::class);
    }

    // --- the key list ---

    public function search(): void
    {
        $this->match = trim($this->match) === '' ? '*' : trim($this->match);
        [$this->keys, $this->cursor, $this->done] = [[], '0', false];
        $this->loadMore();
    }

    public function loadMore(): void
    {
        if ($this->done && $this->keys !== []) {
            return;
        }
        try {
            $out = $this->browse()->scan($this->getSite(), $this->db, $this->match, $this->type ?: null, $this->cursor);
            $this->error = null;
        } catch (AgentException $e) {
            [$this->error, $this->done] = [$e->getMessage(), true];

            return;
        }
        $seen = array_flip(array_column($this->keys, 'id'));
        foreach ($out['keys'] ?? [] as $k) {
            if (! isset($seen[$k['id']]) && count($this->keys) < 2000) {
                $this->keys[] = $k;
            }
        }
        usort($this->keys, fn (array $a, array $b) => strnatcmp((string) $a['key'], (string) $b['key'])); // SCAN returns them in no order
        [$this->cursor, $this->done, $this->total] = [(string) ($out['cursor'] ?? '0'), (bool) ($out['done'] ?? true), (int) ($out['total'] ?? 0)];
    }

    /** Narrows the list to a namespace ("cache:" → cache:*). */
    public function into(string $prefix): void
    {
        $this->match = $prefix.'*';
        $this->search();
    }

    /** Back one namespace up from the current pattern. */
    public function up(): void
    {
        $base = rtrim(substr($this->match, 0, -1), ':');
        $pos = strrpos($base, ':');
        $this->match = $pos === false ? '*' : substr($base, 0, $pos + 1).'*';
        $this->search();
    }

    /** The namespace the pattern stands for ("a:b:" for "a:b:*"), or null for any other pattern. */
    public function prefix(): ?string
    {
        if ($this->match === '*' || ! str_ends_with($this->match, ':*')) {
            return null;
        }
        $p = substr($this->match, 0, -1);

        return strpbrk($p, '*?[\\') === false ? $p : null;
    }

    /**
     * The namespaces among the keys found, one level below the current one,
     * with how many keys and bytes each holds (of those loaded).
     *
     * @return list<array{prefix: string, count: int, bytes: int}>
     */
    public function namespaces(): array
    {
        $base = $this->prefix() ?? ($this->match === '*' ? '' : null);
        if ($base === null) {
            return [];
        }
        $groups = [];
        foreach ($this->keys as $k) {
            if (($k['binary'] ?? false) || ! str_starts_with($k['key'], $base)) {
                continue;
            }
            $rest = substr($k['key'], strlen($base));
            $pos = strpos($rest, ':');
            if ($pos === false) {
                continue;
            }
            $p = $base.substr($rest, 0, $pos + 1);
            $groups[$p] ??= ['prefix' => $p, 'count' => 0, 'bytes' => 0];
            $groups[$p]['count']++;
            $groups[$p]['bytes'] += (int) ($k['bytes'] ?? 0);
        }
        uasort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_values(array_filter($groups, fn ($g) => $g['count'] > 1));
    }

    #[On('kv-changed')]
    public function changed(?string $id = null): void
    {
        $this->search();
        if ($id !== null) {
            $this->open($id);
        }
    }

    // --- one key ---

    public function open(string $id): void
    {
        [$this->selected, $this->itemCursor, $this->itemOffset, $this->itemMatch, $this->rev] = [$id, '', 0, '', false];
        $this->cancel();
    }

    public function close(): void
    {
        $this->selected = '';
        $this->cancel();
    }

    public function cancel(): void
    {
        [$this->editValue, $this->item, $this->newName, $this->ttl, $this->ttlOpen] = [null, null, '', '', false];
        $this->resetErrorBag();
    }

    /**
     * The open key with a page of its value, read now.
     *
     * @return array<string, mixed>|null
     */
    public function detail(): ?array
    {
        if ($this->selected === '') {
            return null;
        }
        try {
            return $this->browse()->key($this->getSite(), $this->db, $this->selected, [
                'cursor' => $this->itemCursor, 'offset' => $this->itemOffset, 'match' => $this->itemMatch, 'rev' => $this->rev, 'count' => 100,
            ]);
        } catch (AgentException $e) {
            return ['missing' => true, 'message' => $e->getMessage()];
        }
    }

    /** The next page of the open key's elements. */
    public function nextItems(string $cursor = ''): void
    {
        $cursor !== '' ? $this->itemCursor = $cursor : $this->itemOffset += 100;
    }

    public function firstItems(): void
    {
        [$this->itemCursor, $this->itemOffset] = ['', 0];
    }

    public function prevItems(): void
    {
        $this->itemOffset = max(0, $this->itemOffset - 100);
    }

    public function filterItems(): void
    {
        $this->firstItems();
    }

    private function attempt(string $failure, callable $fn): bool
    {
        try {
            $fn();

            return true;
        } catch (AgentException $e) {
            Toast::error($failure, $e->getMessage());

            return false;
        }
    }

    /** Opens the string (or JSON) editor with the value as it is now. */
    public function editString(): void
    {
        $d = $this->detail();
        if ($d === null || ($d['missing'] ?? false) || ($d['truncated'] ?? false) || BrowseKeyValue::binary($d['value'] ?? '')) {
            return;
        }
        $this->editAsJson = $d['type'] === 'ReJSON-RL';
        $value = (string) $d['value'];
        $pretty = json_decode($value);
        $this->editPretty = ($this->view === 'json' || $this->editAsJson) && json_last_error() === JSON_ERROR_NONE && (is_array($pretty) || is_object($pretty));
        $this->editValue = $this->editPretty ? (string) json_encode($pretty, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value;
        $this->editSum = (string) $d['sum'];
    }

    public function saveString(): void
    {
        if ($this->editValue === null) {
            return;
        }
        $this->validate(['editValue' => ['present', 'string', 'max:'.(64 << 20)]]);
        $value = $this->editValue;
        if ($this->editAsJson || $this->editPretty) {
            $decoded = json_decode($value);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->addError('editValue', __('Není to platný JSON.'));

                return;
            }
            $value = (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        }
        $ok = $this->attempt(__('Hodnotu se nepodařilo uložit'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected,
            $this->editAsJson ? 'json_set' : 'set', ['value' => $value, 'keep' => true, 'expect' => $this->editSum]));
        if ($ok) {
            Toast::success(__('Uloženo'));
            $this->cancel();
        }
    }

    /**
     * Starts adding an element, or changing the one shown at $index.
     */
    public function startItem(?int $index = null): void
    {
        $d = $this->detail();
        if ($d === null || ($d['missing'] ?? false)) {
            return;
        }
        $this->cancel();
        if ($index === null) {
            $this->item = ['kind' => 'new', 'field' => '', 'value' => '', 'score' => '0', 'head' => false, 'fields' => [['field' => '', 'value' => '']]];

            return;
        }
        $row = $d['items'][$index] ?? null;
        if ($row === null) {
            return;
        }
        foreach (['field', 'value', 'member'] as $part) {
            if (($row[$part.'_truncated'] ?? false) || BrowseKeyValue::binary($row[$part] ?? '')) {
                Toast::warning(__('Tento prvek je binární nebo příliš velký: upravte ho v konzoli.'));

                return;
            }
        }
        $this->item = match ($d['type']) {
            'hash' => ['kind' => 'edit', 'field' => $row['field'], 'value' => $row['value'], 'old' => $row['field']],
            'list' => ['kind' => 'edit', 'value' => $row['value'], 'index' => $row['index'], 'old' => $row['value']],
            'set' => ['kind' => 'edit', 'value' => $row['member'], 'old' => $row['member']],
            'zset' => ['kind' => 'edit', 'value' => $row['member'], 'score' => $row['score'], 'old' => $row['member']],
            default => null,
        };
    }

    public function addStreamField(): void
    {
        if ($this->item !== null) {
            $this->item['fields'][] = ['field' => '', 'value' => ''];
        }
    }

    public function saveItem(): void
    {
        $d = $this->detail();
        if ($this->item === null || $d === null || ($d['missing'] ?? false)) {
            return;
        }
        $i = $this->item;
        $edit = $i['kind'] === 'edit';
        $old = $edit ? ['old' => (string) $i['old'], 'has_old' => true] : [];
        [$action, $params] = match ($d['type']) {
            'hash' => ['hset', ['field' => (string) $i['field'], 'value' => (string) $i['value']] + $old],
            'list' => $edit ? ['lset', ['index' => (int) $i['index'], 'value' => (string) $i['value']] + $old] : ['lpush', ['value' => (string) $i['value'], 'head' => (bool) ($i['head'] ?? false)]],
            'set' => ['sadd', ['value' => (string) $i['value']] + $old],
            'zset' => ['zadd', ['value' => (string) $i['value'], 'score' => trim((string) $i['score'])] + $old],
            'stream' => ['xadd', ['fields' => array_values(array_filter((array) $i['fields'], fn ($f) => trim((string) $f['field']) !== ''))]],
            default => [null, []],
        };
        if ($action === null) {
            return;
        }
        $ok = $this->attempt(__('Prvek se nepodařilo uložit'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected, $action, $params));
        if ($ok) {
            Toast::success(__('Uloženo'));
            $this->item = null;
        }
    }

    /** Removes the element shown at $index. */
    public function removeItem(int $index): void
    {
        $d = $this->detail();
        $row = $d['items'][$index] ?? null;
        if ($row === null) {
            return;
        }
        $raw = fn (string $part) => isset($row[$part.'_id']) ? ['base64' => $row[$part.'_id']] : $row[$part];
        [$action, $params] = match ($d['type']) {
            'hash' => ['hdel', ['field' => $raw('field')]],
            'list' => ['lrem', ['index' => (int) $row['index'], 'old' => $raw('value'), 'has_old' => true]],
            'set' => ['srem', ['value' => $raw('member')]],
            'zset' => ['zrem', ['value' => $raw('member')]],
            'stream' => ['xdel', ['entry_id' => (string) $row['id']]],
            default => [null, []],
        };
        if ($action !== null && $this->attempt(__('Prvek se nepodařilo odebrat'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected, $action, $params))) {
            Toast::success(__('Odebráno'));
        }
    }

    public function startRename(): void
    {
        $k = collect($this->keys)->firstWhere('id', $this->selected);
        $this->cancel();
        $this->newName = (string) ($k['key'] ?? base64_decode($this->selected));
    }

    public function rename(): void
    {
        $this->validate(['newName' => ['required', 'string', 'max:65536']], [], ['newName' => __('název')]);
        $to = BrowseKeyValue::id($this->newName);
        if ($this->attempt(__('Klíč se nepodařilo přejmenovat'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected, 'rename', ['new_id' => $to]))) {
            Toast::success(__('Přejmenováno'));
            $this->changed($to);
        }
    }

    public function startTtl(int $currentMs): void
    {
        $this->cancel();
        $this->ttl = $currentMs > 0 ? (string) intdiv($currentMs, 1000) : '';
        $this->ttlOpen = true;
    }

    /** A time to live in seconds, or none (empty). */
    public function saveTtl(): void
    {
        $this->validate(['ttl' => ['nullable', 'integer', 'min:0', 'max:315360000']], [], ['ttl' => __('expirace')]);
        $ms = $this->ttl === '' ? 0 : (int) $this->ttl * 1000;
        if ($this->attempt(__('Expiraci se nepodařilo nastavit'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected, 'expire', ['ttl_ms' => $ms]))) {
            Toast::success($ms > 0 ? __('Expirace nastavena') : __('Klíč už nevyprší'));
            $this->cancel();
            $this->refreshRow();
        }
    }

    public function deleteKey(): void
    {
        if ($this->attempt(__('Klíč se nepodařilo smazat'), fn () => $this->browse()->edit($this->getSite(), $this->db, $this->selected, 'delete'))) {
            Toast::success(__('Klíč smazán'));
            $this->keys = array_values(array_filter($this->keys, fn ($k) => $k['id'] !== $this->selected));
            $this->total = max(0, $this->total - 1);
            $this->close();
        }
    }

    /** The open key's row in the list, read again (its time to live, memory). */
    private function refreshRow(): void
    {
        $d = $this->detail();
        foreach ($this->keys as $i => $k) {
            if ($k['id'] === $this->selected && $d !== null && ! ($d['missing'] ?? false)) {
                $this->keys[$i] = array_intersect_key($d, array_flip(['id', 'key', 'binary', 'type', 'ttl_ms', 'bytes'])) + $k;
            }
        }
    }

    /** A string value as the view mode shows it. */
    public function shown(mixed $value): string
    {
        $text = BrowseKeyValue::text($value);
        if ($this->view === 'hex') {
            $bin = is_array($value) ? (string) base64_decode((string) $value['base64']) : (string) $value;

            return trim(chunk_split(bin2hex(substr($bin, 0, 65536)), 2, ' '));
        }
        if ($this->view === 'json' && ! is_array($value)) {
            $decoded = json_decode($text);
            if (json_last_error() === JSON_ERROR_NONE) {
                return (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return $text;
    }

    /** What the string most likely holds, to offer the right view. */
    public static function looksLike(mixed $value): ?string
    {
        if (is_array($value)) {
            return 'binary';
        }
        $v = ltrim((string) $value);
        if ($v !== '' && ($v[0] === '{' || $v[0] === '[') && json_validate($v)) {
            return 'json';
        }
        if (preg_match('/^(a|O|s|i|b|d):\d*[:;]/', $v)) {
            return 'php';
        }

        return null;
    }

    public function render(): View
    {
        return view('livewire.sites.key-browser', ['detail' => $this->detail()]);
    }
}
