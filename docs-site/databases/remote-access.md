---
description: Databázové servery ve WSPanelu – heslo superuživatele root a postgres, přístup k databázím z internetu, jeho rizika a bezpečnější SSH tunel pro DBeaver, TablePlus a příkazovou řádku.
---

# Servery a vzdálený přístup

Stránka **Hosting → Databáze → Servery** ukazuje databázové servery (MariaDB,
PostgreSQL) a jejich nastavení. Odtud nastavíte heslo superuživatele,
povolíte připojení z vlastního počítače a doinstalujete další engine.

Ve výchozím stavu jsou databáze dostupné jen ze serveru samotného. Weby se
připojují lokálně a na ničem z této stránky nezávisí.

## Co stránka ukazuje

U každého enginu uvidíte:

- verzi a port (MariaDB `3306`, PostgreSQL `5432`),
- **Kdo se může připojit**: jen tento server, vybrané adresy, nebo kdokoli,
- stav **Superuživatele**: má, nebo nemá heslo,
- hotový příkaz pro **SSH tunel**,
- tlačítka phpMyAdmin / Adminer **· všechny databáze** (viz
  [Databáze](/databases/overview#phpmyadmin-a-adminer)).

## Heslo superuživatele (root / postgres)

Po instalaci nemá superuživatel `root` (MariaDB) ani `postgres` (PostgreSQL)
heslo. Přihlásit se jím jde jen přímo na serveru. Heslo potřebujete, jen pokud
se chcete jako superuživatel připojit z vlastního klienta (TablePlus, DBeaver,
DataGrip…) nebo z jiného serveru.

1. Na kartě enginu zvolte **Nastavit heslo** (nebo **Změnit heslo**, pokud už
   heslo má).
2. Vyberte jednu z možností:
   - **Vygenerovat silné heslo**: zobrazí se jednou po uložení,
   - **Zadat vlastní**: 16–128 znaků, písmena, číslice a interpunkce bez
     uvozovek, zpětného lomítka, backticku a mezer,
   - **Zrušit heslo (jen ze serveru)**: přihlášení superuživatele po síti
     přestane fungovat.
3. Uložte.

Panel heslo neukládá. Sám se k databázím připojuje jinou cestou, takže správa
databází na hesle nezávisí a jeho únik ji nerozbije.

::: warning Pozor
Superuživatel smí všechno: číst a měnit všechny databáze, zakládat a mazat
databáze i uživatele. Heslo chraňte stejně jako přístup na server. Pro běžnou
práci s databází jednoho webu raději použijte údaje této databáze.
:::

## Přístup z internetu

Tlačítko **Přístup z internetu** na kartě enginu určuje, kdo se smí
k databázovému serveru připojit po síti.

| Volba | Co se stane |
|---|---|
| **Jen tento server** (výchozí) | port je ve firewallu zavřený; ze svého počítače se připojíte přes [SSH tunel](#ssh-tunel-bez-otevreni-portu) |
| **Vybrané adresy** | port se otevře jen pro zadané IP adresy a sítě (kancelář, VPN, CI), nejvýš 50 položek, jedna na řádek |
| **Kdokoli z internetu** | port je otevřený celému internetu; je potřeba potvrdit, že rozumíte riziku, a panel na to upozorňuje na **Přehledu** |

V obou otevřených režimech platí:

- připojení jde **jen šifrovaně (TLS)**; nešifrované přihlášení po síti server
  odmítne,
- přihlásí se **vlastníci databází** (stejné jméno a heslo jako v `.env` webu)
  a superuživatel `root` / `postgres`, pokud má nastavené heslo,
- opakovaně chybná přihlášení zablokuje **fail2ban** (5 pokusů za 10 minut
  znamená blokaci na hodinu),
- weby na serveru se dál připojují lokálně a změna je neovlivní.

::: danger Nevratné
Volba **Kdokoli z internetu** znamená, že roboti začnou během minut zkoušet
hesla. Uniklé heslo pak stačí ke čtení i smazání dat a únik už nejde vzít zpět.
Používejte ji jen se silnými hesly a jen když nejde použít **Vybrané adresy**
nebo SSH tunel.
:::

### Připojení přes internet

Jako adresu serveru použijte doménu panelu:

```sh
# MariaDB
mariadb -h panel.example.com -u root -p --ssl

# PostgreSQL
psql "host=panel.example.com user=postgres dbname=postgres sslmode=require"
```

MariaDB používá vlastní certifikát serveru (self-signed). Jeho otisk SHA-256
najdete na kartě enginu v **Servery**. V grafických klientech (DBeaver,
TablePlus) zapněte SSL a buď ověřujte certifikát podle otisku, nebo zvolte
režim *require* bez ověření certifikátu.

## SSH tunel bez otevření portu

Bezpečnější cesta pro práci z vlastního počítače je SSH tunel. Port databáze
zůstane zavřený a spojení jde šifrovaně přes SSH.

::: info Poznámka
Tunel jde přes **účet správce serveru** (například `root`, nebo jiného
správce, pokud je přihlášení roota přes SSH zakázané). Účty webů tunely
otevírat nesmí.
:::

### Z příkazové řádky

Spusťte tunel a nechte ho běžet:

```sh
ssh -N -L 3306:127.0.0.1:3306 root@server.example.com     # MariaDB
ssh -N -L 5432:127.0.0.1:5432 root@server.example.com     # PostgreSQL
```

V jiném terminálu se připojte k `127.0.0.1`:

```sh
mariadb -h 127.0.0.1 -P 3306 -u <databáze> -p
psql "host=127.0.0.1 port=5432 user=<databáze> dbname=<databáze>"
```

Pokud je port na vašem počítači obsazený (běží tam vlastní MariaDB nebo
PostgreSQL), změňte první číslo, například `-L 13306:127.0.0.1:3306`,
a připojte se na port `13306`. Hotový příkaz pro váš server ukazuje karta
enginu v **Servery**.

### DBeaver

1. Vytvořte nové připojení (MariaDB nebo PostgreSQL).
2. Na hlavní záložce zadejte host `127.0.0.1`, port `3306` / `5432`, jméno
   a heslo databáze.
3. Na záložce **SSH** zapněte tunel přes SSH: host je váš server, uživatel
   účet správce, ověření klíčem.
4. Otestujte připojení.

### TablePlus

1. Vytvořte nové připojení a zvolte typ (MariaDB nebo PostgreSQL).
2. Host `127.0.0.1`, port `3306` / `5432`, jméno a heslo databáze.
3. Zvolte připojení **přes SSH** (Over SSH): server, uživatel správce
   a soukromý klíč.
4. Uložte a připojte se.

### Jakými údaji se přihlásit

- **Údaji databáze webu** (jméno a heslo z `.env` webu). Vidíte jen tuto
  databázi.
- **Superuživatelem** `root` / `postgres`, ale jen pokud má heslo. Bez hesla
  se superuživatel tunelem nepřihlásí, jen přímo na serveru.

## Řešení problémů

**Klient hlásí, že server vyžaduje šifrování.** Při připojení přes internet
zapněte v klientovi SSL / TLS. Přes SSH tunel šifrování v klientovi není
potřeba.

**Připojení po několika pokusech přestalo fungovat úplně.** Vaši adresu nejspíš
zablokoval fail2ban kvůli chybným heslům. Počkejte hodinu, nebo adresu odblokujte
v **Zabezpečení → Fail2ban**.

**Superuživatel se nepřihlásí přes tunel.** Nemá heslo. Nastavte mu ho
(**Nastavit heslo**), nebo použijte údaje databáze webu.

**SSH tunel odmítne účet webu.** Účty webů tunely otevírat nesmí. Použijte účet
správce serveru.

## Související

- [Databáze](/databases/overview)
- [MongoDB a vyhrazené servery](/databases/mongodb)
- [Bezpečnost](/server/security)
- [Soubory, SSH a SFTP](/sites/files)
