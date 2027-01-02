<?php

namespace App\Support;

use App\Actions\Server\ManageStorage;

/**
 * Czech wording for what the agent reports in English.
 *
 * The agent speaks English on purpose: its audit log and the server's own logs
 * stay greppable and searchable. What reaches the panel's screens goes through
 * here; a message nothing below recognises is shown as it came, so a new agent
 * error is never swallowed.
 */
final class AgentMessages
{
    /** Deploy steps, as the agent names them in "<step> failed". */
    private const STEPS = [
        'Fetch source' => 'Stažení kódu',
        'Link shared files' => 'Sdílené soubory',
        'Composer' => 'Composer',
        'PHP extensions' => 'Rozšíření PHP',
        'npm install' => 'Instalace npm balíčků',
        'npm run build' => 'Build assetů',
        'npm run build:ssr' => 'Build SSR (Inertia)',
        'Migrations' => 'Migrace databáze',
        'Storage link' => 'Odkaz na storage',
        'Optimize' => 'Optimalizace',
        'Asset map' => 'Asset map',
        'Cache warmup' => 'Příprava cache',
        'Virtualenv' => 'Virtualenv',
        'Python dependencies (uv.lock)' => 'Závislosti Pythonu (uv.lock)',
        'Python dependencies (pyproject.toml)' => 'Závislosti Pythonu (pyproject.toml)',
        'Python dependencies (requirements.txt)' => 'Závislosti Pythonu (requirements.txt)',
        'Static files' => 'Statické soubory',
        'Migrations (Alembic)' => 'Migrace (Alembic)',
    ];

    public static function cs(?string $message): ?string
    {
        if ($message === null || $message === '') {
            return $message;
        }
        $message = ConsoleText::tidy($message); // a command's own words, colours and all
        // In English the agent's own words are the message.
        if (function_exists('app') && app()->bound('translator') && app()->getLocale() === 'en') {
            return trim($message);
        }
        $m = trim($message);

        foreach (self::rules() as $pattern => $replace) {
            if (preg_match($pattern, $m, $match) === 1) {
                // Only the recognised part: an English tail after it ("; change it…") is dropped.
                return is_callable($replace) ? $replace($match) : preg_replace($pattern, $replace, $match[0]);
            }
        }

        return $m;
    }

    /** Why the Valkey console does not run a command (kv.exec), in Czech; else as it came. */
    private static function kvRefusal(string $command, string $why): string
    {
        $cs = match (true) {
            $why === 'holds the connection' => 'drží spojení otevřené, v konzoli nejde',
            str_starts_with($why, 'blocking: use ') => 'blokující příkaz, použijte '.substr($why, 14),
            $why === 'blocking' => 'blokující příkaz, v konzoli nejde',
            $why === 'replication belongs to the mirror' => 'replikaci řídí zrcadlo',
            $why === 'not available', $why === 'not a cluster' => 'v konzoli není k dispozici',
            $why === 'choose the database above the console' => 'databázi vyberte nad konzolí',
            $why === 'the panel signs in itself' => 'panel se přihlašuje sám',
            $why === 'not needed' => 'není potřeba',
            str_starts_with($why, 'each line runs on its own') => 'každý řádek běží samostatně (víc příkazů najednou: EVAL)',
            $why === 'blocks the server: use BGSAVE' => 'zablokuje server, použijte BGSAVE',
            str_starts_with($why, "the server's settings belong to the panel") => 'nastavení serveru patří panelu (Nastavení webu → Valkey), CONFIG GET jde',
            str_starts_with($why, 'modules come with the server') => 'moduly patří k serveru (Redis 8)',
            $why === 'restart it from the panel' => 'restartujte ho z panelu',
            default => null,
        };

        return $cs === null ? $command.': '.$why : $command.': '.$cs.'.';
    }

    /** @return array<string, string|callable(array<int, string>): string> */
    private static function rules(): array
    {
        $cs = fn (string $s) => self::cs($s);

        return [
            // Game servers
            // Game packages
            '/^manifest: (.+)$/' => fn ($m) => 'Manifest balíčku neplatí: '.$m[1],
            '/^game servers \[([\d ]+)\] run (.+): delete them first$/' => 'Balíček $2 používají herní servery (#$1): nejdřív je smažte.',
            '/^package (\S+) extends (\S+): remove it first$/' => 'Balíček $1 rozšiřuje hru $2: nejdřív odeberte jeho.',
            '/^package (\S+) is already built in$/' => 'Balíček $1 je vestavěný.',
            '/^the other server took over meanwhile or does not answer: this one stays fenced$/' => 'Druhý server mezitím převzal provoz nebo neodpovídá, tento zůstává odstavený.',
            // The server's own address (sys.set_address).
            '/^the server has no default IPv4 route$/' => 'Server nemá výchozí bránu IPv4.',
            '/^the network of (\S+) is not set up by ifupdown, NetworkManager or systemd-networkd$/' => 'Síť rozhraní $1 nespravuje ifupdown, NetworkManager ani systemd-networkd.',
            '/^the network of (\S+) is set up by netplan with NetworkManager: change it in \/etc\/netplan$/' => 'Rozhraní $1 nastavuje netplan přes NetworkManager: změňte ho v /etc/netplan.',
            '/^the address of (\S+) is already fixed in (\S+)$/' => 'Adresa rozhraní $1 už je pevně nastavená v souboru $2.',
            '/^the setting of (\S+) in (\S+) is not one the panel can change$/' => 'Nastavení rozhraní $1 v souboru $2 panel upravit neumí.',
            '/^(\S+) is set up in more than one file of .*$/' => 'Rozhraní $1 je nastavené ve více souborech v /etc/network.',
            '/^(\S+) is set up as (\S+) in (.+)$/' => 'Rozhraní $1 je nastavené jako $2 ($3).',
            '/^the other server of the mirror looks for this one at (\S+): .*$/' => 'Druhý server zrcadla hledá tento na $1: nastavte tuto adresu, nebo současnou.',
            "/^address: (\S+) is the mirror's floating IP, .*$/" => '$1 je plovoucí IP zrcadla, server potřebuje vlastní adresu.',
            "/^address: (\S+) is the other server's address$/" => '$1 je adresa druhého serveru.',
            "/^address: (\S+) is the network's or the broadcast address of (\S+)$/" => '$1 je adresa sítě nebo broadcast sítě $2.',
            '/^address: (\S+) is in use by another device \(MAC (\S+)\)$/' => 'Adresu $1 už používá jiné zařízení (MAC $2).',
            '/^gateway: another address in the network (\S+)$/' => 'Brána musí být jiná adresa v síti $1.',
            '/^dns: one to three IP addresses$/' => 'Zadejte jeden až tři DNS servery.',
            '/^dns: (\S+) is not an IPv4 address$/' => 'DNS server $1 není adresa IPv4.',
            '/^a change of the address is already running$/' => 'Změna adresy už probíhá.',
            '/^the mirror is changing roles: try again in a moment$/' => 'Zrcadlo právě přepíná role, zkuste to za chvíli.',
            '/^nobody confirmed the new address in time$/' => 'Panel se na nové adrese včas neozval, platí původní nastavení.',
            '/^the change was interrupted$/' => 'Změna se přerušila, platí původní nastavení.',
            '/^the new setting does not work: the gateway (\S+) does not answer$/' => 'S novým nastavením neodpovídá brána $1, platí původní.',
            '/^the new setting does not work: (.+)$/' => 'Nové nastavení nefunguje ($1), platí původní.',
            '/^package (\S+) is already installed from the catalog$/' => 'Balíček $1 je už nainstalovaný z katalogu.',
            "/^package (\\S+) is already the administrator's own$/" => 'Balíček $1 už je nahraný jako vlastní.',
            '/^the game (\S+) is already added by (\S+)$/' => 'Hru $1 už přidává balíček $2.',
            '/^extends: no installed package adds the game (\S+)$/' => 'Rozšiřuje hru $1, kterou žádný nainstalovaný balíček nepřidává.',
            '/^the variant (\S+) of (\S+) already exists \((\S+)\)$/' => 'Varianta $1 hry $2 už existuje (balíček $3).',
            '/^flavor (\S+): (.+) runs no (\S+) source$/' => 'Varianta $1: hra $2 neumí zdroj $3.',
            '/^id: a built-in package stays$/' => 'Vestavěný balíček nejde odebrat.',
            '/^no package (\S+)$/' => 'Balíček $1 není nainstalovaný.',
            '/^the catalog has no package (\S+)$/' => 'Katalog balíček $1 nenabízí.',
            "/^the catalog's signature does not match WSPanel's key: refused$/" => 'Podpis katalogu nesedí s klíčem WSPanelu: odmítnuto.',
            "/^WSPanel's game catalog is not reachable: (.+)$/" => 'Katalog herních balíčků WSPanelu není dostupný ($1).',
            "/^WSPanel's game catalog has no signature: (.+)$/" => 'Katalog herních balíčků WSPanelu nemá podpis ($1).',
            '/^the game catalog is not in a format this agent reads \(update WSPanel\)$/' => 'Katalog má novější formát, než tahle verze umí přečíst: aktualizujte WSPanel.',
            '/^no installed game package adds the (\S+) variant of (\S+) any more$/' => 'Variantu $1 hry $2 už žádný nainstalovaný balíček nepřidává.',
            '/^no installed game package adds (\S+) any more$/' => 'Hru $1 už žádný nainstalovaný balíček nepřidává.',
            '/^eula: .*$/' => 'Server Minecraftu se bez souhlasu s EULA nespustí.',
            '/^version: Minecraft before 1\.20\.5 .*$/' => 'Minecraft starší než 1.20.5 potřebuje Javu 17, kterou Debian 13 nemá.',
            '/^version: a world cannot go back to an older Minecraft$/' => 'Svět nejde vrátit na starší verzi Minecraftu.',
            '/^version: Minecraft (\S+) does not exist$/' => 'Minecraft $1 neexistuje.',
            '/^game: (.+) has no server for this processor \((\S+)\)$/' => 'Hra $1 nemá server pro tento procesor ($2).',
            '/^port (\d+) is used by game server (\d+)$/' => 'Port $1 už používá jiný herní server.',
            '/^port (\d+)\/(tcp|udp) is in use$/' => 'Port $1/$2 už na serveru něco používá.',
            '/^port: (\d+) is the panel\'s$/' => 'Port $1 používá panel, zvolte jiný.',
            '/^port: (\d+) is this server\'s own already$/' => 'Port $1 už server má jako svůj hlavní nebo pro konzoli.',
            '/^ports: at most (\d+)$/' => 'Nejvýš $1 dalších portů.',
            '/^port: 1025 to 65535$/' => 'Port musí být 1025 až 65535.',
            '/^port: game servers use (\d+) to (\d+).*$/' => 'Herní servery používají porty $1 až $2 (mimo 27000–27999 pro RCON).',
            '/^game server (\d+) does not exist$/' => 'Herní server na serveru neexistuje.',
            '/^(\S+) already has a dedicated (\S+) server \(\d+\)$/' => 'Web $1 už vyhrazený server tohoto enginu má.',
            '/^(\S+) has a dedicated database server \((\S+)\): delete it first$/' => 'Web $1 má vyhrazený databázový server; smažte nejdřív ten (Databáze → Servery).',
            '/^the dedicated server still holds databases \((.+)\): drop them first$/' => 'Ve vyhrazeném serveru jsou ještě databáze ($1); smažte nejdřív je.',
            '/^dedicated database server (\d+) does not exist$/' => 'Vyhrazený databázový server neexistuje.',
            '/^the database tools \(phpMyAdmin, Adminer\) do not manage MongoDB$/' => 'phpMyAdmin ani Adminer MongoDB nespravují; připojte se přes MONGODB_URI (např. MongoDB Compass přes SSH tunel).',
            '/^the panel\'s MongoDB administrator is not set up.*$/' => 'MongoDB nemá nastaveného správce panelu; doinstalujte engine znovu (Databáze → Servery).',
            '/^(\S+) is on the site\'s dedicated server: the database tools cannot reach it$/' => 'Databáze $1 je na vyhrazeném serveru webu; nástroje (phpMyAdmin, Adminer) se k ní nedostanou.',
            '/^the dedicated server does not answer: .*$/' => 'Vyhrazený databázový server neodpovídá (podrobnosti v journalu jeho služby).',
            '/^memory_mb: 256 to 262144$/' => 'Paměť: 256 až 262144 MB.',
            '/^game server (\d+) already exists$/' => 'Herní server už na serveru existuje.',
            '/^the game needs (\d+) GB of free disk, (\S+) has (\d+) GB$/' => 'Hra potřebuje $1 GB volného místa, na disku s $2 je jen $3 GB.',
            '/^game server (\d+) is being installed or updated(: wait until it ends)?$/' => 'Herní server se právě instaluje nebo aktualizuje: počkejte, až skončí.',
            '/^this game has no console the panel can use$/' => 'Tahle hra nemá konzoli, kterou by panel mohl použít.',
            '/^this game has no settings of its own here$/' => 'Tahle hra nemá v panelu vlastní nastavení.',
            '/^version: latest(.*)$/' => 'Ze Steamu jde nainstalovat jen nejnovější build.',
            '/^MongoDB has no server for Debian on arm64.*$/' => 'MongoDB pro Debian na procesorech arm64 server nevydává, nainstalovat jde jen na amd64 (x86-64).',
            '/^SteamCMD runs on amd64 only$/' => 'SteamCMD běží jen na procesorech amd64 (x86-64).',
            '/^downloading SteamCMD failed: (.+)$/' => 'Stažení SteamCMD selhalo: $1',
            '/^SteamCMD did not install app (\d+): (.*)$/s' => 'SteamCMD hru (aplikaci $1) nenainstaloval: $2',
            "/^installing SteamCMD's 32-bit libraries failed: (.+)$/" => 'Instalace 32bitových knihoven pro SteamCMD selhala: $1',
            '/^values: (\S+) is a secret \(secrets\)$/' => 'Hodnota $1 je tajná a posílá se zvlášť.',
            '/^values: (\S+): not in the form the game expects$/' => '$1: hodnota nemá tvar, jaký hra očekává.',
            '/^values: (\S+): a whole number (\S*)\.\.(\S*)$/' => '$1: celé číslo v rozsahu $2 až $3.',
            '/^values: (\S+): one of the offered values$/' => '$1: vyberte jednu z nabízených hodnot.',
            '/^(?:values|secrets): (\S+): one line without quotes, at most 128 characters$/' => '$1: jeden řádek bez uvozovek, nejvýš 128 znaků.',
            '/^values: (\S+) is required$/' => '$1 je povinné.',
            '/^installing Java (\d+) failed: .*$/s' => 'Instalace Javy $1 se nepodařila.',
            '/^downloading (.+) failed: .*checksum mismatch.*$/s' => 'Stažení $1 se nepodařilo: soubor neodpovídá otisku, který zveřejnil vydavatel. Nic se neinstalovalo.',
            '/^downloading (.+) failed: (.+)$/s' => 'Stažení $1 se nepodařilo: $2',
            '/^factorio (\S+): no published checksum$/' => 'Factorio $1 zatím nemá zveřejněný otisk, zkuste to později.',
            '/^the server does not answer on its console.*$/s' => 'Server na konzoli neodpovídá. Běží?',
            '/^command: one line.*$/' => 'Příkaz musí být jeden řádek, nejvýš 1000 znaků.',
            '/^values: (\S+) is the panel\'s$/' => 'Nastavení $1 spravuje panel (port, konzole RCON).',
            '/^values: (\S+) must be one line.*$/' => 'Nastavení $1 musí být jeden řádek, nejvýš 4096 znaků.',
            '/^name: a Minecraft player name.*$/' => 'Jméno hráče: 3 až 16 písmen, číslic nebo _.',
            '/^name: an IP address$/' => 'Zadejte IP adresu.',
            '/^id: a Minecraft server$/' => 'Jen u serveru Minecraftu.',
            '/^id: plugins need a Paper server.*$/' => 'Pluginy načítá jen Paper, Vanilla žádné.',
            '/^id: a Factorio server$/' => 'Jen u serveru Factoria.',
            '/^vars: (\S+) is the panel\'s.*$/' => 'Proměnnou $1 spravuje panel (databáze, Valkey, pošta, workery).',
            '/^vars: (\S+): a reference is written .*$/' => 'Odkaz v $1 není zapsaný správně. Patří sem třeba ${{ db.password }} nebo ${{ db.password | url }}.',
            '/^vars: (\S+): (\S+) has no value on this site$/' => 'Proměnná $1 odkazuje na $2, to ale web nemá (překlep, nebo vypnutá služba).',
            '/^\.env\.wspanel: (\S+): (\S+) has no value on this site$/' => 'Soubor .env.wspanel: $1 odkazuje na $2, to ale web nemá.',
            '/^shared\.(\S+) is used by (.+)$/' => 'Společnou hodnotu $1 používají weby: $2. Nejdřív ji odeberte z jejich Prostředí.',
            '/^env: (.+) of (\S+) hold values of former references; set or remove them first$/' => 'Web $2 má v .env hodnoty po zrušených odkazech: $1. Nejdřív je v Prostředí přepište nebo smažte.',
            '/^the protection of sites is off$/' => 'Ochrana webů je vypnutá.',
            '/^not blocked: (.+)$/' => 'Adresa $1 už není zablokovaná.',
            '/^the list of vulnerabilities cannot be downloaded: (.+)$/' => 'Seznam zranitelností se nepodařilo stáhnout: $1',
            '/^value: a shared value is not a reference itself$/' => 'Společná hodnota sama nemůže být odkaz.',
            '/^value: a secret is shown only after a new value is set$/' => 'Tajnou hodnotu lze změnit na zobrazovanou jen se zadáním nové hodnoty.',
            '/^vars: (\S+) must be one line.*$/' => 'Hodnota $1 musí být jeden řádek, nejvýš 8192 znaků.',
            '/^vars: the env file would exceed 64 KiB$/' => 'Soubor .env by byl větší než 64 KiB.',
            '/^auth\.json is not valid JSON$/' => 'Soubor auth.json webu není platný JSON (opravte ho v Souborech).',
            '/^command: not a quick command of this site$/' => 'Tento rychlý příkaz web nemá.',
            '/^version: Forge has no build for Minecraft (\S+)$/' => 'Forge pro Minecraft $1 nemá žádné sestavení.',
            '/^version: NeoForge has no build for Minecraft (\S+)$/' => 'NeoForge pro Minecraft $1 nemá žádné sestavení.',
            '/^the (fabric|forge) installer failed: (.*)$/s' => fn ($m) => 'Instalátor '.ucfirst($m[1]).' selhal: '.$m[2],
            '/^source: Hangar has Paper plugins only.*$/' => 'Hangar má jen pluginy pro Paper, módy jsou na Modrinthu.',
            '/^mods need a factorio\.com account.*$/' => 'Módy stahuje mod portál jen s účtem factorio.com: zadejte jméno a token v Nastavení serveru.',
            '/^name: (\S+) has no version for Factorio (\S+)$/' => 'Mód $1 nemá verzi pro Factorio $2.',
            '/^name: (\S+) has no file the panel can check$/' => 'Mód $1 nemá soubor s otiskem, panel ho neinstaluje.',
            '/^the mod portal: (.+)$/s' => 'Mod portál neodpovídá: $1',
            '/^values: (\S+) must be a whole number.*$/' => 'Nastavení $1 musí být celé číslo 0 až 1000000.',
            '/^server-settings\.json is not valid JSON.*$/s' => 'Soubor server-settings.json není platný JSON (opravte ho v Souborech).',
            '/^project: (.+) has no version for Minecraft (\S+) on Paper$/' => 'Plugin $1 nemá verzi pro Minecraft $2 (Paper).',
            '/^project: (.+) is downloaded from outside Hangar.*$/' => 'Plugin $1 se stahuje mimo Hangar a bez otisku, panel ho neinstaluje. Nahrát ho můžete ručně v Souborech.',
            '/^project: (.+) comes from (\S+), not the catalogue.*$/' => 'Plugin $1 se stahuje z $2, ne z úložiště katalogu: panel ho neinstaluje.',
            '/^downloading (.+) failed: .*checksum mismatch.*$/s' => 'Stažení $1 se nepodařilo: soubor neodpovídá otisku z katalogu. Nic se neinstalovalo.',
            '/^(Modrinth|Hangar): (.+)$/s' => 'Katalog $1 neodpovídá: $2',
            '/^memory_mb: (\d+) to 262144$/' => 'Paměť musí být $1 až 262144 MB.',
            '/^memory_mb: the game server would reserve (\d+) MB; this server has (\d+) MB of RAM and keeps (\d+) MB for the sites, databases and the panel, so a game server may use at most (\d+) MB$/' => 'Herní server by si vyhradil $1 MB. Server má $2 MB RAM a $3 MB drží pro weby, databáze a panel, jeden herní server tedy smí mít nejvýš $4 MB. Snižte jeho paměť, nebo ve Zdrojích zmenšete rezervu pro weby.',
            '/^memory: this game server needs (\d+) MB; the running ones \((.+)\) take (\d+) MB of the (\d+) MB game servers may use \((\d+) MB free\): stop one of them first$/' => 'Herní server potřebuje $1 MB, ale běžící servery ($2) zabírají $3 MB z $4 MB, které herní servery smějí použít (volných $5 MB). Nejdřív některý z nich zastavte.',
            '/^memory: this game server needs (\d+) MB and game servers may use (\d+) MB: lower its memory$/' => 'Herní server potřebuje $1 MB, ale herní servery smějí použít jen $2 MB. Snižte jeho paměť.',
            '/^reserve_mb: at least (\d+) MB stay for the sites, databases and the panel$/' => 'Pro weby, databáze a panel musí zůstat aspoň $1 MB.',
            '/^reserve_mb: this server has (\d+) MB of RAM; keeping (\d+) MB leaves the game servers nothing$/' => 'Server má $1 MB RAM; rezerva $2 MB by herním serverům nenechala nic.',
            '/^cpu_cores: 0 \(no cap\) to (\d+), the server\'s CPUs$/' => 'Strop CPU: 0 (bez stropu) až $1, počet procesorů serveru.',

            // Server → Systém, Procesy, Balíčky
            '/^pid: the process has already ended$/' => 'Proces už neběží.',
            '/^pid: this process cannot be ended from the panel$/' => 'Tento proces z panelu ukončit nejde.',
            '/^pid: a kernel thread$/' => 'Vlákno jádra ukončit nejde.',
            '/^pid: the agent or a task it runs.*$/' => 'Proces patří agentovi panelu nebo úloze, kterou právě provádí. Úlohu ukončete v panelu.',
            '/^name: the server or the panel needs (\S+) \(it would be removed too\)$/' => 'Balíček $1 potřebuje server nebo panel a odebral by se také.',
            '/^name: the server or the panel needs (\S+)$/' => 'Balíček $1 potřebuje server nebo panel, odebrat ho nejde.',
            '/^name: (\S+) cannot be (?:install|remov)ed \((.*)\)$/s' => 'Balíček $1 v repozitářích serveru není, nebo s ním apt nemůže pracovat.',
            '/^name: (\S+) is not installed$/' => 'Balíček $1 není nainstalovaný.',
            '/^size_mb: not enough free disk \(the swap file needs (\d+) MB.*$/' => 'Na disku není dost místa: swap potřebuje $1 MB a 1 GB musí zůstat volný.',
            '/^swap could not be switched off.*$/s' => 'Swap se nepodařilo vypnout, nejspíš by se jeho obsah nevešel do volné paměti.',
            '/^swap could not be switched on.*$/s' => 'Swap se nepodařilo zapnout (kontejner nebo souborový systém bez podpory swapových souborů).',
            '/^timezone: unknown time zone (\S+)$/' => 'Časové pásmo $1 neexistuje.',
            '/^hostname: invalid part .*$/' => 'Neplatný název serveru: jen malá písmena, číslice, pomlčky a tečky.',
            '/^path: not a directory$/' => 'Taková složka neexistuje.',
            '/^path: an absolute, clean path$/' => 'Zadejte celou cestu ke složce, např. /var/log.',

            '/^extension (\S+) is needed by (.+); remove those first$/' => 'Rozšíření $1 potřebuje $2. Odeberte nejdřív je (jinak by je apt odebral také).',
            '/^removing would also take (.+); remove those first$/' => 'Odebrání by vzalo i $1. Odeberte nejdřív je.',
            '/^the MSSQL drivers need Microsoft\'s ODBC driver: accept its licence \(EULA\) first$/' => 'Ovladače MSSQL potřebují ODBC ovladač Microsoftu: nejdřív přijměte jeho licenci (EULA).',
            '/^installing Microsoft\'s ODBC driver failed/' => 'Instalace ODBC ovladače Microsoftu selhala.',
            '/^installing PHP extensions failed/' => 'Instalace rozšíření PHP selhala.',
            '/^versions and install\/remove: at least one of each$/' => 'Vyberte aspoň jednu verzi PHP a jedno rozšíření.',

            '/^(horizon|pulsework) needs the site\'s Valkey.*$/' => 'Worker $1 potřebuje Valkey webu.',
            '/^worker (\S+) keeps its data in Valkey; remove it first$/' => 'Worker $1 má data ve Valkey: nejdřív ho odeberte, pak Valkey vypněte.',

            // The key browser (kv.*)
            '/^key not found.*$/' => 'Klíč neexistuje (možná mezitím vypršel nebo byl smazán).',
            '/^the (key|value) changed meanwhile.*$/' => 'Klíč se mezitím změnil: načtěte ho znovu a zkuste to znovu.',
            '/^the list changed meanwhile.*$/' => 'Seznam se mezitím změnil (fronta se hýbe): načtěte ho znovu a zkuste to znovu.',
            '/^a key of that name exists already$/' => 'Klíč s tímto názvem už existuje.',
            // The mirror
            '/^(?:the standby did not take over|the primary did not hand over): (.+)$/s' => fn (array $m) => (string) self::cs($m[1]),
            '/^the peer refused [a-z_]+: (.+)$/s' => fn (array $m) => (string) self::cs($m[1]),
            "/^(?:this standby has )?no copy of the primary's state yet.*$/" => 'Zrcadlo ještě nemá kopii stavu primáru: první synchronizace neskončila. Průběh ukazuje Server → Zrcadlo, přepněte po jejím dokončení.',
            "/^the (?:standby's )?replica of (.+?) is being seeded from the primary.*$/" => fn (array $m) => 'Zrcadlo ještě nemá všechna data ('.strtr($m[1], ['mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL', 'mongodb' => 'MongoDB', 'instances' => 'vyhrazený DB server']).' se plní z primáru). Nic se nezměnilo; přepněte, až se plnění dokončí.',
            "/^the standby's copy is not complete, nothing was switched and the primary serves on: (.+)$/s" => fn (array $m) => 'Přepnutí neproběhlo a primár obsluhuje dál: kopie na zrcadle není úplná ('.trim($m[1]).').',
            '/^the last sync: (.+)$/s' => fn (array $m) => 'Přepnutí neproběhlo, primár se vrátil do provozu: poslední synchronizace selhala ('.trim($m[1]).').',
            '/^the primary did not say where its databases ended$/' => 'Přepnutí neproběhlo, primár se vrátil do provozu: nepodařilo se zjistit poslední zápis v jeho databázích.',
            "/^the first copy of the sites' files has not finished.*$/" => 'První kopie souborů webů ještě neskončila. Počkejte na ni, nebo povýšení i tak potvrďte.',
            "/^the primary's web server still answers.*$/" => 'Webový server primáru stále odpovídá, selhalo jen spojení zrcadla. Nejdřív primár vypněte, nebo povýšení i tak potvrďte.',
            '/^automatic failover needs a witness.*$/' => 'Automatické přepnutí potřebuje aspoň jednoho svědka (bránu LAN nebo jiný server, který vidí oba uzly). Přidejte ho, nebo automatické přepnutí vypněte.',
            '/^another change of role is running$/' => 'Právě probíhá jiná změna role: počkejte, až skončí.',
            '/^the standby does not answer or is not a standby$/' => 'Zrcadlo neodpovídá, nebo druhý server není v roli zrcadla.',
            '/^the databases did not catch up with the primary within 5 minutes.*$/' => 'Databáze zrcadla nedohnaly primár do 5 minut, přepnutí neproběhlo. Primár znovu obsluhuje weby; zkontrolujte zpoždění v Server → Zrcadlo → Kopie.',
            "/^this server is the mirror's standby.*$/" => 'Tento server je záložní uzel zrcadla: jeho kopie je jen pro čtení. Změny dělejte na primáru.',
            '/^site (\S+) has no Valkey.*$/' => 'Web $1 nemá zapnutý Valkey (Nastavení webu → Valkey).',
            '/^(Valkey|Redis 8|Redis) of (\S+) is not running.*$/' => '$1 webu $2 neběží.',
            "/^the site's (Valkey|Redis 8|Redis) has no password file.*$/" => '$1 webu nemá soubor s heslem: uložte znovu jeho nastavení.',
            // Migration and import (kv.migrate, kv.import)
            "/^host: that is this site's own server$/" => 'To je vlastní server tohoto webu: zvolte jiný zdroj.',
            '/^host: a local or private address, which only the administrator may use$/' => 'Místní nebo privátní adresu (tento server, vnitřní síť) smí použít jen administrátor.',
            '/^host: a host name or an IP address$/' => 'Zadejte název serveru nebo IP adresu.',
            '/^from: another site than this one$/' => 'Zdrojem musí být jiný web než tento.',
            '/^cannot reach (\S+): (.+)$/' => 'Server $1 není dostupný ($2).',
            '/^TLS with (\S+): (.+)$/' => 'Šifrované spojení se serverem $1 selhalo: $2',
            '/^(\S+) does not answer as a Redis or Valkey server: (.+)$/' => 'Na $1 neodpovídá Redis ani Valkey ($2).',
            '/^(\S+:\d+): (?:WRONGPASS|ERR invalid password|ERR AUTH).*$/' => 'Server $1 odmítl přihlášení: špatné jméno nebo heslo.',
            '/^(\S+:\d+): NOAUTH.*$/' => 'Server $1 vyžaduje heslo.',
            '/^the snapshot cannot be read: (.+)$/s' => 'Snímek RDB nejde načíst: $1.',
            '/^no Valkey or Redis server is installed to read the snapshot$/' => 'Na serveru není nainstalovaný Valkey ani Redis, který by snímek načetl.',
            '/^the file is an RDB snapshot: import it as one$/' => 'Soubor je snímek RDB.',
            '/^the file is not an RDB snapshot$/' => 'Soubor není snímek RDB.',
            '/^the file is not a readable gzip: (.+)$/' => 'Soubor gzip nejde rozbalit: $1',
            '/^a JSON document \(ReJSON-RL\): this server has no JSON module$/' => 'Dokument JSON: tento server nemá modul JSON (umí to Redis 8 webu).',
            '/^export format (\d+): newer than this panel$/' => 'Export je z novější verze panelu (formát $1): nejdřív panel aktualizujte.',
            '/^the reply is larger than (\d+) MB.*$/' => 'Odpověď je větší než $1 MB: zeptejte se na méně (SCAN, GETRANGE, LRANGE s rozsahem).',
            '/^unbalanced quotes$/' => 'Neuzavřené uvozovky.',
            '/^a closing quote must be followed by a space$/' => 'Za uzavírací uvozovkou musí být mezera.',
            '/^empty command$/' => 'Zadejte příkaz.',
            '/^value: not valid JSON$/' => 'Hodnota není platný JSON.',
            '/^score: a number$/' => 'Skóre musí být číslo.',
            '/^(ACL|CLIENT \S+|XREAD|XREADGROUP)(?: … BLOCK)?: .*$/' => fn ($m) => match (true) {
                $m[1] === 'ACL' => 'ACL: uživatele serveru spravuje panel (ACL WHOAMI a ACL CAT jdou).',
                str_starts_with($m[1], 'CLIENT') => $m[1].': v konzoli nejde.',
                default => $m[1].' s BLOCK: blokující příkazy v konzoli nejdou.',
            },

            '/^the disk did not connect: (.+)$/s' => fn ($m) => 'Disk se nepřipojil: '.self::mountError($m[1]),
            '/^folder (\S+) does not exist: create it first$/' => 'Složka $1 neexistuje, nejdřív ji vytvořte.',
            '/^folder (\S+) is not a folder \(a symlink is refused\)$/' => '$1 není složka (symbolický odkaz nejde použít).',
            '/^folder (\S+) must belong to root and be writable by root only$/' => 'Složka $1 musí patřit uživateli root a nikdo jiný do ní nesmí zapisovat.',
            '/^folder (\S+) is on the system disk: mount the disk first$/' => 'Složka $1 leží na systémovém disku. Nejdřív připojte další disk k systému.',
            '/^folder (\S+) is in use by the system or WSPanel$/' => 'Složku $1 používá systém nebo WSPanel, zvolte jinou.',
            '/^folder (\S+) overlaps the disk (\S+) of (\S+): choose another for the backups$/' => 'Složka $1 se překrývá s diskem $2 webu $3. Pro zálohy zvolte jinou.',
            '/^folder (\S+) holds the backups of this server: choose another$/' => 'Ve složce $1 jsou zálohy serveru, zvolte jinou.',
            '/^folder (\S+) holds the data of this server: choose another$/' => 'Ve složce $1 jsou data serveru, zvolte jinou.',
            '/^folder (\S+) is not on a data disk of this server$/' => 'Složka $1 není na žádném datovém disku serveru.',
            '/^folder (\S+) is on another disk than when it was set up: save the storage again$/' => 'Složka $1 je na jiném disku než při nastavení. Zkontrolujte disky a úložiště znovu uložte.',
            '/^the disk\'s filesystem cannot keep files private: use ext4, XFS or Btrfs$/' => 'Souborový systém disku neumí oprávnění, zálohy by mohl číst kdokoli na serveru. Použijte ext4, XFS nebo Btrfs.',
            '/^folder (\S+) overlaps the disk (\S+) of (\S+): give each site a folder of its own$/' => 'Složka $1 se překrývá s diskem $2 webu $3. Dejte každému webu vlastní složku.',
            '/^folder (\S+) holds files that do not belong to the site: confirm giving them to it$/' => 'Ve složce $1 jsou soubory, které nepatří webu. Zapněte volbu Předat soubory webu.',
            '/^the disk (\S+) is not mounted on this server$/' => 'Disk $1 na tomto serveru není připojený.',
            '/^disk (\S+) already exists$/' => 'Disk $1 už existuje, zvolte jiný název složky.',
            '/^disk (\S+) does not exist$/' => 'Disk $1 neexistuje.',
            '/^a site has at most 10 disks$/' => 'Web může mít nejvýš 10 disků.',
            '/^installing (.+) failed: (.+)$/s' => 'Instalace $1 selhala: $2',
            '/^mail hosting is not installed.*$/' => 'Příjem pošty není nainstalovaný (Server → Moduly).',
            '/^domain (\S+) still has mailboxes$/' => 'Doména $1 má ještě schránky.',
            '/^mailbox (\S+) does not exist$/' => 'Schránka $1 neexistuje.',
            '/^mail domain (\S+) is not set up$/' => 'Doména $1 nemá na serveru poštu.',
            '/^(\S+) is an alias$/' => '$1 je alias, nemůže být i schránkou.',
            '/^(\S+) is a mailbox$/' => '$1 je schránka, nemůže být i aliasem.',

            // Site web-server rules (site.directives)
            '/^directives: the web server refused them$/' => 'Webserver pravidla odmítl, platí dál předchozí.',
            '/^directives: the web server could not read them$/' => 'Webserver pravidlům nerozumí, platí dál předchozí.',
            '/^directives: handler "([^"]+)" is not allowed$/' => 'Pravidla vedou na akci „$1“, kterou v pravidlech webu použít nejde.',
            '/^directives: matcher "([^"]+)" is not allowed$/' => 'Matcher „$1“ použít nejde.',
            '/^directives: request header (\S+) is set by the edge$/' => 'Hlavičku $1 nastavuje server sám, měnit ji nejde.',
            '/^directives: placeholder (\S+) is not allowed$/' => 'Zástupný symbol $1 (soubory, proměnné prostředí) použít nejde.',
            '/^directives: line (\d+): directive "([^"]+)" is not allowed.*$/' => 'Řádek $1: direktivu „$2“ v pravidlech webu použít nejde. Povolené: header, request_header, encode, rewrite, uri, redir, respond, error, abort, request_body, vars, map, handle, handle_path, route.',
            '/^directives: line (\d+): matcher "([^"]+)" is not allowed.*$/' => 'Řádek $1: matcher „$2“ použít nejde. Povolené: path, path_regexp, header, header_regexp, method, query, remote_ip, client_ip, protocol, not, host.',
            '/^directives: line (\d+): placeholder (\S+) is not allowed$/' => 'Řádek $1: zástupný symbol $2 (soubory, proměnné prostředí) použít nejde.',
            '/^directives: line (\d+): request header (\S+) is set by the edge$/' => 'Řádek $1: hlavičku $2 nastavuje server sám, měnit ji nejde.',
            '/^directives: line (\d+): matcher names starting with @wsp_ are the panel\'s$/' => 'Řádek $1: názvy matcherů začínající @wsp_ používá panel.',
            '/^directives: line (\d+): (.+)$/' => 'Řádek $1: $2',
            '/^directives: missing }$/' => 'Chybí uzavírací závorka }.',
            '/^directives: at most (\d+) KB$/' => 'Pravidla mohou mít nejvýš $1 KB.',

            // Backups of sites, off-site storage
            '/^the copy\'s signature does not match.*$/s' => 'Podpis kopie nesedí: zálohu nevytvořil tento server, nebo ji někdo v úložišti změnil. Nic se nestáhlo.',
            '/^connecting to the storage failed: (.+)$/s' => fn ($m) => 'Připojení k úložišti selhalo: '.$cs($m[1]),
            '/^the server\'s certificate is not trusted \((.*)\); its SHA-256 fingerprint is ([0-9A-F:]+).*$/s' => 'Certifikát serveru není důvěryhodný. Jeho otisk SHA-256 je $2 – pokud je to opravdu certifikát vašeho serveru, vložte otisk do pole „Otisk certifikátu“.',
            '/^the server does not offer TLS \(FTPS\).*$/s' => 'Server nenabízí šifrování (FTPS). Zapněte ho na serveru, nebo zvolte „Bez šifrování“, jde-li o důvěryhodnou vnitřní síť.',
            '/^FTP 530: .*$/s' => 'FTP server odmítl přihlášení: zkontrolujte uživatele a heslo.',
            '/^FTP 55[0-3]: (.*)$/s' => 'FTP server odmítl zápis nebo čtení (oprávnění či složka): $1',
            '/^FTP (\d+): (.*)$/s' => 'FTP server odpověděl chybou $1: $2',
            '/^NT_STATUS_LOGON_FAILURE.*$/' => 'SMB server odmítl přihlášení: zkontrolujte uživatele, heslo a doménu.',
            '/^NT_STATUS_BAD_NETWORK_NAME.*$/' => 'Sdílená složka na SMB serveru neexistuje.',
            '/^NT_STATUS_ACCESS_DENIED.*$/' => 'SMB server odepřel přístup (oprávnění ke sdílené složce).',
            '/^NT_STATUS_(CONNECTION_REFUSED|HOST_UNREACHABLE|IO_TIMEOUT|NETWORK_UNREACHABLE).*$/' => 'SMB server není dostupný (adresa, port 445, firewall).',
            '/^NT_STATUS_(NOT_SUPPORTED|INVALID_NETWORK_RESPONSE).*$/' => 'SMB server nepodporuje požadované šifrování SMB3; vypněte ho jen pro důvěryhodnou síť.',
            '/^(NT_STATUS_[A-Z_]+)$/' => 'SMB server odpověděl chybou $1.',
            '/^installing smbclient failed.*$/s' => 'Nepodařilo se nainstalovat smbclient (balíček Samba pro SMB).',
            '/^signing_key: .*$/' => 'Klíč pro ověření záloh musí mít 64 šestnáctkových znaků.',
            '/^tls_pin: .*$/' => 'Otisk certifikátu musí být SHA-256 (64 šestnáctkových znaků).',
            '/^the copy is larger than (\d+) GB.*$/' => 'Kopie je větší než $1 GB, nemůže to být záloha tohoto serveru.',
            '/^not enough disk space for a backup in (\S+): about (\d+) MB needed, (\d+) MB free, (\d+) MB are kept free for the server$/' => 'Na disku se složkou $1 není dost místa: záloha potřebuje asi $2 MB, volno je $3 MB a $4 MB zůstává jako rezerva pro server. Uvolněte místo, nebo zálohy přesuňte (Server → Disky a úložiště).',
            '/^the backup was stopped: the disk with (\S+) is nearly full \((\d+) MB free\)$/' => 'Záloha se zastavila: disk se složkou $1 je skoro plný (volno $2 MB).',
            '/^the disk with the backups is not connected \((\S+)\)$/' => 'Disk se zálohami není připojený ($1).',
            '/^the backups are being read .*$/' => 'Zálohy právě někdo čte (třeba stahuje). Zkuste to za chvíli.',
            '/^the backups are in use by another operation.*$/' => 'Se zálohami pracuje jiná operace. Zkuste to za chvíli.',
            '/^the backups are there already$/' => 'Zálohy už tam jsou.',
            '/^the disk with the data is not connected \((\S+)\)$/' => 'Disk s daty není připojený ($1).',
            '/^the data is there already$/' => 'Data už tam jsou.',
            '/^the data is in use by another operation.*$/' => 'S daty pracuje jiná operace. Zkuste to za chvíli.',
            '/^not enough room for the data on the disk with (\S+): it has (\d+) MB$/' => 'Na cílovém disku není dost místa: data mají $2 MB a část disku zůstává jako rezerva pro server.',
            '/^this server is taken out of the mirror\'s service: .*$/' => 'Server je v zrcadle odstavený. Data přesuňte, až bude zase obsluhovat.',
            '/^a move that did not finish left its service stopped.*$/' => 'Předchozí přesun nedoběhl a jeho služba stojí. Nejdřív restartujte agenta (systemctl restart panel-agent).',
            '/^folder (\S+) is a disk of its own inside (\S+)$/' => 'Ve složce $2 je připojený další disk ($1), takovou složku panel přesunout neumí.',
            '/^folder (\S+) is in use: something else than its service works in it$/' => 'Se složkou $1 pracuje i něco jiného než její služba. Ukončete to a zkuste to znovu.',
            '/^the service did not start with the moved data, which is back in its place: (.+)$/s' => fn ($m) => 'Služba se na novém disku nespustila, data jsou zpátky na původním místě a běží odtud. Důvod: '.$cs($m[1]),
            '/^disk (\S+) is not empty, or is not there$/' => 'Disk $1 není prázdný, nebo v serveru není. Nic se nezměnilo.',
            '/^disk (\S+) is used or set up already, or is not there$/' => 'Disk $1 už něco používá, je nastavený v /etc/fstab, nebo v serveru není. Nic se nezměnilo.',
            '/^disk (\S+) cannot be connected as it is \((\w+)\)$/' => fn ($m) => 'Disk '.$m[1].' takhle připojit nejde. '.__(ManageStorage::FOUND_WHY[$m[2]] ?? ManageStorage::FOUND_WHY['type']),
            '/^disk (\S+) could not be connected: .*$/' => 'Disk $1 se nepodařilo připojit: jeho souborový systém může být poškozený nebo nebyl čistě odpojený. Data na něm panel neměnil a připojení zrušil.',
            '/^the copying of printers is set on the primary$/' => 'Kopírování tiskáren se nastavuje na primáru.',
            '/^disk (\S+) is not the one that was chosen.*$/' => 'Pod názvem $1 je teď jiný disk, než jste vybrali. Načtěte stránku znovu. Nic se nezměnilo.',
            '/^disk (\S+) is seen twice \(as (\S+) too\).*$/' => 'Disk $1 je vidět dvakrát (i jako $2), vede k němu víc cest. Takový disk panel připravit neumí.',
            '/^disk (\S+) is failing \(SMART\).*$/' => 'Disk $1 podle SMART selhává. Vyměňte ho.',
            '/^disk (\S+) holds data the panel does not know$/' => 'Na disku $1 jsou data, která panel nezná. Pokud z něj opravdu nic nepotřebujete, zapněte „Smazat i neznámá data“. Nic se nezměnilo.',
            '/^disk (\S+) cannot be formatted \((\w+)\)$/' => fn ($m) => 'Disk '.$m[1].' naformátovat nejde. '.__(ManageStorage::USED_WHY[$m[2]] ?? $m[2]),
            '/^disk (\S+) is needed \((\w+) ?(.*)\)$/' => fn ($m) => ManageStorage::staysText($m[2], $m[3]) ?? 'Disk '.$m[1].' potřebuje systém, odpojit nejde.',
            '/^disk (\S+) is being used by (.+)$/' => 'Disk $1 právě používá: $2. Ukončete to a zkuste to znovu. Disk zůstal připojený.',
            '/^disk (\S+) could not be disconnected.*$/' => 'Disk $1 se nepodařilo odpojit, něco s ním ještě pracuje. Zůstal připojený.',
            '/^no disk is connected at (\S+)$/' => 'Ve složce $1 už žádný disk připojený není.',
            '/^the kernel of this server does not know (\S+)$/' => 'Jádro tohoto serveru neumí souborový systém $1. Vyberte jiný. Nic se nezměnilo.',
            '/^partition (\S+) cannot be deleted: .*$/' => 'Část $1 smazat nejde, žádná část před ní by se o její místo nezvětšila.',
            '/^partition (\S+) is deleted, but .*$/' => 'Část $1 je smazaná, ale systém to pozná až po restartu serveru.',
            '/^the system still sees the old partitions of (\S+): .*$/' => 'Systém ještě vidí staré oddíly disku $1. Restartujte server a naformátujte ho znovu.',
            '/^the parts do not fit the disk$/' => 'Části se na disk nevejdou. Na poslední musí zbýt aspoň 1 GB.',
            '/^parts: each needs a folder of its own$/' => 'Každá část potřebuje vlastní složku, která neleží v jiné z nich.',
            '/^parts: .*$/' => 'Každá část musí mít aspoň 1 GB.',
            '/^disk (\S+) is in use$/' => 'Disk $1 něco používá. Nic se nezměnilo.',
            '/^disk (\S+) cannot be read.*$/' => 'Disk $1 nejde přečíst, může být vadný.',
            '/^the disk could not be mounted at (\S+)$/' => 'Disk se nepodařilo připojit do složky $1.',
            '/^mount: a folder of its own outside the system.*$/' => 'Disk připojte do vlastní složky mimo systémové, například /data.',
            '/^the room for (\S+) is not what was shown.*$/' => 'Nevyužité místo pro $1 se mezitím změnilo. Načtěte stránku znovu. Nic se nezměnilo.',
            '/^partition (\S+) is larger now, but the system sees it only after a restart.*$/' => 'Oddíl $1 je zvětšený, ale systém to pozná až po restartu. Restartujte server a potom disk zvětšete znovu.',
            '/^the filesystem of (\S+) did not grow$/' => 'Souborový systém $1 se nezvětšil.',
            '/^(.+); the partition table is as it was$/s' => fn ($m) => 'Oddíly disku se nepodařilo změnit, tabulka oddílů je beze změny. Důvod: '.$cs($m[1]),
            '/^(.+); the partition table could not be put back \((.+)\), it is kept in (\S+)$/s' => fn ($m) => 'Oddíly disku se nepodařilo změnit a tabulku oddílů se nepodařilo vrátit. Server nerestartujte, původní tabulka je uložená ve složce '.$m[3].'. Důvod: '.$cs($m[1]),
            '/^the partition table did not change as it should have$/' => 'tabulka oddílů se změnila jinak, než měla',
            '/^another move is running$/' => 'Jiný přesun ještě běží.',
            '/^folder (\S+) is not empty$/' => 'Složka $1 není prázdná.',
            '/^folder (\S+) must be a real folder that only root can change$/' => 'Složku $1 smí měnit jen root (a nesmí to být odkaz).',
            '/^folder (\S+) holds the copies of the backups$/' => 'Ve složce $1 jsou kopie záloh.',
            '/^the copy of (.+) is damaged: the new disk may be failing$/' => 'Kopie souboru $1 je poškozená, nový disk může být vadný. Data zůstala na původním místě.',
            '/^off-site storage is not set up$/' => 'Úložiště záloh není nastavené (Server → Úložiště záloh).',
            '/^the storage refused a test upload: (.+)$/s' => fn ($m) => 'Úložiště odmítlo zkušební nahrání: '.$cs($m[1]),
            '/^upload to (\S+) failed: (.+)$/s' => fn ($m) => 'Nahrání do úložiště '.$m[1].' selhalo: '.$cs($m[2]),
            '/^AccessDenied: .*$/s' => 'Přístup odepřen: zkontrolujte access key, secret key a oprávnění k bucketu.',
            '/^NoSuchBucket: .*$/s' => 'Bucket neexistuje (zkontrolujte název, region a adresování path-style).',
            '/^SignatureDoesNotMatch: .*$/s' => 'Podpis nesedí: zkontrolujte secret key a region.',
            '/^InvalidAccessKeyId: .*$/s' => 'Access key úložiště nezná.',
            '/^(\S+) is already on the server$/' => 'Záloha $1 už na serveru je.',
            '/^file: not a backup of this site or database$/' => 'Tohle není záloha tohoto webu ani databáze.',
            '/^the site holds more than (\d+) GB, too much for a backup$/' => 'Web má víc než $1 GB, na zálohu je to příliš.',
            '/^choose files, databases or both$/' => 'Zvolte soubory, databáze nebo obojí.',
            '/^the backup belongs to another site$/' => 'Záloha patří jinému webu.',
            '/^not a site backup.*$/' => 'Soubor není záloha webu.',
            '/^the backup holds no files$/' => 'Záloha neobsahuje soubory.',
            '/^backup before restore failed, nothing restored: (.+)$/s' => fn ($m) => 'Zálohu před obnovou se nepodařilo vytvořit, nic se neobnovilo: '.$cs($m[1]),
            '/^restore failed, nothing changed \(backup before restore: (\S+)\): (.+)$/s' => fn ($m) => 'Obnova selhala, nic se nezměnilo (záloha před obnovou: '.$m[1].'): '.$cs($m[2]),
            '/^restore of database (\S+) failed \(backup before restore: (\S+)\): (.+)$/s' => fn ($m) => 'Obnova databáze '.$m[1].' selhala (záloha před obnovou: '.$m[2].'): '.$cs($m[3]),
            '/^reading the site\'s files failed: (.+)$/s' => fn ($m) => 'Čtení souborů webu selhalo: '.$cs($m[1]),
            '/^endpoint: https is required.*$/' => 'Adresa úložiště musí být https (http jen na tomto serveru).',
            '/^download failed: (.+)$/s' => fn ($m) => 'Stažení selhalo: '.$cs($m[1]),

            // Deploy
            '/^the new release did not answer; visitors never left the previous one$/' => 'Nová verze neodpovídala, k návštěvníkům se nedostala. Web běží dál na předchozí.',
            '/^release (\S+) does not answer; visitors stay on (\S+)$/' => 'Release $1 neodpovídá, návštěvníci zůstávají na $2.',
            '/^the site\'s settings changed meanwhile; not switching$/' => 'Nastavení webu se během nasazení změnilo, web proto zůstal na předchozí verzi. Spusťte deploy znovu.',
            '/^the new release did not answer; switched back$/' => 'Nová verze neodpovídala, web běží dál na předchozí.',
            '/^(.+) failed$/' => fn ($m) => isset(self::STEPS[$m[1]])
                ? 'Krok „'.self::STEPS[$m[1]].'“ selhal. Podrobnosti jsou v logu deploye.'
                : 'Selhalo: '.$m[1].'.',
            '/^a deploy of (\S+) is (?:already )?running$/' => 'Deploy webu $1 už běží.',
            '/^deploy is not configured for (\S+)/' => 'Deploy webu $1 není nastavený (Deploy → Nastavení).',
            '/^no repository is set for (\S+); it deploys only artifacts from CI/' => 'Web $1 nemá nastavený repozitář, nasazuje se jen z CI. Repozitář doplňte v Deploy → Nastavení.',
            '/^no repository is set for (\S+)$/' => 'Web $1 nemá nastavený repozitář (Deploy → Nastavení).',
            '/^no release before (\S+)$/' => 'Před releasem $1 už žádný starší není.',
            '/^rollback failed: (.+)$/' => fn ($m) => 'Rollback selhal: '.$cs($m[1]),
            '/^git ls-remote failed: (.*)$/' => fn ($m) => 'Repozitář se nepodařilo zkontrolovat: '.self::git($m[1]),
            '/^artifact is larger than 1 GB$/' => 'Balík z CI je větší než 1 GB.',
            '/^artifact expands to more than (\d+) GB$/' => 'Balík z CI se rozbalí na víc než $1 GB.',
            '/^artifact is not gzip/' => 'Balík z CI není .tar.gz.',
            '/^unpacking the artifact failed: (.+)$/' => fn ($m) => 'Balík z CI se nepodařilo rozbalit: '.$cs($m[1]),
            '/^ref: tag, branch or commit$/' => 'Neplatný tag, větev nebo commit.',
            '/^repo: /' => 'Neplatná adresa repozitáře: použijte https://host/cesta, git@host:cesta nebo ssh://git@host/cesta (bez hesla v URL, použijte deploy klíč).',
            '/^branch: invalid name$/' => 'Neplatný název větve.',

            // Sites
            '/^site (\S+) does not exist$/' => 'Web $1 na serveru neexistuje.',
            '/^site (\S+) already exists/' => 'Web $1 už na serveru existuje.',
            '/^system user (\S+) already exists$/' => 'Systémový uživatel $1 už existuje.',
            '/^site (\S+) has no env file$/' => 'Web $1 nemá soubor .env.',
            '/^mode: site already runs in (\S+)/' => 'Web už běží v režimu $1.',
            '/^php-fpm (\S+) config invalid, not reloading: (.+)$/' => 'Konfigurace PHP-FPM $1 je neplatná, nic se nezměnilo: $2',
            '/^(.+) config invalid, not reloading: (.+)$/' => 'Konfigurace $1 je neplatná, nic se nezměnilo: $2',
            '/^unit (\S+) invalid, not installing: (.+)$/' => 'Unita $1 je neplatná, nic se nenainstalovalo: $2',
            '/^switched to (.+), but (.+) failed: (.+)$/' => 'Přepnuto na $1, ale dokončení selhalo: $3',
            '/^no free port in (\d+)-(\d+)$/' => 'Na serveru není volný port v rozsahu $1–$2.',
            '/^reload: not supported for (.+)$/' => 'Službu $1 nejde jen znovu načíst, použijte restart.',
            '/^source: framework log exists only for Laravel and Symfony$/' => 'Log frameworku mají jen weby Laravel a Symfony.',

            // Databases
            '/^(MariaDB|PostgreSQL|mariadb|postgresql) is not installed on this server$/' => fn ($m) => self::engine($m[1]).' není na serveru nainstalovaná.',
            '/^database (\S+) already exists$/' => 'Databáze $1 už existuje.',
            '/^database (\S+) does not exist$/' => 'Databáze $1 neexistuje.',
            '/^writing credentials to (\S+) failed, database removed again/' => 'Údaje se nepodařilo zapsat do .env webu $1, databáze byla zase odstraněna.',
            '/^password changed, but writing it to (\S+) failed/' => 'Heslo je změněné, ale do .env webu $1 se nepodařilo zapsat. Nastavte ho znovu.',
            '/^pre-restore snapshot failed, nothing restored/' => 'Záloha před obnovou selhala, nic se neobnovilo.',
            '/^restore failed \(snapshot before restore: (\S+)\)/' => 'Obnova selhala. Stav před obnovou je uložený v záloze $1.',
            '/^dump (\S+) failed/' => 'Záloha databáze $1 selhala.',
            '/^backup (\S+) not found$/' => 'Záloha $1 neexistuje.',
            '/^tool: phpMyAdmin supports MariaDB only; use Adminer$/' => 'phpMyAdmin umí jen MariaDB, pro PostgreSQL použijte Adminer.',
            '/^(phpmyadmin|adminer) is not installed$/' => fn ($m) => ($m[1] === 'phpmyadmin' ? 'phpMyAdmin' : 'Adminer').' není nainstalovaný.',
            '/^PostgreSQL configuration not found in (.+)$/' => 'Konfigurace PostgreSQL nebyla nalezena ($1).',
            '/^allow: (.+) means everyone; use anywhere$/' => '$1 znamená všechny adresy, zvolte „Kdokoli z internetu“.',
            '/^allow: (.+) is not an IP address or network$/' => '$1 není IP adresa ani síť.',
            '/^creating the TLS certificate failed/' => 'TLS certifikát databáze se nepodařilo vytvořit.',
            '/^allow: MariaDB accepts single IPv6 addresses only, not (\S+)$/' => 'MariaDB umí z IPv6 jen jednotlivé adresy, ne síť $1.',
            '/^the firewall \(ufw\) is not active; an allowlist needs it$/' => 'Firewall (UFW) neběží. Povolené adresy bez něj nastavit nejde.',

            // SSH, mail, DNS, certificates, firewall
            '/^keys: at least one public key or a password is required$/' => 'Zadejte veřejný klíč, nebo nastavte heslo.',
            '/^keys: RSA keys must be at least 2048 bits/' => 'RSA klíč musí mít aspoň 2048 bitů (lepší je ssh-ed25519).',
            '/^keys: each key must start with a supported type/' => 'Klíč musí začínat podporovaným typem (ssh-ed25519, ecdsa-sha2-*, ssh-rsa, sk-*).',
            '/^keys: (?:invalid base64 key data|key data does not match its type)$/' => 'Veřejný klíč je poškozený, zkopírujte ho znovu celý.',
            '/^no DKIM key for (\S+)$/' => 'Doména $1 zatím nemá DKIM klíč.',
            '/^OpenDKIM is not installed/' => 'OpenDKIM není nainstalovaný.',
            '/^local DNS \(PowerDNS\) is not installed on this server/' => 'Lokální DNS (PowerDNS) není na serveru nainstalované (Server → Moduly).',
            // Modules taken away (Server → Moduly)
            '/^the local DNS server still has zones \((.+)\): delete them first.*$/' => 'Lokální DNS server má ještě zóny ($1): nejdřív je smažte (Síť → DNS).',
            '/^PowerDNS does not answer, so its zones cannot be checked.*$/' => 'PowerDNS neodpovídá, takže nejde ověřit, že už nemá žádné zóny: nejdřív ho spusťte.',
            '/^mail domains are left \((.+)\): delete them first.*$/' => 'Zbývají poštovní domény ($1): nejdřív je smažte (Pošta → Domény).',
            '/^profiling is on for (.+): switch it off first.*$/' => 'Profilování je zapnuté u webů $1: nejdřív ho vypněte (Nastavení webu → Výkon a ladění).',
            '/^Python (\S+) runs (.+): move them to another version or delete them first$/' => 'Na Pythonu $1 běží $2: nejdřív je přepněte na jinou verzi, nebo smažte.',
            '/^CNAME is not allowed at the zone apex$/' => 'CNAME nejde použít na kořeni zóny (@).',
            '/^CNAME: exactly one target$/' => 'CNAME může mít jen jeden cíl.',
            '/^the local CA does not exist yet/' => 'Interní certifikační autorita zatím neexistuje. Vznikne s prvním interním certifikátem.',
            '/^cert: does not cover (\S+)$/' => 'Certifikát neplatí pro doménu $1.',
            '/^cert: not valid now \(valid (.+)\)$/' => 'Certifikát teď neplatí (platnost $1).',
            '/^port (\d+) is protected/' => 'Port $1 je chráněný (SSH/HTTP/HTTPS), z panelu ho nejde zavřít.',
            '/^schedule: expected 5 fields/' => 'Rozvrh potřebuje 5 polí: minuta hodina den měsíc den_v_týdnu.',
            '/^schedule: use either day of month or day of week, not both$/' => 'V rozvrhu použijte buď den v měsíci, nebo den v týdnu, ne obojí.',
            '/^kind: artisan needs a Laravel site$/' => 'Příkaz artisan jde jen u webu Laravel.',
            '/^kind: console needs a Symfony site$/' => 'Příkaz bin/console jde jen u webu Symfony.',

            // FrankenPHP update
            '/^checksum mismatch/' => 'Stažená binárka nesedí s kontrolním součtem z GitHubu, nic se nezměnilo.',
            '/^after the update (.+) did not run; the previous binary was restored$/' => 'Po aktualizaci se $1 nespustil, vrátila se předchozí verze.',
            '/^GitHub publishes no sha256 digest/' => 'GitHub k této verzi nezveřejnil kontrolní součet, instalace bez ověření se odmítá.',

            // Low level: commands and HTTP
            '/^(\S+): exit status (\d+)$/' => 'Příkaz $1 skončil chybou (kód $2).',
            '/connection refused/i' => fn () => 'Server spojení odmítl (nic na portu neposlouchá).',
            '/dial unix \S+\.sock: connect: no such file or directory/' => fn () => 'Proces webu neběží (aplikace neotevřela svůj socket).',
            '/(Client\.Timeout|deadline exceeded|i\/o timeout)/' => fn () => 'Vypršel časový limit, web neodpověděl včas.',
            '/no such host/' => fn () => 'Doménu se nepodařilo přeložit (DNS).',
            '/^HTTP (\d{3})$/' => 'Web vrátil HTTP $1.',
            // Last: the console's refusals ("MONITOR: holds the connection"), anything else as it came.
            '/^([A-Z]+): (.+)$/' => fn ($m) => self::kvRefusal($m[1], $m[2]),
        ];
    }

    /** What mount or rclone said, in words: the usual causes first. */
    private static function mountError(string $detail): string
    {
        return match (true) {
            str_contains($detail, 'error(13)'), str_contains($detail, 'Permission denied'), str_contains($detail, '530 '), str_contains($detail, 'unable to authenticate') => 'server odmítl přihlášení (uživatel nebo heslo). Podrobnosti: '.$detail,
            str_contains($detail, 'error(2)'), str_contains($detail, 'No such file'), str_contains($detail, '550 ') => 'sdílená složka nebo cesta neexistuje. Podrobnosti: '.$detail,
            str_contains($detail, 'error(112)'), str_contains($detail, 'error(115)'), str_contains($detail, 'could not connect'), str_contains($detail, 'Host is down'), str_contains($detail, 'connection refused'), str_contains($detail, 'i/o timeout'), str_contains($detail, 'no route to host') => 'server není dostupný (adresa, port nebo firewall). Podrobnosti: '.$detail,
            str_contains($detail, 'error(95)'), str_contains($detail, 'Operation not supported') => 'server tuto verzi SMB nepodporuje, zkuste jinou. Podrobnosti: '.$detail,
            default => $detail,
        };
    }

    private static function engine(string $name): string
    {
        return str_starts_with(strtolower($name), 'maria') ? 'MariaDB' : 'PostgreSQL';
    }

    /** git's own messages, for the usual causes. */
    private static function git(string $detail): string
    {
        return match (true) {
            str_contains($detail, 'Permission denied (publickey)') => 'server nemá do repozitáře přístup. Přidejte deploy klíč do Gitu (Deploy → Další → Deploy klíč).',
            str_contains($detail, 'Repository not found'), str_contains($detail, 'does not appear to be a git repository') => 'repozitář neexistuje nebo k němu server nemá přístup.',
            str_contains($detail, 'Could not resolve host') => 'adresu Git serveru se nepodařilo přeložit (DNS).',
            str_contains($detail, 'Host key verification failed') => 'neznámý klíč Git serveru.',
            default => $detail,
        };
    }
}
