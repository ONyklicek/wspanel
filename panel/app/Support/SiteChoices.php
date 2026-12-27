<?php

namespace App\Support;

use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Services\Agent\SystemInfo;
use Illuminate\Validation\Rule;

/**
 * What a site can run on here, for the mobile API: what the server has
 * installed and the signed-in client's package allows (the panel's form,
 * SiteFields::runtime, offers the same).
 */
class SiteChoices
{
    public const PYTHON_APP = 'regex:/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*){0,5}:[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*){0,3}$/D';

    public function __construct(private readonly SystemInfo $system) {}

    /** @return list<SiteMode> */
    public function modes(): array
    {
        $allowed = Limits::forCurrentUser()?->limit('allowed_modes');

        return array_values(array_filter(SiteMode::cases(), fn (SiteMode $m) => $this->system->modeAvailable($m)
            && (! is_array($allowed) || $allowed === [] || in_array($m->value, $allowed, true))));
    }

    /** @return list<string> versions the mode is chosen by; none for the worker mode */
    public function versions(SiteMode $mode): array
    {
        return array_map(strval(...), array_keys(match ($mode) {
            SiteMode::Classic => Limits::filterPhp(Limits::forCurrentUser(), $this->system->phpVersionOptions()),
            SiteMode::Node => $this->system->nodeVersionOptions(),
            SiteMode::Python => $this->system->pythonVersionOptions(),
            SiteMode::Worker => [],
        }));
    }

    /**
     * Rules of mode, framework, version and python_app for what was sent.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(mixed $mode): array
    {
        $mode = is_string($mode) ? SiteMode::tryFrom($mode) : null;
        $versions = $mode === null ? [] : $this->versions($mode);

        return [
            'mode' => ['required', 'string', Rule::in(array_map(fn (SiteMode $m) => $m->value, $this->modes()))],
            'framework' => ['required', 'string', Rule::in(array_keys(Framework::optionsForMode($mode?->value)))],
            'version' => $mode === SiteMode::Worker ? ['prohibited'] : ['required', 'string', Rule::in($versions)],
            'python_app' => ['nullable', 'string', 'max:120', self::PYTHON_APP],
        ];
    }

    /**
     * The validated choice as the actions take it (php_version, node_version…).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function runtime(array $data): array
    {
        $field = ['classic' => 'php_version', 'node' => 'node_version', 'python' => 'python_version'][$data['mode']] ?? null;

        return ['mode' => $data['mode'], 'framework' => $data['framework'], 'python_app' => $data['python_app'] ?? null]
            + ($field === null ? [] : [$field => $data['version']]);
    }
}
