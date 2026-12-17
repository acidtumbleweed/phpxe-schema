# phpxe-schema

A database schema kept as **a baseline plus patches**, for SQLite and MySQL. Any older database can be brought up to
date, the files are checked in memory, and the patches are folded into the next baseline with one command. It's the
system xepress, Yellow Brick, Mirage Board and TCG Merchants each carried a copy of, now in one package.

- **A library** (`Schema`, `Tool`, `Cli`) your app calls at runtime: upgrade on the first request after an update,
  or from your own command line.
- **A command**, `vendor/bin/phpxe-schema`, for projects without a command of their own.
- **A phpxe plugin** with a `<schema-report>` component that shows where a database stands on an admin page.

PHP 8.2+, PDO. `check` and `cut` need pdo_sqlite (they build the database in memory). No other dependencies.

```bash
composer require acidtumbleweed/phpxe-schema
```

(It's a normal `require`, not `--dev`: the upgrade runs in production.)

## The folder

```
database/
  baseline.sql              the COMPLETE schema as of the current baseline (first line: -- @baseline N)
  migrations/               patches made SINCE the current baseline
    0001_<what>.sql
    0001_<what>.mysql.sql   optional: used instead on MySQL when the SQL must differ (or .sqlite.sql)
  archive/
    0/migrations/           the history before baseline 1 (from an empty database,
    0/baseline.sql            or from this when baseline 0 had tables of its own)
    1/baseline.sql          when baseline 2 is cut: baseline 1 as it was,
    1/migrations/           and the patches that went into baseline 2
```

- **The baseline is the database.** One script creates the whole schema as it stands, with nothing left over from
  history. A fresh install runs it, plus any pending patches.
- **Patches are the changes made since.** While a feature is being built, each change to the structure is a new
  numbered file in `migrations/`. Existing databases get them on their next upgrade.
- **When the patches are settled, cut a new baseline**, right before merging to `main`. `cut` folds them into the next
  baseline, archives the old one, and empties `migrations/`.

The archive is how old installations catch up. A database on baseline 1 plus all of `archive/1/`'s patches *is*
baseline 2, because that's how baseline 2 was made. So a database on any older baseline gets the archived patches it's
missing, then counts as the next baseline, and so on.

Each database records itself in `schema_history`: one row per step (`migration` 0 = a baseline), with a checksum of
each patch so that an edited patch is noticed.

### Writing a patch

- Say what it's for in a comment at the top. Explain new tables **inside** their `CREATE TABLE`: comments between
  statements don't survive a cut, comments inside do.
- Write portable SQL: `VARCHAR`, `INTEGER`, `BIGINT`, `TEXT`, `VARCHAR(19)` for UTC times (`Y-m-d H:i:s`).
  - Use `{PK}` for an auto-increment id, and `BIGINT` for columns pointing at one.
  - Put `{ENGINE}` after each `CREATE TABLE (...)`.
  - `ALTER TABLE x ADD COLUMN y …` works on both. If MySQL needs something different, add `000N_name.mysql.sql` beside it.
- No triggers or stored procedures: the statement splitter doesn't handle `BEGIN … END`.
- **Never edit a patch once someone else may have applied it.** Databases that ran it won't run it again, so write
  another patch instead. `status` warns when a patch changed after your database applied it.
- MySQL commits every `CREATE`/`ALTER` immediately, so a patch that fails halfway can't be rolled back there. Keep
  patches small and run `check` first. On SQLite every step is a transaction.

## In your app

```php
use Acidtumbleweed\PhpxeSchema\Backup;
use Acidtumbleweed\PhpxeSchema\Schema;

$schema = new Schema(__DIR__ . '/../database', app: 'notes', command: 'php bin/notes schema');

// On a request (cheap when there's nothing to do):
if ($schema->NeedsUpgrade($pdo))
    $schema->Upgrade($pdo, backup: fn() => Backup::Sqlite($pdo, $dbFile, $storage . '/backups'));
```

| Call | What it does |
|---|---|
| `Upgrade($pdo, $backup, $log)` | Brings the database up to date; returns `steps`, `installed` (made from empty), `backup`. Backs up once, only when an existing database will change. Refuses a database newer than the files, or one that isn't the app's. |
| `NeedsUpgrade($pdo)` | True when `Upgrade` would change something. |
| `Status($pdo)` | `files`, `database` (state + applied), `todo`, `warnings`, `history`, `upToDate`: for status pages. |
| `State($pdo)` | `empty`, `legacy`, `tracked` or `unknown`. An empty `schema_history` counts as none: alone it's `empty`; beside other tables it's `unknown` with `history` = `empty` and `tables` = how many (a first install that stopped part way: MySQL keeps each table it made), and the message says so. |
| `Read()` | What the files say. |
| `Backup::Sqlite($pdo, $file, $dir)` | A consistent copy of an SQLite file (`VACUUM INTO`), named by UTC time. |

`app` and `command` only change messages ("doesn't look like a notes database", the header `cut` writes).

The folder is listed with `scandir`, never `glob`, so it works inside a phar, such as a packed phpxe-desktop app.

### A database made before you used this

A database from before phpxe-schema has your tables but no `schema_history`. Give an `ILegacy` that recognises it and
says which of `archive/0`'s patches (or, on baseline 0, `migrations/`' patches) it already has. Upgrade records those,
tidies up, and the database catches up from there. Two common cases are ready-made:

```php
// An old numbered migrations table (version 1 = patch 1; "001_initial" counts as 1), dropped once recorded.
// The second argument names tables that must exist too, so another app's `migrations` isn't mistaken for yours.
new Schema($dir, legacy: Legacy::VersionTable('migrations', 'version', ['articles'], 'the tables made by xepress 0.1'));

// Exactly these tables (made by old CREATE TABLE IF NOT EXISTS code) = patch 1.
new Schema($dir, legacy: Legacy::Tables(['users', 'games', 'content', 'decks'], [1]));
```

## Commands

Wire them into your own command line:

```php
use Acidtumbleweed\PhpxeSchema\Cli;

exit(Cli::Run(array_slice($argv, 2), $schema, connect: fn() => $pdo, backup: fn(PDO $pdo) => Backup::Sqlite($pdo, $file, $dir)));
```

or use `vendor/bin/phpxe-schema` with `--dir=database` (the default) and `--sqlite=<file>` (plus `--backups=<folder>`),
or `--dsn=… --user=…` with the password in `PHPXE_SCHEMA_PASSWORD`:

```bash
vendor/bin/phpxe-schema init                       # start database/ with an empty baseline 0
vendor/bin/phpxe-schema new "add tags"             # creates migrations/000N_add_tags.sql to fill in
vendor/bin/phpxe-schema check                      # checks the files in memory (touches no database)
vendor/bin/phpxe-schema status --sqlite=app.sqlite # where a database stands (changes nothing)
vendor/bin/phpxe-schema upgrade --sqlite=app.sqlite --backups=backups
vendor/bin/phpxe-schema cut                        # right before merging to main
```

`Cli::StatusLines($status, $driver, $schema)` gives the status as lines if you print it yourself.

On a server, run `status` and `upgrade` as the web server's user, so the files they make stay writable by it:
`sudo -u www-data php bin/app schema upgrade`.

## The branch workflow

1. Branch from `main`. Make each structural change a patch: `new`, fill it in, `check`. Several patches on one branch
   are fine; they apply in order.
2. Test, commit, push. Dev and staging databases pick the patches up on their next upgrade.
3. **Right before merging to `main`**: update the branch from `main`, then renumber your patches to follow any that
   `main` gained meanwhile (only patches nobody else has applied). Then `cut`, `check`, commit the folder ("Cut
   baseline N") and merge. Don't cut on a branch that isn't about to merge.
4. Servers on the old baseline catch up through `archive/` on their next upgrade.

When two branches have patches at the same time, whoever merges second rebases onto `main`, which by then has the new
baseline and an empty `migrations/`. They renumber their patches from 0001, run `check`, and cut again before merging.

### How `cut` makes the new baseline

It does not merge SQL text. It builds the database (current baseline, then every patch) in memory with SQLite and
writes out SQLite's own record of every table and index as the new `baseline.sql`, with `{PK}`/`{ENGINE}` put back.
So the new baseline makes **exactly** the database the patches made, and the `check` it runs at the end proves it.

- A column added by a patch appears at the end of its table as `, column TYPE`. That's how SQLite records it, and
  leaving it alone is what keeps the baseline exact.
- If a patch had a `.mysql.sql` variant, the baseline comes from the SQLite version: try a fresh MySQL install from it
  before shipping.

## `<schema-report>` (phpxe plugin)

The package is also a phpxe plugin (`"type": "phpxe-plugin"`), so phpxe's compiler finds its component:

```html
<schema-report status="{schema}" class="box" />
```

```php
$ctx->Set('schema', $schema->Status($pdo));
```

It shows:
- one line saying where the database stands: up to date, empty, or which baseline it and the files are on;
- the warnings;
- what an upgrade would do;
- the history, in a fold.

The section carries `is-current` when the database is up to date, and other attributes pass through. Its CSS
(`assets/schema.css`, published to `plugins/acidtumbleweed/phpxe-schema/` by `phpxe build`) is optional. It uses two
variables, `--schema-ok` and `--schema-warn`, and has a dark scheme.

## Moving an app onto it

1. `composer require acidtumbleweed/phpxe-schema`.
2. Keep your `database/` folder as it is: the format is the same.
3. Replace your `Schema::…` calls with a `Schema` object (`Read`, `State`, `Status`, `Upgrade`, `NeedsUpgrade` are
   the same names) and `SchemaTool::Check/Cut/NewPatch` with `new Tool($schema)`.
4. Move any "legacy" detection into an `ILegacy`.
5. Run your tests, then delete your copy.

## Tests

```bash
composer test
```

## License

MIT
