# Records API (custom trackers)

A **tracker** (record type) is a table of **records** whose columns are **fields** defined per
workspace. Trackers sit beside projects and tasks in a workspace and do not change them.
Each user can save their own table **views**, or share them.

Every route is under `/api/workspaces/{workspace}/record-types` and needs a Sanctum token from a
verified account.

## Permissions

| Role in the workspace | Read records and views | Create, edit or archive records; own views | Tracker structure (trackers, fields); edit others' shared views | Permanently delete a tracker |
|---|---|---|---|---|
| owner  | ✓ | ✓ | ✓ | ✓ |
| admin  | ✓ | ✓ | ✓ | — |
| member | ✓ | ✓ | — | — |
| guest  | — | — | — | — |

- Guests and non-members get `403` on every tracker route.
- An ID that exists but belongs to another workspace, tracker or user (a private view) returns
  `404`, the same as an ID that doesn't exist.
- A malformed ID returns `404` from the route pattern, and never reaches the database.

## Data model

| Table | Purpose | Key constraints |
|---|---|---|
| `record_types` | A tracker: name, slug, icon, title field, dedup fields, optional template key/version | unique (workspace, slug); unique (workspace, template_key) when the template key is set; at most 30 per workspace |
| `record_fields` | A column: stable `key`, label, type, `config` (options, currency, period), required, position | `key` matches `^[a-z][a-z0-9_]{0,59}$`, enforced by a DB CHECK; unique (tracker, key); keys are never reused; at most 60 per tracker |
| `records` | One row: `title` (copied from the title field), `values` JSONB keyed by field key, `external_id`, `dedup_key`, `version` | `values` must be a JSON object of at most 64 KB (DB CHECK); unique (tracker, external_id) when the external ID is set; GIN index on `values`; a composite foreign key keeps each record's workspace equal to its tracker's |
| `record_changes` | Append-only history: action, source, `{key: {from, to}}`, user, microsecond timestamp | rows are deleted when their record is deleted; a composite foreign key keeps history in its record's workspace |
| `saved_views` | A table view: columns, filters, sort, search, `is_shared` | at most 50 per user per tracker |
| `saved_view_defaults` | Each user's default view per tracker | primary key (user, tracker); the view must belong to the same tracker (composite foreign key) |

**Migration and data safety**
- The migration `2026_12_31_000001_create_record_tracker_tables` only creates these six tables.
  Its `down()` drops only them.
- `tests/Feature/RecordMigrationTest.php` verifies that rolling the migration back and re-applying
  it leaves every existing table's columns, indexes, constraints and row checksums unchanged.

## Field types and stored values

Values are normalised on write, and the stored form is what queries compare. An empty value
removes the key.

| Type | Stored value | Config | Sort | Filter operators |
|---|---|---|---|---|
| `text` (up to 500 characters) | string | — | ✓ | contains, not_contains, equals |
| `long_text` (up to 10,000 characters) | string | — | — | contains, not_contains |
| `number` | int or float | — | ✓ | eq, ne, lt, lte, gt, gte, between |
| `money` | `{"amount":"1234.50","currency":"BDT"}` | `currency` (ISO 4217, default `BDT`), `period` (year, month or hour) | ✓ | eq, lt, lte, gt, gte, between, currency_is |
| `money_range` | `{"min":"…","max":"…","currency":"…","period":"…"}` | `currency`, `period` | ✓ | overlaps, min_gte, max_lte, currency_is |
| `date` | `YYYY-MM-DD` | — | ✓ | on, before, after, between, within_next_days, past_due |
| `select` | option id (`opt_…`) | `options: [{id, label, color, group: open\|closed, archived}]` | ✓ (in option order) | is, is_not, is_any_of, is_none_of |
| `multi_select` | list of option ids, in option order (at most 50) | as `select` | — | has_any, has_all, has_none |
| `checkbox` | bool | — | ✓ | is_true, is_false |
| `url` | http or https URL | — | ✓ | as `text` |
| `email` | lowercased address | — | ✓ | as `text` |

Every type except `checkbox` also supports the `is_empty` and `not_empty` operators.

**Money values**
- A money value may carry its own currency, which overrides the field's default.
- Amounts are non-negative decimals with 2 places, stored as strings so they never lose precision.
- Nothing sums or converts money. Trackers record salaries, stipends, tuition and fees as
  attributes; there is no finance management.

**Select options**
- Each option has an `id` that never changes, so renaming a label keeps existing records.
- To remove an option that records still use, archive it. Deleting it returns `422`.

## Endpoints

`{type}`, `{field}`, `{record}` and `{view}` are UUIDs.

### Trackers

| Method and path | Role | Notes |
|---|---|---|
| `GET /` | member | Lists live trackers with their fields and `record_count`; `?archived=1` includes archived trackers |
| `POST /` | manager | `name` (required), `icon`, `fields[]` (`label`, `type`, `key?`, `config?`, `required?`), `title_field_key` (a text field), `dedup_fields[]` (at most 5). With no fields, a `name` text field is created. |
| `GET /{type}` | member | Returns the tracker with its fields, archived fields included |
| `PATCH /{type}` | manager | `name`, `icon`, `title_field_key`, `dedup_fields`, `position`. Changing the title or dedup fields recomputes every record. |
| `POST /{type}/archive`, `POST /{type}/restore` | manager | An archived tracker is read-only for new records |
| `DELETE /{type}` | owner | Only for an archived tracker. Needs `confirm_name` equal to the tracker's name. Deletes its records, history and views. |

### Fields

| Method and path | Role | Notes |
|---|---|---|
| `POST /{type}/fields` | manager | `label`, `type`, `key?` (derived from the label if omitted; never reuses an existing key), `config?`, `required?` |
| `PATCH /{type}/fields/{field}` | manager | `label`, `config`, `required`. The type and key can't change here. |
| `POST /{type}/fields/{field}/convert` | manager | `type`, `config?`. With `?dry_run=1` it only reports. Otherwise it converts every record in one transaction. If any value can't be converted, it changes nothing and returns `422` with the failures; if a record changes mid-conversion, `409`. |
| `POST /{type}/fields/reorder` | manager | `ids[]`: every field ID exactly once |
| `POST /{type}/fields/{field}/archive`, `…/restore` | manager | Hides a field and keeps its values. The title field and dedup fields can't be archived. |

### Records

| Method and path | Role | Notes |
|---|---|---|
| `GET /{type}/records` | member | Search, filter, sort and paginate (see below). Returns `{data, meta: {total, page, per_page, last_page}}`. |
| `POST /{type}/records` | member | `values` (`{key: value}`) and `external_id?`. Returns the record plus `possible_duplicates`. |
| `GET /{type}/records/{record}` | member | Returns the record plus its latest 50 `changes`, newest first, each with `user: {id, name}` |
| `PATCH /{type}/records/{record}` | member | `values`: a partial update, where `null` clears a field. `expected_version?` returns `409` if the record has changed since. `external_id?`. |
| `POST /{type}/records/{record}/archive`, `…/restore` | member | |
| `POST /{type}/records/{record}/duplicate` | member | Copies the values; no `external_id` |
| `POST /{type}/records/bulk` | member | `action` is `archive`, `restore` or `set` (with `field` and `value`); `ids[]` holds at most 200 IDs. All or nothing: any foreign or invalid ID fails the whole request. |

**Validation and errors**
- Validation errors use Laravel's `422` shape, keyed `values.<field_key>`.
- Unknown or archived field keys, missing required fields, an empty title and values over 64 KB
  are all rejected.

**History and duplicates**
- Every create, update, archive, restore and conversion writes a `record_changes` row with the
  source `web`, `bulk` or `convert`. Updates that change nothing write no row.
- **Duplicates.** When a tracker has `dedup_fields`, each record stores a hash of those fields after
  normalisation:
  - text is case-, accent- and punctuation-insensitive;
  - URLs ignore the scheme, `www.`, tracking parameters, fragments and a trailing slash.

  A record with any of those fields empty gets no key and is never matched. Matches are reported
  in `possible_duplicates` and are never blocked or merged automatically.

### Query parameters for `GET /{type}/records`

| Parameter | Format | Limits |
|---|---|---|
| `q` | Free text. Matches the title, searchable fields and option labels, ignoring case; `%` and `_` are treated as literal characters. | 200 characters |
| `filters` | JSON: `{"match":"all"\|"any","rules":[{"field":"stage","op":"is_any_of","value":["opt_a"]}]}` | at most 20 rules |
| `sort` | `key:asc,key:desc` | at most 3 keys. Empty values sort last, and record ID breaks ties. |
| `archived` | `exclude` (default), `only` or `include` | |
| `page`, `per_page` | integers | `per_page` defaults to 50, at most 200 |
| `fields` | `a,b,c`: limits the `values` keys returned | |

**Allowed keys and operators**
- System keys usable in sorts and filters are `_title`, `_created_at` and `_updated_at`.
  `_title` supports the text operators; the two dates support on, before, after and between.
- Operators are checked against each field's type. An unknown field key, a non-sortable field or
  an operator the type doesn't support returns `422`; none of them reaches SQL.
- Relative date operators (`within_next_days`, `within_last_days`, `past_due`) use the person's
  local date from the `X-Local-Date` header, accepted only within a day of the UTC date.
- `not_superset_of_field` (multi select): the value is another multi-select key whose options all
  exist in this field. It matches rows where this field lacks some of the other field's options,
  for example "Documents ready" not covering "Documents required".

### Saved views

| Method and path | Role | Notes |
|---|---|---|
| `GET /{type}/views` | member | Your own views and shared ones, each with `is_default` and `can_edit` |
| `POST /{type}/views` | member | `name`, `layout` (`table`), `columns[]` (`key`, `width?`, `hidden?`), `filters`, `sort`, `search`, `is_shared` |
| `PATCH /{type}/views/{view}` | the creator; for a shared view, also an owner or admin | |
| `DELETE /{type}/views/{view}` | as for `PATCH` | |
| `PUT /{type}/views/{view}/default` | member | Sets your own default view |
| `DELETE /{type}/views/default` | member | Clears your default view |

- Columns, filters and sort are validated against the tracker's live fields with the same rules
  as the record query.
- A private view is visible only to the user who created it.

## Templates, links and the dashboard (M5)

| Method and path | Role | Notes |
|---|---|---|
| `GET /workspaces/{ws}/record-templates` | member | The three templates, each with `installed` (`id`, `slug`, `archived`) or `null` |
| `POST /workspaces/{ws}/record-templates/{key}/install` | owner, admin | Optional `currency` (default `BDT`). `201` when created; `200` with the existing tracker if it is already here, archived or not |
| `POST /higher-education/setup` | any verified user | Creates a "Higher Education" workspace with the scholarship and university trackers and an "Application Preparation" project. Allowed once: `409` with `workspace_id` after that |
| `POST /{type}/default-project` | member | The project "Create task" uses. Made on first use (for job applications it is "Job search"); an existing project with that name is reused |
| `GET /{type}/records/{record}/links` | member | `{tasks: [...], records: [...]}`. A task the person cannot open comes back as `{private: true}` with no details. Row links list both directions |
| `POST /{type}/records/{record}/links` | member | `task_id` or `target_record_id`, plus optional `relation` (`related`, `follow_up`, `prep`, `applies_with`, `document`). Another workspace's task or row returns `403`; linking a row to itself returns `422`; an existing link returns `200`. At most 100 links per row |
| `DELETE /{type}/records/{record}/links/{link}` | member | Works from either row of a link |
| `GET /tasks/{task}/record-links` | anyone who can open the task | Linked rows for the task modal. Guests get only `private_count` |
| `GET /workspaces/{ws}/record-search?q=` | member | Live rows of live trackers whose title contains `q`, at most 20; `exclude` leaves one row out |
| `GET /workspaces/{ws}/record-deadlines` | member | Dates in fields with `config.dashboard` that are overdue or due within 14 days of the local date, excluding archived rows and rows in a closed select option. At most 10 items, plus `total` |

- Deleting a task, row or tracker removes only its links. Composite foreign keys keep both ends of
  a link in the same workspace, even for writes that bypass the app.
- `PATCH /{type}` also accepts `title_fields` (up to 3 text fields, joined as "Company · Role";
  changing them recomputes every title) and `default_project_id`.
- When a job application's stage changes to Applied and `applied_on` is empty, `applied_on` is set
  to the local date.

## Import and export (M6)

| Method and path | Role | Notes |
|---|---|---|
| `POST /{type}/imports/preview` | member, verified | Multipart: `file` (CSV or JSON, at most 2 MB, 5,000 rows, 80 columns), optional `mapping` (JSON `{column: target or null}`), `date_order` (`dmy` or `mdy`), `blank_clears`. Writes nothing. 20 per hour per user |
| `POST /{type}/imports` | member, verified | The same fields plus `skip_invalid`. The file is sent again: it is parsed in memory and never stored, only its SHA-256. `201` with the batch. 10 per hour per user |
| `GET /{type}/imports` | member | The last 50 imports, newest first, with `can_undo` and `undo_until` |
| `POST /{type}/imports/{batch}/undo` | member, verified | Archives the rows the batch created. Rows edited since (version above 1) are kept and listed in `kept`. Updates and restores made by an import stay. Available for 30 days, once |
| `GET /{type}/export?format=csv\|json` | member | The records query parameters (`q`, `filters`, `sort`, `archived`, `fields`) choose the rows and columns, so "export this view" sends the view's parameters |
| `GET /workspaces/{ws}/tracker-backup` | owner, admin | Every tracker as one JSON file: fields (archived too), shared views, rows (archived too) and links |
| `POST /workspaces/{ws}/tracker-backup/restore` | owner, admin, verified | Multipart `file`, at most 8 MB and 20,000 rows. Only into a workspace without trackers. All or nothing. A link to a task is restored only if that task is in the workspace |

**Mapping.** Targets are field keys, `key.currency`, `key.min`, `key.max` and `key.period` for
money fields, `external_id`, and `devboard_id` (the row id our export writes). Without a mapping,
columns are matched by field key, then by label ("Salary min", "Fee currency"), then by
`External ID` / `Row ID` / `Source ID`, then by what the tracker learnt from its last import.
Matching ignores case, accents, spaces and punctuation. A preview with a column mapped twice, an
unknown column or an unknown target is a `422`.

**Preview.** Each row is `create`, `update`, `unchanged`, `restore` (an archived row with the same
external id comes back), `duplicate` (the same row appears earlier in the file) or `invalid`, with
`changes` (`{field: {from, to}}`) or `errors` (`{field: message}`). Rows are matched by DevBoard
id, then by external id (archived rows included), then by the tracker's duplicate rule among live
rows. A blank value counts as a value in that rule, so a sheet without links re-imports onto its
own rows. A tracker without a duplicate rule matches only identical rows. Re-importing the same
file therefore creates and updates nothing. Only mapped, non-empty cells change a row unless
`blank_clears` is set. The response also has `counts`, `columns` (with three sample values each),
`targets`, `unknown_options` (select values that are not options yet: these rows are invalid, and
nothing is added to a field without an explicit field update by an owner or admin),
`ambiguous_dates` (fields with dates like 04/05/2027 when no `date_order` was given) and
`already_imported_at`. At most 500 rows are returned; `counts` always cover the whole file.

**Apply.** If any row is invalid, the import is refused unless `skip_invalid` is set. All rows are
written in one transaction with the source `import` in each row's history, and the workspace
activity gets one `records_imported` entry with counts only (no values).

**Cells.** Dates: ISO, `31/03/2027`, `03/31/2027`, `31.03.2027`, `31 Mar 2027`, `March 31, 2027` and
Excel serial numbers. Money: `52,000`, `52.000,50`, `52 000`, `52k`, `1.2m`, with `€ $ £ ৳ ¥ ₹ Tk` or
an ISO code anywhere in the cell; without one the field's currency is used. Ranges: `60–75k EUR`,
`50,000 - 70,000 BDT per month`, `$40-$55/hr`, `up to 80k`, `70k+`, `from 65,000`. Checkboxes: yes/no,
true/false, 1/0, x, ✓. Options: by label (any case) or id; a multi-select cell splits on `; , |`
and new lines. Links without a scheme get `https://`. CSV files may be comma, semicolon or tab
separated (or name it in a `sep=` first line), with or without a BOM.

**Export.** CSV is UTF-8 with a BOM, with field labels as headers, option labels, ISO dates, Yes/No,
money as an amount column plus currency (and min/max/period for ranges), `External ID`, `Archived`
(when archived rows are included) and `DevBoard ID`. A cell that starts with `= + - @`, a tab or a
carriage return gets a leading `'` so spreadsheets show it as text; the import removes it again.
The task CSV export (`/projects/{project}/export?format=csv`) has the same guard. JSON is
`{format: "devboard-tracker", version: 1, tracker: {name, template_key, fields}, records: [{id,
external_id, title, archived, values}]}` with values as stored. Both import back without loss.

## Later

| Milestone | Planned work |
|---|---|
| Later | A scoped API and MCP access (design only) |
