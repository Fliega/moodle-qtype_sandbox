# Using the SQL and terminal sandbox

## The workbench

The workbench is a convenience for the student. What counts is the answer field, which the server runs again on every
dataset when the attempt is submitted. Without JavaScript the answer field still works.

### SQL

- Type in the editor and select *Run*, or press `Ctrl+Enter` (`Cmd+Enter` on a Mac). Selected text runs on its own.
- Table and column names are offered while typing and with `Ctrl+Space`. After `alias.`, only the columns of that table
  are offered.
- Each run shows its time and row count. A click on a column heading sorts the results.
- *Query plan* shows how SQLite runs the query, *Reset* restores the dataset, and *History* brings back earlier queries.
- The table list next to the editor shows columns, keys and the first rows.
- Press `Escape` in the editor before `Tab` to move on to the next field with the keyboard.

### Terminal

- Commands run in a virtual filesystem.
- The arrow keys browse the history, `Tab` completes paths, `Ctrl+C` clears the line and `Ctrl+L` clears the screen.
- *Run answer* runs the whole answer from a fresh filesystem.
- *Add last command to answer* copies the latest command into the answer field.

## Authoring tools

The tools are below each seed field of the question form.

### SQL seeds

- *Import CSV* turns pasted CSV, or a loaded `.csv` file, into `CREATE TABLE` and `INSERT` statements. Columns are
  `INTEGER` or `REAL` where every value is a number, and empty values become `NULL`. Columns with leading zeros or whole
  numbers of more than 18 digits, such as postal codes and serial numbers, stay `TEXT`. A column with
  values such as `05`, `10` and `100` is therefore sorted and compared as text: `100` comes before `11`.
- *Upload .sql or .csv* appends a `.sql` file as it is, or a CSV file as a table named after the file (up to 1 MB).

### Terminal seeds

- *Add a file* adds a file or folder to the seed with its content (typed or loaded from a file), permissions and owner
  (`user` or `user:group`).

### Testing

*Test seeds and reference solution* runs the reference solution on every dataset without saving the question.

## Checking the browser engines

The browser engines are checked with Node.js 20 or later:

```bash
node --import ./tests/js/register.mjs tests/js/shell_conformance.mjs
node --import ./tests/js/register.mjs tests/js/shell_seed.mjs
node --import ./tests/js/register.mjs tests/js/editor_tools.mjs
node --import ./tests/js/register.mjs tests/js/sql_guard.mjs
```
