# Entity Reference Integrity

Scans entity reference fields for missing targets and reports broken references.

## Features

- Report page at `/admin/reports/entity-reference-integrity`
- Checks `entity_reference` and `entity_reference_revisions` fields
- Lists broken references with source and target details

## Drush

- `drush entity-reference-integrity:report` prints the same report in the CLI.
- Use `--format=table` (default), `--format=csv`, or `--format=json` for output.

## Permissions

Grant the **Access entity reference integrity report** permission to allow access.

## Notes

- The report runs on demand when you load the page.
- Large sites may take time to scan; consider running during low-traffic windows.
- The scan checks default translations only.
