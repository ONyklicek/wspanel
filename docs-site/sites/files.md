---
description: Správce souborů v panelu, editor kódu a přístup k souborům webu přes SSH a SFTP.
---

# Soubory, SSH a SFTP

K souborům webu se dostanete dvěma cestami: přímo v panelu na záložce **Soubory**, nebo vlastním programem přes SFTP a SSH. Soubory webu jsou vždy vaše: panel je nezamyká a upravit je můžete kdykoli.

Každý web má vlastního systémového uživatele `web_<doména>` (například `web_example_com`). Správce souborů v panelu i přihlášení přes SSH/SFTP pracují jako tento uživatel a vidí jen jeho web.

## Správce souborů

Otevřete detail webu a záložku **Soubory**. Správce souborů pracuje jen v domovské složce webu `/srv/sites/<doména>`; jinam se nedostane, ani přes symbolické odkazy nebo `..`.

Umí:

- procházet složky (**Nahoru** vás vrátí o úroveň výš),
- **Nahrát** soubory, víc najednou, každý do 512 MB,
- **Stáhnout** soubor,
- vytvořit **Nový soubor** a **Nová složka**,
- **Přejmenovat / přesunout**,
- změnit **Oprávnění** (osmičkově, např. `644` pro soubory a `755` pro složky),
- **Smazat** soubor nebo složku i s obsahem,
- **Zabalit do zip** vybrané soubory a **Rozbalit sem** archiv `.zip`.

### Editor kódu

Soubor otevřete kliknutím (nebo **Upravit**). Editor se chová jako v IDE:

- zvýraznění syntaxe pro PHP, JavaScript, CSS, HTML, JSON, YAML, Markdown, SQL, `.env` a další,
- čísla řádků, sbalování bloků, více kurzorů,
- hledání a nahrazování (<kbd>Ctrl</kbd>/<kbd>⌘</kbd> + <kbd>F</kbd>),
- tlačítko **Naformátovat** (<kbd>Shift</kbd> + <kbd>Alt</kbd> + <kbd>F</kbd>) srovná kód: PHP do stylu PSR-12, dále JavaScript, CSS, HTML, JSON, YAML a Markdown.

Upravit jde soubor do 2 MB, uložit do 900 kB. Větší soubory a velké přenosy jsou pohodlnější přes SFTP.

::: info Poznámka
Když soubor mezitím změnil někdo jiný (deploy, nahrání přes SFTP), panel uložení odmítne, aby se cizí změna nepřepsala. Soubor otevřete znovu a úpravu zopakujte.
:::

### Úprava .env

Tlačítko **Upravit .env** (u Symfony **Upravit .env.local**) otevře sdílenou konfiguraci webu ve složce `shared`. Platí pro všechny releasy. Aplikace a workery ji načtou po restartu webu. Proměnné jde spravovat i přehledněji, viz [Proměnné prostředí](/sites/environment).

## Kam ukládat změny

Aplikace běží ze složky `current`, což je odkaz na aktuální release. Každý deploy vytvoří nový release a `current` přepne na něj.

| Co měníte | Kam to patří |
|---|---|
| kód aplikace | do Gitu, na server se dostane deployem |
| `.env`, nahrané soubory, `storage` | do složky `shared`, přežije každý deploy |
| rychlá oprava na serveru | do `current`, ale příští deploy ji přepíše |

::: tip Doporučení
Ruční úpravy v `current` berte jako dočasné. Co má zůstat, zapište do repozitáře. Jak deploy pracuje s releasy, popisuje [Jak deploy funguje](/deploy/overview).
:::

Struktura složky webu:

```
/srv/sites/example.com/
  current -> releases/<release>   # běžící verze
  public_html -> current/public   # jen u Čistého PHP: sem nahrávejte přes SFTP
  releases/                       # jednotlivé releasy
  shared/
    .env                          # konfigurace (Symfony: .env.local)
    storage/                      # Laravel: nahrané soubory, cache, logy
  logs/php-error.log              # chyby PHP
  tmp/                            # dočasné soubory, sessions
```

Z internetu je přístupná jen složka `current/public/` (u Node a Python webů `current/`). Soubory mimo ni návštěvník neotevře.

::: warning Pozor
Při produkčním nastavení OPcache se změna PHP souborů projeví až po restartu webu (**Další → Restartovat**).
:::

## Zapnutí SSH a SFTP

Přístup je ve výchozím stavu vypnutý. Zapnete ho takto:

1. Otevřete detail webu a **Nastavení → Přístup → SSH / SFTP** (nebo **Další → SSH / SFTP** na přehledu webu).
2. V poli **Přístup** zvolte úroveň (viz tabulka níže).
3. V poli **Heslo** zvolte, jak se budete přihlašovat heslem.
4. Do pole **Veřejné klíče** vložte své veřejné klíče, jeden na řádek.
5. Uložte. Když jste zvolili **Vygenerovat heslo**, panel ho teď ukáže. Zkopírujte si ho, znovu ho neuvidíte.

| Přístup | Co umožňuje |
|---|---|
| **Vypnuto** | žádné přihlášení (výchozí) |
| **Jen SFTP** | přenos souborů bez shellu; pro nahrávání webu a správu souborů |
| **SSH + SFTP** | shell s `php` a `node` ve verzi webu, `composer`, `npm`, `git`, `mc` a `nano` |

| Heslo | Význam |
|---|---|
| **Bez hesla (jen klíče)** | přihlásit se jde jen klíčem |
| **Vygenerovat heslo** / **Vygenerovat nové** | panel vytvoří heslo a jednou ho zobrazí; neukládá ho |
| **Zadat vlastní** | vlastní heslo, alespoň 12 znaků |
| **Ponechat současné** | heslo se nemění |
| **Zrušit (jen klíče)** | heslo se zruší, zůstane přihlášení klíčem |

Klíč i heslo můžete mít zároveň. Klíč je bezpečnější.

::: info Poznámka
Změna nastavení ukončí běžící SSH relace webu. U klientů rozhoduje o tom, zda smí mít shell, jejich balíček, viz [Klienti a balíčky](/clients/overview).
:::

### Vytvoření klíče

Pokud SSH klíč ještě nemáte, vytvořte ho na svém počítači (Linux, macOS i Windows 10 a novější):

```sh
ssh-keygen -t ed25519 -C "jmeno@pocitac"
```

Do panelu vložte obsah veřejné části, souboru `~/.ssh/id_ed25519.pub`. Vypadá takto:

```
ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA… jmeno@pocitac
```

Soukromý klíč (`id_ed25519` bez přípony) nikomu neposílejte a do panelu ho nevkládejte.

## Připojení

Přesný příkaz pro váš web najdete na přehledu webu v části **Přístup**, připravený ke zkopírování. Vypadá takto:

```sh
sftp -P 22 web_example_com@panel.example.com
ssh  -p 22 web_example_com@panel.example.com
```

Pro opakované připojení si můžete přidat záznam do `~/.ssh/config`:

```ini
Host example
    HostName panel.example.com
    Port 22
    User web_example_com
    IdentityFile ~/.ssh/id_ed25519
```

Pak stačí `ssh example` nebo `sftp example`.

### Grafické programy

FileZilla, WinSCP, Cyberduck a další nastavte takto:

| Pole | Hodnota |
|---|---|
| Protokol | SFTP (ne FTP) |
| Server | adresa z části **Přístup** |
| Port | 22 (nebo port z části **Přístup**) |
| Uživatel | `web_<doména>` |
| Ověření | heslo, nebo soubor se soukromým klíčem |

::: tip Doporučení
WinSCP a FileZilla umí soukromý klíč OpenSSH načíst přímo. Pokud program chce formát `.ppk`, převede ho PuTTYgen.
:::

### Kde jste po přihlášení

Po přihlášení jste v adresáři webu:

- `public_html/` (Čisté PHP) nebo `current/public/`: veřejné soubory,
- `shared/.env`: konfigurace a přístupové údaje,
- `logs/`: chyby PHP.

## Záměrná omezení

Účet webu je oddělený od zbytku serveru:

- Přesměrování portů ani tunely nejsou povolené. Přes účet webu se nedostanete k databázím ani k jiným webům.
- Klíče spravuje jen panel. Uživatel si v shellu klíč sám nepřidá; přidejte ho v **Veřejné klíče**.
- Opakované chybné přihlášení zablokuje IP adresu: po 5 pokusech na 1 hodinu. Blokované adresy najdete v části [Bezpečnost](/server/security).
- Co uživatel dělá v shellu, panel nezaznamenává do auditu.

## Přihlášení správce serveru (root)

Jak se přihlašuje správce serveru (root), určila volba při instalaci:

- **Heslem i klíčem** (výchozí v průvodci),
- **Jen klíčem**. Tuto volbu průvodce nabídne, až když má root (nebo jiný správce se `sudo`) SSH klíč; jinak si ho nejdřív vyžádá.

Neinteraktivní instalace bez klíče správce nic nepovolí navíc. Heslo pro roota zůstane jen tehdy, když ho server měl už před instalací (typicky VPS s heslem od poskytovatele). Server, kde se root heslem přihlásit nemohl, zůstane jen s klíči a instalace na to na konci upozorní.

Volbu změníte opakovanou instalací:

```sh
sudo wspanel-install --yes --ssh-password=yes   # heslem i klíčem
sudo wspanel-install --yes --ssh-password=no    # jen klíčem
```

## Řešení problémů

### Nejde se přihlásit jako root heslem

Server přijímá od správců jen klíč; SSH klient hlásí `Authentication that can continue: publickey`. Přihlaste se konzolí VPS u poskytovatele a buď přidejte klíč:

```sh
mkdir -p /root/.ssh && chmod 700 /root/.ssh
echo 'ssh-ed25519 AAAA… vas-klic' >> /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
```

nebo povolte heslo: spusťte `wspanel-install` a v části SSH zvolte *Heslem i klíčem* (neinteraktivně `sudo wspanel-install --yes --ssh-password=yes`).

### Připojení náhle přestalo fungovat

Pravděpodobně jste několikrát zadali špatné heslo a vaše IP adresa je na hodinu zablokovaná. Počkejte, nebo adresu odblokujte v části [Bezpečnost](/server/security).

### Změna souboru se na webu neprojevila

- Upravili jste soubor v `current` a mezitím proběhl deploy, který ho přepsal novým releasem.
- PHP drží starou verzi v OPcache: restartujte web.

## Související

- [Proměnné prostředí](/sites/environment)
- [Jak deploy funguje](/deploy/overview)
- [Zálohy a obnova](/sites/backups)
- [Bezpečnost](/server/security)
