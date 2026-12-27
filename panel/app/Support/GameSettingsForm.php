<?php

namespace App\Support;

use App\Actions\Games\ManageGameServers;
use App\Models\GameServer;
use App\Services\Agent\AgentException;
use Illuminate\Validation\ValidationException;

/**
 * A game's own settings as one typed form whatever the engine keeps them in
 * (server.properties, server-settings.json, a package's options), for the
 * mobile API. Secrets only say whether they are set.
 */
final class GameSettingsForm
{
    public function __construct(private readonly ManageGameServers $games) {}

    /**
     * @return array{exists: bool, fields: list<array<string, mixed>>} exists false: the game writes its file on the first start
     *
     * @throws AgentException
     */
    public function read(GameServer $server): array
    {
        return match (true) {
            $server->game->is('minecraft') => $this->minecraft($server),
            $server->game->is('factorio') => $this->factorio($server),
            $server->game->hasOwnSettings() => $this->own($server),
            default => throw new AgentException('not_found', __('Tahle hra tu nastavení nemá.'), 'panel'),
        };
    }

    /**
     * The values as the engine's own setter takes them: the method of
     * ManageGameServers and its arguments after the server; null when
     * nothing differs.
     *
     * @param  array<string, mixed>  $values  only what changes, typed as read() gives them
     * @param  array<string, mixed>  $secrets
     * @param  list<string>  $clear
     * @return array{0: string, 1: list<mixed>}|null
     *
     * @throws AgentException
     * @throws ValidationException
     */
    public function change(GameServer $server, array $values, array $secrets, array $clear): ?array
    {
        $fields = collect($this->read($server)['fields'])->keyBy('key');
        $errors = $changed = $kept = [];
        foreach ($values as $key => $value) {
            $field = $fields->get($key);
            if ($field === null || $field['type'] === 'secret') {
                $errors['values.'.$key] = __('Tohle nastavení server nemá.');

                continue;
            }
            // A package's own setting left empty: its default.
            if ($value === null && in_array($field['type'], ['int', 'select'], true) && $server->game->hasOwnSettings() && ! $field['required']) {
                if (! in_array($field['value'], [null, ''], true)) {
                    $changed[$key] = '';
                }

                continue;
            }
            // An emptied text arrives as null.
            $value ??= $field['type'] === 'list' ? [] : '';
            $why = self::wrong($field, $value);
            if ($why === null && $server->game->is('minecraft')) {
                $why = MinecraftProperties::invalid($key, self::text($value));
            }
            if ($why !== null) {
                $errors['values.'.$key] = $why;
            } elseif ($value !== $field['value']) {
                $changed[$key] = $value;
            }
        }
        foreach ($secrets as $key => $value) {
            if (($fields->get($key)['type'] ?? null) !== 'secret') {
                $errors['secrets.'.$key] = __('Tohle nastavení server nemá.');
            } elseif (! is_string($value) || strlen($value) > 200 || preg_match('/[\r\n\x00]/', $value)) {
                $errors['secrets.'.$key] = __('Jeden řádek, nejvýš 200 znaků.');
            } else {
                $kept[$key] = $value;
            }
        }
        foreach ($clear as $key) {
            if (($fields->get($key)['type'] ?? null) !== 'secret' || isset($kept[$key])) {
                $errors['clear'] = __('Tohle nastavení server nemá.');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($changed === [] && $kept === [] && $clear === []) {
            return null;
        }

        return match (true) {
            $server->game->is('minecraft') => ['setProperties', [array_map(self::text(...), $changed)]],
            $server->game->is('factorio') => ['setFactorioSettings', [self::factorioValues($changed), $kept, $clear]],
            default => ['setOptions', [array_map(fn ($v) => is_bool($v) ? ($v ? '1' : '0') : (string) $v, $changed), $kept, $clear]],
        };
    }

    /** @return array{exists: bool, fields: list<array<string, mixed>>} */
    private function minecraft(GameServer $server): array
    {
        $out = $this->games->properties($server);
        $values = [];
        foreach ($out['properties'] ?? [] as $p) {
            if (! ($p['panel'] ?? false) && ! MinecraftProperties::panelKey($p['key'])) {
                $values[$p['key']] = (string) $p['value'];
            }
        }
        ksort($values);
        // The known ones as the panel orders them, then the rest.
        $keys = [...array_intersect(array_keys(MinecraftProperties::KNOWN), array_keys($values)), ...array_diff(array_keys($values), array_keys(MinecraftProperties::KNOWN))];

        return ['exists' => (bool) ($out['exists'] ?? false), 'fields' => array_map(function (string $key) use ($values) {
            [$group, $label, $type] = MinecraftProperties::KNOWN[$key] ?? [null, $key, 'string'];
            $choices = MinecraftProperties::KNOWN[$key][3] ?? [];
            $value = $values[$key];

            return self::field($key, isset(MinecraftProperties::KNOWN[$key]) ? __($label) : $key, $type === 'enum' ? 'select' : $type, match ($type) {
                'bool' => $value === 'true',
                'int' => (int) $value,
                // Older files say "normal" for "minecraft:normal".
                'enum' => ! array_key_exists($value, $choices) && array_key_exists('minecraft:'.$value, $choices) ? 'minecraft:'.$value : $value,
                default => $value,
            }, __($group === null ? 'Další nastavení' : MinecraftProperties::GROUPS[$group]), self::said(MinecraftProperties::KNOWN[$key][4] ?? null),
                $type === 'int' ? $choices : [], $type === 'enum' ? array_map(self::said(...), $choices) : []);
        }, array_values($keys))];
    }

    /** @return array{exists: bool, fields: list<array<string, mixed>>} */
    private function factorio(GameServer $server): array
    {
        $out = $this->games->factorioSettings($server);
        $fields = [];
        foreach (FactorioSettings::FIELDS as $key => $spec) {
            $v = $out['values'][$key] ?? null;
            $fields[] = self::field($key, __($spec[0]), $spec[1] === 'commands' ? 'select' : $spec[1], match ($spec[1]) {
                'bool' => (bool) $v,
                'int' => (int) $v,
                'list' => array_values(array_map('strval', (array) $v)),
                'commands' => $v === 'admins-only' ? 'admins-only' : ($v ? 'true' : 'false'),
                default => (string) $v,
            }, null, self::said($spec[3] ?? null), $spec[1] === 'int' ? $spec[2] : [],
                $spec[1] === 'commands' ? ['admins-only' => __('jen správci'), 'true' => __('všichni'), 'false' => __('nikdo')] : []);
        }
        foreach (['token' => __('Token účtu factorio.com'), 'game_password' => __('Heslo ke hře')] as $key => $label) {
            $fields[] = self::field($key, $label, 'secret', null) + ['set' => (bool) ($out['secrets'][$key] ?? false)];
        }

        return ['exists' => true, 'fields' => $fields];
    }

    /** @return array{exists: bool, fields: list<array<string, mixed>>} */
    private function own(GameServer $server): array
    {
        $out = $this->games->options($server);

        return ['exists' => true, 'fields' => array_map(function (array $s) use ($out) {
            $v = (string) ($out['values'][$s['key']] ?? '');
            $field = self::field($s['key'], $s['label'], $s['type'] === 'text' ? 'string' : $s['type'], match ($s['type']) {
                'bool' => $v === '1',
                'int' => $v === '' ? null : (int) $v,
                'secret' => null,
                default => $v,
            }, null, $s['help'] ?? null, [$s['min'] ?? null, $s['max'] ?? null], array_column($s['options'] ?? [], 'label', 'value'));

            return ['required' => (bool) ($s['required'] ?? false)] + $field + ($s['type'] === 'secret' ? ['set' => (bool) ($out['secrets'][$s['key']] ?? false)] : []);
        }, array_values($out['settings']))];
    }

    /**
     * @param  array<int, int|null>  $range
     * @param  array<int|string, string>  $options
     * @return array<string, mixed>
     */
    private static function field(string $key, string $label, string $type, mixed $value, ?string $group = null, ?string $help = null, array $range = [], array $options = []): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'value' => $value, 'group' => $group, 'help' => $help,
            'min' => $range[0] ?? null, 'max' => $range[1] ?? null, 'required' => false,
            'options' => collect($options)->map(fn (string $l, int|string $v) => ['value' => (string) $v, 'label' => $l])->values()->all()];
    }

    /**
     * Why a value does not fit its field; null when it does.
     *
     * @param  array<string, mixed>  $field
     */
    private static function wrong(array $field, mixed $value): ?string
    {
        $line = fn (mixed $v) => is_string($v) && strlen($v) <= 4096 && ! preg_match('/[\r\n\x00]/', $v);

        return match ($field['type']) {
            'bool' => is_bool($value) ? null : __('Zapnuto nebo vypnuto.'),
            'int' => is_int($value) && ($field['min'] === null || $value >= $field['min']) && ($field['max'] === null || $value <= $field['max'])
                ? null : ($field['min'] !== null && $field['max'] !== null ? __('Celé číslo :min až :max.', ['min' => $field['min'], 'max' => $field['max']]) : __('Zadejte celé číslo.')),
            'select' => is_string($value) && in_array($value, array_column($field['options'], 'value'), true) ? null : __('Jedna z nabízených hodnot.'),
            'list' => is_array($value) && array_is_list($value) && count($value) <= 50 && array_filter($value, fn ($v) => ! $line($v) || trim($v) === '') === [] ? null : __('Seznam textů, nejvýš 50.'),
            // Factorio's description: it may have several lines.
            'text' => is_string($value) && strlen($value) <= 2000 && ! str_contains($value, "\x00") ? null : __('Nejvýš 2000 znaků.'),
            default => $line($value) ? null : __('Jeden řádek, nejvýš 4096 znaků.'),
        };
    }

    /** The panel's own text in the person's language. */
    private static function said(?string $text): ?string
    {
        return $text === null ? null : __($text);
    }

    private static function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function factorioValues(array $values): array
    {
        if (isset($values['allow_commands']) && $values['allow_commands'] !== 'admins-only') {
            $values['allow_commands'] = $values['allow_commands'] === 'true';
        }

        return $values;
    }
}
