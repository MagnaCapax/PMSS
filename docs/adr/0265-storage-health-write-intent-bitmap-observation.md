# ADR 0265: Observe RAID write-intent bitmaps in storage health

Date: 2026-11-11
Category: domain

## Status
Proposed

## Context

Storage-health snapshots derive RAID findings from mdstat without acquiring
write-intent bitmap state. A serving array can therefore appear healthy while
an unclean stop would require a full resync. Issue #1261 requests a warning
without changing the shared array's configuration.

## Options Considered

- Retain mdstat-only observations and omit the recovery risk.
- Enable missing bitmaps during collection, changing shared storage policy.
- Add a bounded read-only detail probe and report absent or unknown state.

## Decision

Use the existing storage probe lock and `pmssCommandCapture()` for each redundant
mdstat array, running `mdadm --detail` in the C locale with a 30-second deadline.
The shared capture layer supplies process-group containment, kill-after
escalation and structured timeout logging under ADR 0035.

RAID0 has no redundancy to resync and cannot carry a bitmap, so it receives no
detail probe or bitmap finding; `write_intent_bitmap` is `null` and its existing
mdstat findings and status are preserved. Redundant levels retain the probe.

Acquisition stays in `raid.php`, detail interpretation in `raidParse.php`, and
the finding/status decision in `deviceMetrics.php` (ADRs 0173 and 0058).
Successful detail output must contain RAID level and state before an omitted
bitmap field means absence. Failed probes discard partial output. Empty or
unrecognized output means unknown, never a healthy bitmap verdict.

Persist the additive nullable boolean `write_intent_bitmap`. Absence adds
`no_write_intent_bitmap`; unknown adds `write_intent_bitmap_unknown`. Both warn
and carry an operator-readable message; existing degraded findings still fail.
The operator table prints the message. Bitmap warnings alone do not describe
current performance loss and do not trigger customer degradation notices.

## Consequences

No bitmap is enabled, resized or removed by a health read. There is no size
threshold. Missing mdadm, contention and deadline failures remain visible as
unknown. Existing mdstat-only parser payloads and duplicate activity flags stay
unchanged. Hermetic fixtures cover present/absent/unknown observations, probe
arguments, failure exit codes and notice classification; execution stays on
the testing machine. The existing shared command tests cover timeout containment.

Raw mdstat observations containing NUL bytes use the existing empty snapshot
before any array parsing or mdadm probe. Mount-table observations containing NUL
bytes in any row use the existing unavailable home-array result before trimming
or selection. Valid whitespace, CRLF, array payload order, probe commands and
bitmap findings stay unchanged. `StorageHealthHomeRaidActivityTest` covers these
acquisition boundaries, including absence of probes for corrupt text; execution
stays on the testing machine.

The callable mdstat parsers enforce the same raw-text boundary independently of
acquisition: NUL-containing array inventories return no entries, and member
details return unknown before bitmap or count classification. This also protects
the checkarray detail fallback when called with a supplied entry. Clean records
retain field order, duplicate activity flags, overflow handling and missing-member
precedence. `StorageHealthRaidTextSafetyTest` covers direct parsing and the
fallback with sysfs reads disabled; execution stays on the testing machine.

Both operator and customer-local home-activity readers require supplied rows to
be arrays with string array names and string, NUL-free activity text before
activity selection or trimming. Missing/null or malformed activity text uses the
empty-activity fallback without object conversion or stream consumption, retaining
independently observed degradation. Malformed rows or array names are omitted;
valid rows, first-activity precedence and payload order remain unchanged.
`StorageHealthHomeActivityInputSafetyTest` exercises both delivery trees with
intercepted mount observations; execution stays on the testing machine, with
changed-file PHP syntax checks on the devbox.

The customer-local mount reader independently rejects NUL-containing paths,
non-text or NUL-containing rows anywhere in the table, and malformed canonical
lookup results before selecting an array. Unavailable observations return `null`;
valid paths, first-home selection, escaped spaces and direct-md fallback remain
unchanged. `CustomerStorageHealthMountInputSafetyTest` intercepts both filesystem
boundaries without operator-library dependencies in customer code (ADR 0016).
Tests execute on the testing machine; the devbox checks changed-file PHP syntax.

2026-12-25 parser correction: recognize RAID10 headers as the customer reader already
does. Both readers now read degradation from native mdstat member-summary continuation lines.
An unparsed array header ends the previous block: neither its member state nor its
activity may leak into that array. Keep header detail bytes and repeated activity
flags; direct parser fixtures cover mixed arrays, CRLF, missing members and rejected headers.

## References

- [mdadm detail output](https://github.com/md-raid-utilities/mdadm/blob/main/Detail.c)
- [Kernel RAID consistency policies](https://docs.kernel.org/admin-guide/md.html)
- [Storage findings](0058-storage-health-status-derived-from-findings.md)
- [Parsing boundaries](0173-storage-device-parsing-boundaries.md)
- [Process-group deadlines](0035-command-timeouts-must-signal-the-process-group.md)
