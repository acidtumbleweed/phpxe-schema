# phpxe-schema: notes for Claude

A database schema as a baseline plus patches (SQLite + MySQL), shared by every app that had its own copy (xepress,
Yellow Brick, Mirage Board, TCG Merchants). README.md is the user guide. PHP 8.2+, PDO only; no runtime dependencies.

- **One library, three faces**:
  - `Schema` (an object per schema folder: `Read/State/Status/NeedsUpgrade/Upgrade`) runs in production. It is a
    normal `require`, never a dev-only package.
  - `Tool` (`Check/Cut/NewPatch/Init`) and `Cli` (`Run`, `StatusLines`) are the developer side;
    `bin/phpxe-schema` wraps `Cli`.
  - phpxe.json + components/report.html make it a phpxe plugin: `<schema-report status="{…}">`, template only,
    with no runtime class.
- **The folder format is a contract** with every app's existing `database/` folder and every database's
  `schema_history`:
  - `-- @baseline N`; patches named `NNNN_slug(.mysql|.sqlite)?.sql`, with no gaps;
  - `archive/<n>/`; the checksum = sha256 of sql\0mysql\0sqlite;
  - `migration` 0 = a baseline.
  Don't change any of it without a way for old folders and databases to keep working.
- **Upgrades**:
  - empty → baseline + patches. An empty `schema_history` counts as none (`State()`), so a database holding only
    that is empty, and the history table is created only when missing (`CreateHistory()`).
  - legacy (an `ILegacy` recognises it) → its patches are recorded, `Finish()` runs, then it catches up.
  - older baseline → the archived patches it's missing, then the next baseline, repeated.
  - current → the patches it hasn't had.
  - A backup is taken once, only when an existing database changes. Each step is one SQLite transaction (MySQL
    commits DDL on its own).
  - Refused: a database newer than the files, unknown patches, or tables with no `schema_history` and no legacy match
    (an empty `schema_history` beside tables = `unknown` + `history` 'empty': a first install that stopped part way on
    MySQL, said plainly).
- **cut** never merges SQL text: it writes SQLite's own `sqlite_master` record of the in-memory database (patches
  applied), `Unrender`s `{PK}`, adds `{ENGINE}`, archives, then runs `Check` to prove the baseline is the same.
- Folders are listed with `Files::Entries` (scandir), never `glob`: glob finds nothing inside a phar (packed
  phpxe-desktop apps). Keep the phar test green.
- Messages are plain and say what to do. `Schema::$app` and `$command` put the app's own name and command into them;
  nothing app-specific is hard-coded here.
- Style as phpxe: PascalCase methods, `I`-prefixed interfaces, Allman braces, one class per file, a doc comment on
  every class.
- Tests (must stay green): `composer test`. SchemaTest covers the whole life of a folder, the CLI and bin; ComponentTest
  compiles `<schema-report>` with the real phpxe compiler. Run the phar test with `-d phar.readonly=0`
  (composer.json's test script does).
- Users: xepress (`Xepress\Database\Schema` delegates here) and Yellow Brick (Composer, `dev-main`); Mirage Board and
  TCG Merchants still have copies (they don't use Composer: they'd vendor these files or keep theirs). xe-developer's
  plugin marketplace lists it (kind `library`, in its marketplace/plugins.json).
