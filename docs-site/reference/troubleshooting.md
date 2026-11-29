---
description: Řešení nejčastějších problémů ve WSPanelu – web, procesy a workery, deploy, GitHub, pošta, SSH a SFTP a samotný panel, vždy příznak, příčina a oprava.
---

# Řešení problémů

Nejčastější problémy seřazené podle oblasti. U každého najdete, jak se
projevuje, čím bývá způsobený a jak ho opravit.

::: tip Doporučení
Než začnete hledat, podívejte se na **Přehled**. V části, co vyžaduje
pozornost, panel ukazuje spadlé služby, neodpovídající weby, problémy
s certifikáty, chyby deploye a plný disk.
:::

## Web

### Místo aplikace se ukazuje úvodní stránka „Web běží“

**Příčina:** aplikace na web ještě nedorazila. U Laravelu, Symfony a Node
ještě neproběhl deploy, u čistého PHP jste ještě nenahráli soubory.

**Oprava:**
1. Na detailu webu v části **Přístup** zkontrolujte **Poslední deploy**.
2. Spusťte deploy, nebo nahrajte soubory čistého PHP webu přes SFTP do
   složky `public_html/`. Viz [Soubory, SSH a SFTP](/sites/files).

### Web má stav „Neodpovídá“ nebo vrací chybu 500

**Příčina:** aplikace padá. U Laravelu nejčastěji chybí `APP_KEY` nebo jiná
hodnota v `.env`.

**Oprava:**
1. Na detailu webu otevřete **Logy**: PHP chyby a log aplikace ukážou
   konkrétní chybu.
2. U webu v režimu worker nebo Node otevřete tabulku **Procesy** →
   aplikace → **Log**.
3. Opravte `.env` (viz [Proměnné prostředí](/sites/environment)) nebo kód
   a nasaďte znovu.

### Prohlížeč hlásí chybu certifikátu

**Příčina:** certifikát Let's Encrypt nešel vydat. Doména nemíří na server,
nebo je zavřený port 80 či 443.

**Oprava:**
1. Na záložce DNS webu spusťte **Kontrola DNS** a opravte záznamy, které
   nemíří na server.
2. V **Síť → SSL** se podívejte na poslední chybu vydání certifikátu.
3. Zkontrolujte, že firewall serveru i poskytovatele pouští porty 80 a 443.

Po opravě DNS se certifikát vydá sám do několika minut. Viz
[Domény a HTTPS](/sites/domains-ssl).

### Změna souboru nahraného přes SFTP se neprojevila

**Příčina:** PHP drží zkompilovaný kód v paměti (zapnutá volba
**Produkční OPcache (nekontrolovat změny souborů)**), nebo Laravel cachuje
konfiguraci a routy (`artisan optimize`).

**Oprava:**
- Na detailu webu zvolte **Restartovat**.
- U Laravelu po změně `.env` spusťte deploy, nebo přes SSH
  `php artisan optimize`.

## Procesy a workery

### Worker padá a znovu se restartuje

**Příčina:** obvykle chybějící nastavení Valkey/Redis
(`REDIS_HOST=127.0.0.1`), chybějící tabulka `jobs` (neproběhly migrace)
nebo chyba v kódu.

**Oprava:**
1. Na detailu webu v tabulce **Procesy** otevřete u workeru **Log**.
2. Opravte příčinu (spusťte migrace, doplňte `.env`, opravte kód).
3. Zvolte **Reset po chybách a spustit**.

### Worker čeká na deploy

**Příčina:** aplikace ještě není nasazená, chybí `artisan` nebo
`bin/console`.

**Oprava:** nic nedělejte. Po prvním deployi se worker spustí sám.

### Horizon píše „Worker STOPPED Interrupted“

**Příčina:** při nastavení `balance => auto` Horizon sám přidává a ubírá
workery. Hláška tedy chybu neznamená.

**Oprava:** není potřeba, pokud se služba v **Server → Služby** opakovaně
nerestartuje.

### Po deployi zůstávají služby workerů FrankenPHP webu ve stavu *failed*

**Příčina:** starší verze panelu spouštěla workery webu ve FrankenPHP
způsobem, který padal (`status=11/SEGV`).

**Oprava:** aktualizujte panel. První deploy po aktualizaci workery
přenastaví. Staré záznamy o chybách smažete na serveru příkazem
`systemctl reset-failed`.

### Reverb nebo Valkey webu poslouchá na portu pod 1024

To je záměr, ne chyba: port pod 1024 může obsadit jen služba daného webu,
takže ho nezabere jiný web. Viz [Bezpečnost](/server/security).

## Deploy

Celý log každého deploye najdete na záložce **Deploy**: v **Historie**
klikněte na řádek.

| Příznak | Příčina a oprava |
|---|---|
| „Composer failed“ | v logu je výstup composeru. Obvykle chybí rozšíření PHP (doinstalujte v [Server → PHP](/sites/php)), nebo selhal skript `post-install-cmd`. |
| „the new release does not answer: 500“ | nová verze aplikace padá, web zůstal na předchozí. Na detailu webu → **Logy** najdete chybu; nejčastěji chybí `APP_KEY` nebo jiná hodnota v `.env`. |
| „Permission denied (publickey)“ při stahování repozitáře | deploy klíč webu není u repozitáře. Přidejte ho, viz [Deploy z Gitu](/deploy/git). |
| Deploy nejde spustit, web je vypnutý | web nejdřív zapněte. |
| „Web nemá nastavený repozitář, nasazuje se jen z CI“ | v **Nastavení deploye** chybí repozitář. Deploy z Gitu i automatický deploy ho potřebují, balík z CI ne. |
| `storage:link`: „link already exists“, nahrané soubory nejsou vidět | repozitář obsahuje `public/storage/.gitignore`. Soubor z repozitáře odeberte, panel složku nahradí odkazem. |
| V releasu jsou soubory `._*` | balík byl zabalený příkazem `tar` na macOS. Balte s `COPYFILE_DISABLE=1 tar …`. |

Převod existující aplikace (CI build, `.env`, `public/storage`, workery
FrankenPHP) popisuje [Převod existujícího projektu](/deploy/existing-project).

### Napojení na GitHub

| Hláška | Oprava |
|---|---|
| GitHub odmítl token | token vypršel nebo byl zrušen. Vložte nový v **Účet → Integrace** volbou **Použít osobní token**. |
| „Neplatný nebo prošlý návrat z GitHubu“ | návrat z GitHubu z jiné relace nebo podruhé. Klikněte na **Připojit GitHub** znovu. |
| „Nic k připojení“ | instalaci aplikace v organizaci musí schválit vlastník, aplikace u účtu není nainstalovaná, nebo v instalaci nespravujete žádný repozitář. |
| „nemáte na GitHubu práva správce“ | k repozitáři nemáte roli Admin, nebo ho instalace aplikace nezahrnuje. Po nápravě klikněte znovu na **Propojit s GitHubem**. |
| Repozitář chybí v seznamu | u aplikace: na GitHubu **Spravovat přístup** a přidejte ho do instalace; u tokenu: rozšiřte *Repository access*. Seznam se obnovuje po 5 minutách. |
| `key is already in use` | klíč webu už je u repozitáře nebo jinde jako deploy klíč, což GitHub nedovolí. Odeberte ho tam (*Settings → Deploy keys*) a napojte znovu. |
| „GitHub odmítl adresu webhooku: panel není dostupný z internetu“, nebo webhook hlásí chyby doručení | GitHub na panel nevidí. Zvolte kontrolu repozitáře každou minutu: deploy proběhne do minuty po pushi. |
| GitHub při vytváření aplikace vrací HTTP 503 nebo 504 | aplikace na GitHubu možná vznikla, jen GitHub nevydal klíče. Zvolte **Dokončit vytvoření aplikace** (kód platí hodinu), později **Mám už aplikaci na GitHubu** s klíči z jejího nastavení. Aplikaci nezakládejte znovu. |
| GitHub aplikace se nepodařila vytvořit | název aplikace je na GitHubu obsazený, nebo kód vypršel. Změňte název nebo postup opakujte. |
| Deploy se v GitHubu neukazuje | build z CI s commitem, který v repozitáři není, se přeskočí. Jinak počkejte minutu. |

Víc v [Napojení na GitHub](/deploy/github).

## Pošta

### E-mail z webu nedorazil

1. **Odesílá web poštu ven?** Ve stavu, kdy web poštu zachytává, je zpráva
   v Mailpitu, ne u příjemce.
2. **Najděte zprávu v logu:** **Pošta → Odesílání z webů → Log pošty**,
   hledejte adresu příjemce.

   | V logu | Příčina a oprava |
   |---|---|
   | `status=deferred` a `Connection timed out` | poskytovatel blokuje odchozí port 25. Nastavte odesílání přes relay (SMTP poskytovatele). |
   | `status=bounced` a `SPF`, `DKIM` nebo `DMARC` | chybí nebo nesedí DNS záznamy domény. Doplňte je podle panelu. |
   | `Sender address rejected: not owned by user` | odesílatel není z domény webu. Web smí odesílat jen za svou doménu. |

Viz [Odesílání z webů](/mail/sending) a
[Doručitelnost a antispam](/mail/deliverability).

### Notifikace panelu e-mailem nechodí

Server poštu ven nedoručí (blokovaný port 25, chybí PTR). Nastavte
[externí SMTP](/server/notifications#external-smtp).

## SSH a SFTP

### „Permission denied“

**Příčina:** přístup není zapnutý, klíč nebo heslo nesedí, špatné
uživatelské jméno, nebo vás zablokoval fail2ban.

**Oprava:**
1. Na detailu webu → **Nastavení** → **Přístup** zkontrolujte, že je
   SSH/SFTP zapnuté a je vložený správný klíč nebo nastavené heslo.
2. Uživatel je `web_<doména>` s podtržítky místo teček a pomlček, např.
   `web_example_com`.
3. Po 5 chybných pokusech fail2ban zablokuje IP adresu na hodinu. Uvolníte
   ji v **Zabezpečení → Fail2ban** tlačítkem **Odblokovat**.

### Účet jen pro SFTP nejde použít přes `ssh`

To je záměr. Potřebujete-li shell, zvolte u webu přístup SSH i SFTP
(v balíčku klienta musí být povolený).

## Panel

### „Agent není dostupný“

**Příčina:** služba agenta neběží, takže panel nemůže na serveru nic
provést.

**Oprava:** na serveru jako root zkontrolujte stav a log agenta:

```sh
systemctl status panel-agent
journalctl -u panel-agent -n 100
```

Agenta znovu spustíte příkazem `systemctl restart panel-agent`. Weby mezitím
běží dál.

### Zamkl jsem se z panelu

Omezili jste **Přístup k panelu** a vaše adresa se změnila. Postup přes SSH
tunel je v [Bezpečnosti](/server/security#panel-access).

### Kde najdu, co panel na serveru udělal?

V **Zabezpečení → Audit**, celý log je na serveru
v `/var/log/panel-agent/audit.log`.

### Užitečné příkazy na serveru

Jako root:

```sh
systemctl list-units 'wspanel-*'                       # procesy a workery webů
journalctl -u wspanel-web_example_com-queue -n 100     # log workeru webu
journalctl -u panel-proxy -n 100                       # certifikáty, proxy
postqueue -p                                           # fronta pošty
pdnsutil list-all-zones                                # zóny lokálního DNS
```

## Související

- [Vytížení a logy](/server/monitoring)
- [Časté dotazy](/reference/faq)
- [Procesy a workery](/sites/workers)
- [Jak deploy funguje](/deploy/overview)
