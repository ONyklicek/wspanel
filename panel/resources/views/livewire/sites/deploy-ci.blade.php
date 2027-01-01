@php
    $php = ! $framework->isNode() && ! $framework->isPython();
    $build = match (true) {
        $framework === \App\Enums\Framework::Laravel => "composer install --no-dev --optimize-autoloader --no-interaction\n          npm ci && npm run build",
        $framework === \App\Enums\Framework::Symfony => "APP_ENV=prod composer install --no-dev --optimize-autoloader --no-interaction\n          APP_ENV=prod php bin/console asset-map:compile",
        $framework->isNode() => 'npm ci && npm run build',
        $framework->isPython() => "test ! -f package.json || (npm ci && npm run build)\n          # .venv a závislosti Pythonu nainstaluje server (uv)",
        default => 'composer install --no-dev --optimize-autoloader --no-interaction',
    };
    // GitHub's own ${{ }} cannot be written inside Blade's: the echo would end at its braces.
    $gh = fn (string $name) => '${{ '.$name.' }}';
@endphp
<div class="space-y-4 text-sm">
    @unless ($enabled)
        <p class="rounded-lg bg-warning-50 p-3 text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">{{ __('CI zatím nemá přístup: zaškrtněte') }} <strong>{{ __('Vytvořit CI token') }}</strong> {{ __('níže a uložte (je oddělený od secretu webhooku a zobrazí se jen jednou).') }}</p>
    @endunless
    <p>{{ __('Do repozitáře přidejte secret') }} <code>WSPANEL_TOKEN</code> (hodnota = CI token) a jeden z workflow do <code>.github/workflows/deploy.yml</code>{{ __('. Workflow počká na výsledek: když deploy selže nebo se vrátí zpět, selže i Action.') }}</p>

    <div>
        <h3 class="font-medium">{{ __('A) Release → server nasadí tag (build běží na serveru)') }}</h3>
        <pre class="mt-2 max-h-80 overflow-auto rounded-lg bg-gray-950 p-4 font-mono text-xs text-gray-100 select-all">name: Deploy
on:
  release:
    types: [published]
concurrency: deploy
jobs:
  deploy:
    runs-on: ubuntu-latest
    steps:
      - name: Deploy {{ $gh('github.event.release.tag_name') }}
        env:
          URL: {{ $base ?? 'https://…/api/deploy/…' }}
          TOKEN: {{ $gh('secrets.WSPANEL_TOKEN') }}
        run: |
          resp=$(curl -sS --fail-with-body -X POST "$URL" -H "Authorization: Bearer $TOKEN" \
            -H 'Content-Type: application/json' -d '{"ref":"{{ $gh('github.event.release.tag_name') }}"}') || { echo "panel: $resp"; exit 1; }
          status_url=$(echo "$resp" | jq -r .status_url)
          for i in $(seq 120); do
            st=$(curl -sS --fail-with-body "$status_url" -H "Authorization: Bearer $TOKEN") || { echo "panel: $st"; exit 1; }
            s=$(echo "$st" | jq -r .status); echo "deploy: $s"; [ "$s" = success ] && exit 0
            [ "$s" = running ] || { echo "$st" | jq -r '.error // empty'; exit 1; }; sleep 5
          done; exit 1</pre>
    </div>

    <div>
        <h3 class="font-medium">{{ __('B) Build v GitHub Actions → na server jde hotový balík') }}</h3>
        <p class="text-gray-500 dark:text-gray-400">{{ __('Server nic nebuildí: composer a npm proběhnou v CI, panel balík jen rozbalí, propojí sdílené soubory') }}@if ($framework === \App\Enums\Framework::Laravel){{ __(', spustí migrace a optimize') }}@elseif ($framework === \App\Enums\Framework::Symfony){{ __(', spustí migrace a cache:warmup') }}@endif {{ __('a přepne web. Max. 512 MB.') }}</p>
        <pre class="mt-2 max-h-96 overflow-auto rounded-lg bg-gray-950 p-4 font-mono text-xs text-gray-100 select-all">name: Build and deploy
on:
  release:
    types: [published]
concurrency: deploy
jobs:
  deploy:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
@if ($php)
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
@endif
      - uses: actions/setup-node@v4
        with:
          node-version: 24
      - name: Build
        run: |
          {!! $build !!}
      - name: Package
        run: tar --exclude=.git --exclude=node_modules -czf /tmp/build.tar.gz .
      - name: Deploy
        env:
          URL: {{ $base ? $base.'/artifact' : 'https://…/api/deploy/…/artifact' }}
          TOKEN: {{ $gh('secrets.WSPANEL_TOKEN') }}
        run: |
          resp=$(curl -sS --fail-with-body -X POST "$URL" -H "Authorization: Bearer $TOKEN" \
            -F artifact=@/tmp/build.tar.gz -F ref={{ $gh('github.ref_name') }} -F commit={{ $gh('github.sha') }}) || { echo "panel: $resp"; exit 1; }
          status_url=$(echo "$resp" | jq -r .status_url)
          for i in $(seq 120); do
            st=$(curl -sS --fail-with-body "$status_url" -H "Authorization: Bearer $TOKEN") || { echo "panel: $st"; exit 1; }
            s=$(echo "$st" | jq -r .status); echo "deploy: $s"; [ "$s" = success ] && exit 0
            [ "$s" = running ] || { echo "$st" | jq -r '.error // empty'; exit 1; }; sleep 5
          done; exit 1</pre>
    </div>
    <p class="text-gray-500 dark:text-gray-400">{{ __('Bez releasů? Místo') }} <code>on: release</code> {{ __('použijte') }} <code>on: push: branches: [main]</code> {{ __('a pošlete') }} <code>{"ref":"{{ $gh('github.sha') }}"}</code>{{ __('. Bez workflow stačí v okně Webhook zvolit „Nový release nebo tag“ a nastavit webhook v GitHubu.') }}</p>
</div>
