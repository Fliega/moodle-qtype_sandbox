# Upgrading

Notes for developers and site administrators moving between versions of the SQL and terminal sandbox question type.

## 1.0.0-beta

- No database changes.
- `qtype_sandbox/sql_engine` now has only named exports: import it as `{SqlEngine, EngineError}`. Moodle's AMD build
  returns only the default export of a module that has one, so the former mixed exports did not work in the browser.
- Terminal seeds accept `"owner": "user:group"`; an explicit `"group"` still wins.

## 0.1.0

- New tables `qtype_sandbox_options`, `qtype_sandbox_datasets` and `qtype_sandbox_rules`.
- Sites that have tables of an earlier build of `qtype_sandbox` get them compared with `install.xml` on upgrade.
  Tables that differ are renamed to `qtype_sandbox_old_<name>` (data kept) and created again. The renamed tables are
  dropped when the plugin is uninstalled.
- Option blocks `comparisonconfig` and `uiconfig` are JSON. Read them only through
  `\qtype_sandbox\local\config::comparison()` and `::ui()`, which fill in defaults and drop unknown keys.
- Dataset assertions are stored as JSON and edited as text; `\qtype_sandbox\local\assertions` converts between the two.
