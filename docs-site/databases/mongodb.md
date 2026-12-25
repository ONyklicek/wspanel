---
description: MongoDB ve WSPanelu – instalace, databáze pro weby, zálohy a prohlížení přes SSH tunel – a vyhrazený databázový server MariaDB nebo PostgreSQL pro jeden web.
---

# MongoDB a vyhrazené servery

Tato stránka popisuje dvě volitelné možnosti nad rámec běžných databází:
dokumentovou databázi **MongoDB** a **vyhrazený databázový server** pro web,
který potřebuje být od ostatních úplně oddělený.

## MongoDB

::: info Poznámka
MongoDB je volitelný engine. Zapnete ho v **Hosting → Databáze → Servery →
Doinstalovat engine → MongoDB**. Instalace běží na pozadí.

MongoDB jde nainstalovat jen na server s architekturou amd64. Pro Debian na
arm64 ho jeho výrobce nevydává.
:::

Panel instaluje MongoDB 8.0 z oficiálního repozitáře MongoDB. Aktualizace pak
chodí stejně jako u ostatních systémových balíčků. Spolu s ním se nainstaluje
PHP rozšíření `mongodb` pro všechny verze PHP na serveru.

Server poslouchá jen na `127.0.0.1:27017` a každé připojení vyžaduje
přihlášení.

### Založení databáze MongoDB

1. Otevřete **Hosting → Databáze → Nová databáze**.
2. Jako **Engine** vyberte MongoDB.
3. Vyberte **Web** a zadejte **Název (i uživatel)**.
4. Potvrďte.

Každá databáze má vlastníka se stejným jménem a náhodným heslem. Vlastník
smí pracovat jen se svou databází.

S připojeným webem se do jeho `.env` zapíšou dvě proměnné:

```ini
MONGODB_URI=mongodb://<databáze>:<heslo>@127.0.0.1:27017/<databáze>?authSource=<databáze>
MONGODB_DATABASE=<databáze>
```

Hlavní databáze aplikace (`DB_CONNECTION` a další) zůstane, jak je. MongoDB
tak typicky slouží vedle MariaDB nebo PostgreSQL. Proměnné čte například
Laravel s balíčkem `mongodb/laravel-mongodb` i Doctrine ODM v Symfony.

::: info Poznámka
Databáze se v MongoDB fyzicky objeví, až do ní aplikace poprvé něco zapíše.
Do té doby má v panelu velikost 0.
:::

### Zálohy a obnova

Zálohy fungují stejně jako u ostatních enginů (viz
[Databáze](/databases/overview#zalohy-a-obnova)): **Zálohovat teď**, **Plán
záloh**, **Stáhnout** a **Obnovit ze zálohy**. Záloha je archiv `mongodump`
(`.archive.gz`). MongoDB je součástí kopie do stagingu i zálohy celého serveru
(včetně uživatelů).

### Prohlížení dat

phpMyAdmin ani Adminer MongoDB nespravují. Pro prohlížení použijte například
**MongoDB Compass** přes SSH tunel účtem správce serveru:

```sh
ssh -N -L 27017:127.0.0.1:27017 root@server.example.com
```

V Compassu pak použijte `MONGODB_URI` z `.env` webu (adresa `127.0.0.1:27017`
odpovídá tunelu).

MongoDB vyhrazený server pro jeden web zatím nemá.

## Vyhrazený server pro jeden web

Běžně sdílejí databáze všech webů jeden server MariaDB a jeden PostgreSQL,
každá databáze s vlastním uživatelem. Web, který potřebuje víc oddělení
(citlivá data, zákaznický systém, vlastní limity výkonu), může dostat
**vlastní databázový server** MariaDB nebo PostgreSQL.

Co vyhrazený server přináší:

- **Vlastní uživatel a data.** Server běží pod vlastním systémovým uživatelem
  a jeho data nikdo jiný nevidí.
- **Žádná síť.** Server poslouchá jen na lokálním socketu, do kterého smí jen
  daný web. Ostatní weby se k němu nedostanou vůbec, ani se správným heslem.
- **Vlastní limity.** Paměť a CPU hlídá systém. Podle paměti se nastaví
  i cache databáze.

### Založení

1. Otevřete **Hosting → Databáze → Servery** a zvolte **Vyhrazený server pro
   web**.
2. Vyberte **Web** a **Engine** (MariaDB nebo PostgreSQL).
3. Zadejte **Paměť (MB)**: strop paměti serveru; polovina připadne na cache
   dat (MariaDB), čtvrtina na `shared_buffers` (PostgreSQL).
4. Zadejte **CPU (% jednoho jádra)**: `100` je jedno jádro, `200` dvě, `0` bez
   limitu.
5. Potvrďte. Server se založí na pozadí.

### Databáze na vyhrazeném serveru

1. Otevřete **Hosting → Databáze → Nová databáze** (nebo na webu **Další →
   Nová databáze**).
2. Vyberte web a zapněte **Na vyhrazeném serveru webu**.
3. Potvrďte.

Do `.env` webu se zapíše připojení přes socket:

| Typ webu | Co se zapíše |
|---|---|
| Laravel | `DB_SOCKET` (MariaDB); u PostgreSQL adresář socketu v `DB_HOST` |
| Symfony, Django | `DATABASE_URL` se socketem |
| WordPress | `DB_HOST` ve tvaru `localhost:/cesta/k/socketu` |

### Správa vyhrazeného serveru

Vyhrazené servery najdete v **Hosting → Databáze → Servery** v sekci
**Vyhrazené servery webů**:

- **Spustit**, **Zastavit**, **Restartovat**,
- **Limity**: změna paměti a CPU; server se po změně restartuje (na pár sekund
  nebude dostupný),
- **Smazat**: jde, až v serveru nejsou žádné databáze.

Zálohy, obnova a kopie do stagingu fungují stejně jako u sdílených serverů.

### Práce s daty

phpMyAdmin ani Adminer se k vyhrazenému serveru nedostanou, protože nemá síť.
Pracujte s ním přes SSH jako uživatel webu (viz [Soubory, SSH a
SFTP](/sites/files)), například:

```sh
mariadb --socket=/run/wspanel-db/<číslo>/mysqld.sock -u <databáze> -p
```

Přesnou cestu k socketu najdete v `.env` webu.

::: warning Pozor
Web s vyhrazeným serverem nejde smazat, dokud nesmažete server. A server nejde
smazat, dokud v něm jsou databáze. Postupujte v pořadí: databáze, server, web.
:::

::: details Podrobnosti: záloha celého serveru a obnova po havárii
Záloha celého serveru databáze z vyhrazených serverů obsahuje. Při obnově na
nový server se ale vrátí do **sdíleného** serveru daného enginu a závěrečný
report na to upozorní. Pokud má web dál mít vlastní server, založte ho po
obnově znovu.
:::

## Související

- [Databáze](/databases/overview)
- [Servery a vzdálený přístup](/databases/remote-access)
- [Staging](/sites/staging)
- [Laravel, Symfony a WordPress](/sites/frameworks)
