---
description: Databáze pro weby ve WSPanelu – MariaDB, PostgreSQL a SQLite, založení, phpMyAdmin a Adminer bez sdílených hesel, zálohy, obnova, změna hesla a smazání.
---

# Databáze

WSPanel zakládá databáze pro vaše weby a stará se o ně: přístupové údaje zapíše
rovnou do konfigurace webu, databázi zálohuje a umožní ji otevřít
v phpMyAdminu nebo Admineru bez sdílení hesel. Vše najdete v **Hosting →
Databáze**.

## Databázové enginy

| Engine | Kdy ho použít |
|---|---|
| **MariaDB** | WordPress, většina PHP aplikací, Laravel a Symfony |
| **PostgreSQL** | aplikace, které ho vyžadují nebo těží z jeho funkcí (JSON, rozšíření) |
| **MongoDB** | dokumentová databáze vedle hlavní databáze aplikace, viz [MongoDB a vyhrazené servery](/databases/mongodb) |
| **SQLite** | malé aplikace a výchozí stav Laravelu; žádný server není potřeba |

Enginy jsou volitelné. Server bez databází je lehčí, a tak si nainstalujete
jen ty, které opravdu použijete:

- **při instalaci** volbou `--db=mariadb`, `--db=postgres` nebo
  `--db=mariadb,postgres`,
- **kdykoli později** v **Hosting → Databáze → Servery → Doinstalovat engine**.
  Instalace běží na pozadí a přidá i ovladače pro všechny verze PHP.

::: info Poznámka
Nainstalovaný engine z panelu odebrat nejde: odinstalace by smazala data.
Engine proto přidávejte, až ho budete potřebovat.
:::

**SQLite** panel nespravuje jako server. Databáze je jen soubor uvnitř
aplikace (například `database/database.sqlite` v Laravelu) a zálohuje se spolu
se soubory webu. Pokud aplikaci vystačí, nemusíte na serveru mít MariaDB ani
PostgreSQL vůbec.

Databázové servery poslouchají jen na tomto serveru (`127.0.0.1`), z internetu
nejsou ve výchozím stavu dostupné. Jak je zpřístupnit, popisuje
[Servery a vzdálený přístup](/databases/remote-access).

## Založení databáze

1. Otevřete **Hosting → Databáze** a zvolte **Nová databáze**. Stejně tak
   můžete na detailu webu zvolit **Další → Nová databáze**.
2. Vyberte **Engine**. Nabízejí se jen nainstalované enginy.
3. Vyberte **Web**, ke kterému databáze patří (nebo ponechte bez webu).
4. Zadejte **Název (i uživatel)**: malá písmena, číslice a podtržítko,
   začíná písmenem. Stejný název dostane i uživatel databáze.
5. Potvrďte. Panel založí databázi a jejího vlastníka s náhodným heslem.

**Databáze připojená k webu.** Přístupové údaje se zapíšou rovnou do `.env`
webu a heslo se nikde nezobrazí, panel ho nezná:

| Typ webu | Proměnné v `.env` |
|---|---|
| Laravel, čisté PHP | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_SOCKET`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Symfony | `DATABASE_URL` (včetně `serverVersion`) |
| Node.js | `DATABASE_URL` |

Weby v PHP (Laravel, Symfony, čisté PHP, WordPress) se ke sdílené MariaDB
připojují přes její socket `/run/mysqld/mysqld.sock`, ne přes TCP: PHP se
připojuje znovu při každém požadavku a přes socket je to rychlejší a nezůstávají
po něm otevřené porty. Starší weby panel převede sám při aktualizaci, pokud v
`.env` (nebo ve `wp-config.php`) mají stále `127.0.0.1:3306`, které tam zapsal.
Nástroje přes SSH tunel se dál připojují na `127.0.0.1:3306`.

Sdílená MariaDB má nastavení podle paměti serveru: 15 % RAM na cache dat a
indexů, k tomu větší cache tabulek (desítky webů s vlastními tabulkami) a
dočasných tabulek pro řazení a `GROUP BY`. Vlastní nastavení patří do souboru v
`/etc/mysql/mariadb.conf.d/`, který se řadí za `60-wspanel.cnf`.

**Databáze bez webu.** Heslo se zobrazí **jen jednou** hned po založení.
Uložte si ho do správce hesel; pokud ho ztratíte, vygenerujte nové (viz
[Změna hesla](#zmena-hesla)).

::: tip Doporučení
Databázi můžete založit už při zakládání webu (volba **Založit databázi**),
nebo s aplikací jedním klikem (**Weby → Nová aplikace**). WordPress dostane
databázi v MariaDB vždy. Laravel a Symfony ji mít nemusí a použijí, co mají ve
svém `.env` (Laravel ve výchozím stavu SQLite).
:::

## phpMyAdmin a Adminer

V řádku databáze najdete **phpMyAdmin** (jen MariaDB) a **Adminer** (MariaDB
i PostgreSQL). Nástroj se otevře v nové záložce a jste rovnou přihlášeni.

Jak to funguje a proč je to bezpečné:

- Panel pro vás vytvoří **dočasného databázového uživatele** s právy **jen na
  tuto databázi**. Platí 30 minut a pak se sám smaže.
- Odkaz pro přihlášení je **jednorázový**.
- Přihlašovací formulář obou nástrojů je vypnutý. Ručně se přihlásit nejde,
  takže nikdo nepotřebuje znát heslo databáze a nikdo ho nemůže uhodnout.

**Všechny databáze najednou.** Správce serveru otevře v **Hosting → Databáze →
Servery** tlačítko *phpMyAdmin* nebo *Adminer* **· všechny databáze**.
Dočasný uživatel má práva superuživatele (vidí všechny databáze a spravuje
uživatele), platí také 30 minut a pak se smaže.

::: info Poznámka
phpMyAdmin i Adminer běží pod adresou panelu. Pokud máte panel omezený jen na
vnitřní síť (**Zabezpečení → Firewall → Přístup k panelu**), platí omezení
i pro ně. MongoDB a vyhrazené servery webů tyto nástroje nespravují.
:::

## Vektory (pgvector) {#pgvector}

Databáze PostgreSQL umí ukládat a hledat vektory, třeba embeddingy pro funkce s AI nebo hledání podobných položek, bez další služby. Správce nainstaluje rozšíření v **Server → Moduly** (**Vektory v PostgreSQL (pgvector)**), pak ho u databáze zapnete v **Další → Zapnout pgvector**. Rozšíření vyžaduje superuživatele, kterého web nemá, proto ho zapíná panel.

Databáze pak má typ `vector` a indexy HNSW a IVFFlat. V Laravelu je pohodlný balíček `pgvector/pgvector`. Vypnout pgvector jde jen tehdy, když ho už žádná tabulka nepoužívá. Zálohy, obnovy i přenos na jiný server s ním počítají.

## Zálohy a obnova

Na detailu databáze:

| Akce | Co udělá |
|---|---|
| **Zálohovat teď** | vytvoří zálohu (dump) na pozadí |
| **Plán záloh** | automatické zálohy: **Frekvence** denně (kolem 3:00) nebo týdně (v neděli kolem 3:00) a kolik záloh držet (**Držet záloh**, 1–90) |
| **Stáhnout** | stáhne zálohu jako soubor (`.sql.gz`, u PostgreSQL vlastní formát `pg_dump`) |
| **Obnovit ze zálohy** | přepíše databázi obsahem zálohy |

Obnova ze zálohy:

1. Na detailu databáze najděte v seznamu **Zálohy** požadovanou zálohu.
2. Zvolte **Obnovit ze zálohy**.
3. Pro potvrzení napište název databáze.

::: warning Pozor
Obnova přepíše současná data. Panel před ní automaticky pořídí zálohu
aktuálního stavu, takže obnovu jde vrátit obnovou z této nové zálohy.
:::

Zálohy leží na stejném serveru jako databáze. Při havárii disku by zmizely
s ní, proto zapněte kopie mimo server v **Server → Zálohy mimo server** (viz
[Zálohy mimo server](/server/offsite-backups)). Každá nová záloha databáze se
tam pak nahraje sama.

## Změna hesla

1. V řádku databáze (nebo na jejím detailu v nabídce **Další**) zvolte
   **Nové heslo**.
2. Panel vygeneruje nové heslo.

U databáze připojené k webu se nové heslo rovnou zapíše do `.env` webu.
Klasické PHP weby ho použijí okamžitě. Aplikace ve worker režimu, Node.js
a workery ho načtou až po restartu webu.

U databáze bez webu se nové heslo zobrazí jen jednou.

## Smazání

1. V řádku databáze (nebo v nabídce **Další**) zvolte **Smazat**.
2. Pro potvrzení napište název databáze.

::: danger Nevratné
Smaže se databáze i její uživatel. Existující zálohy zůstanou na serveru, takže
data jde v případě potřeby obnovit do nově založené databáze.
:::

## Řešení problémů

**V nabídce Engine chybí MariaDB nebo PostgreSQL.** Engine není nainstalovaný.
Doinstalujte ho v **Hosting → Databáze → Servery → Doinstalovat engine**.

**Aplikace se po změně hesla nepřipojí.** Aplikace ve worker režimu a workery
drží staré heslo v paměti. Restartujte web.

**phpMyAdmin hlásí, že se nelze přihlásit.** Odkaz je jednorázový a dočasný
uživatel platí 30 minut. Otevřete nástroj znovu z řádku databáze.

## Související

- [Servery a vzdálený přístup](/databases/remote-access)
- [MongoDB a vyhrazené servery](/databases/mongodb)
- [Proměnné prostředí](/sites/environment)
- [Zálohy mimo server](/server/offsite-backups)
