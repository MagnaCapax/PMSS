# ADR 0362: Info page account resources table

Date: 2026-12-03
Category: architecture

## Status
Accepted (operator-directed, 2026-12-03)

## Context
The operator requested:

> "we need to have on the PMSS ... all the bonuses that base plus extra plus bonus equals what, and warnings of where a cap was reached, or where they are at the limit, they are using the maximum. A simple, really nice to use, just a list, which a table, basically, and with links to buy more, well, below it, a link to buy extras if they want. Simple, really good UXD."

> "the table should be on info page, not welcome page."

The node's applied totals cannot distinguish plan disk, paid extras and bonus
disk (ADR 0147). The provisioning backend knows that split. Legacy `.bonusQuota`
is aggregate additional disk and cannot supply it. Customer PHP cannot load
operator libraries (ADR 0016), and root jobs cannot trust home files (ADR 0213).
Panel heal delivery may precede the full updater (ADR 0022).

## Options Considered
- Infer plan and extras from totals or `.bonusQuota`: invents data and can
  misrepresent paid capacity as earned bonus.
- Display totals alone: preserves current evidence but cannot explain the
  allocation the operator requested.
- Have provisioning send a versioned display snapshot and retain totals-only
  rendering when the snapshot is unavailable: chosen.

## Decision
The root-only `writePlanDisplay.php` validates the complete backend payload via
`scripts/lib/user/planDisplay.php`. It writes the `planDisplay` root-store key
first, then publishes `~/.planDisplay` through `pmssWriteManagedFile()` as
`root:<user> 0640`. Failed store writes prevent display publication. Full
`userConfig.php` record writes preserve the key. CLI syntax, bounds and failure
codes follow [the contract](../contracts.md); no resource enforcement changes.

The Info page replaces its Additional resources banner with a six-column
Your resources table: resource, plan, extras, bonus, total and use. The status
(Near limit, At limit, Bonus at maximum, Maximum) sits under the resource name,
so it stays visible when the table scrolls sideways on a phone; a usage warning
and a reached bonus cap are both shown.
Rows show storage, 30-day traffic, RAM, capped CPU threads, CPU priority and disk
priority. Disk bonus is **applied total - plan - extras**, never an inferred
percentage of the combined allocation. An inconsistent split is hidden.
CPU/BFQ bonus formulas mirror their existing enforcement helpers and caps.
Optional recurring price is shown per decimal TB of applied storage per month;
positive billing service IDs offer Buy extras below the table alongside the
bonus-policy link. The table scrolls horizontally on narrow screens.

Customer-only state/model modules keep snapshot parsing, arithmetic and HTML
separate under the `statsAccountResources.php` facade. The existing verified
customer reader limits plan JSON to 4 KiB and rejects nonregular or linked
files. Decoding uses JSON only and validates the complete versioned schema.
Missing data never invents plan/extras; legacy quota and bonus display evidence
remain usable. The facade preflights all siblings before exposing its renderer.
If the helper group is absent or incomplete, stats.php renders the original
Additional resources block unchanged. Updater delivery includes every new helper.

No root reader of `~/.planDisplay` is permitted (ADR 0213); the display-only
contract test watches the filename and allowlists its writer and ownership
inventory/repair exclusions. Permission convergence leaves its root ownership
intact, and the ownership scan classifies the managed copy as expected.

## Consequences
- Customers can see allocation arithmetic and cap warnings without changing
  existing limits, services, ports, authentication or credential handling.
- The backend must send the applied disk total and resource split together;
  totals on the node remain authoritative for non-disk rows, with inconsistent
  splits suppressed during staggered provisioning updates.
- A successful store write followed by failed display publication returns 7;
  retrying the same CLI payload converges both copies. Display data does not
  authorize root actions, including when a customer replaces a home file.
- The duplicated customer validation schema and priority formulas have parity
  tests against the operator helpers. CLI tests intercept identity/filesystem
  operations and inject store failure without touching real homes.
- Tests are delivered for execution on the testing machine. Devbox validation
  is changed-file PHP syntax checking only; no provisioning CLI or suite runs
  here. Post-delivery verification should render Info at desktop and 390 px,
  check the missing-helper fallback, and confirm managed ownership on a test account.

## References
- [ADR 0147](0147-welcome-page-status-first-home.md)
- [ADR 0213](0213-home-directory-files-are-display-only-never-system-settings.md)
- [ADR 0022](0022-guiv-delivered-customer-files-must-be-self-contained.md)
- [ADR 0359](0359-account-home-ownership-scan.md)
