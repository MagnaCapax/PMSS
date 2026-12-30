# ADR 0322: Preserve complete-group loading with older customer loaders

Date: 2026-11-22
Category: architecture

## Status

Proposed

## Context

#1254 reports a newer memory facade paired with an older `scriptsIncFiles.php`.
Storage and statistics use the same batch guard. That older Files part has the
checked single-file loader but lacks the batch API introduced by 9dc129273.
Present, readable sibling helpers therefore remain unloaded. The cause of the
observed version mismatch is not established; delivery ordering is outside this
code fix.

## Options Considered

- Require a node update or coordinated delivery: leaves existing mixed copies
  unable to use helpers already delivered to them.
- Add a new shared compatibility file: adds another delivery prerequisite to
  the failure being repaired (ADRs 0022 and 0099).
- Retain the batch API and use the existing single-file API only when the batch
  API is absent, with a local complete-group preflight: chosen.

## Decision

Each of the three existing facades keeps its fixed sibling list and current
batch-loader path. A batch refusal remains final. Only absent batch APIs select
the compatibility path, which requires the older single-file API, checks every
sibling for regular-file status, symlink refusal and readability, then loads
them in order through that checked API. Its filename validation stays active.
Missing loader APIs or incomplete deliveries retain the unavailable result.

The small preflight is deliberately local to each independently delivered
facade. No general loader is copied and no new customer dependency is added.
Remove these compatibility branches only after the supported delivery baseline
guarantees the batch API is present before any of these facades can arrive.

## Consequences

Mixed versions can use complete existing helper groups without a host update.
The three bounded compatibility branches add maintenance work; regression
coverage checks both loader versions, include order, missing/linked/non-file
siblings, absent APIs, batch refusal and the saved-data Welcome Memory card.
Test execution stays on testing machines; devbox verification uses PHP syntax
checks on changed files. This does not repair the external delivery ordering.

## DRY audit evidence (2026-12-07)

A recheck at `1d468764a` selected 3,659 source paths from 5,369 tracked paths
by extension, PHP prefix or shebang; 2,506 paths have the PHP extension.
Across 1,074 non-bundled, non-test paths, six-significant-line windows (140-byte minimum,
variables/declaration names normalized) found seven overlapping three-file groups, all in this fallback. Comparing 15,248 function
declarations in 2,226 non-bundled PHP-bearing files found no three-file body group
of at least 100 bytes after variable or additional literal normalization. Shorter
argv-quoting matches span operator, customer-local and protected common-harness code,
not three eligible runtime callers. No extraction was made.
`PanelFacadeLoaderCompatibilityTest` explicitly expects the batch API to remain
absent with the legacy loader, so defining it in a facade would change that contract.
The delivery prerequisite above remains unresolved; runtime LOC and concepts
deltas are both zero. Tests remain on the testing machine.

The recheck at `f5a177cc9` inventoried 3,586 source paths and compared
variable-normalized five-significant-line windows across 1,075 non-bundled,
non-test paths (110-byte minimum). Twelve repeated windows also selected iterator
construction and customer-local process cleanup. Iterator callers copy fixtures,
inspect ownership, build manifests or validate standalone bootstrap snapshots;
their shared constructor does not establish interchangeable traversal policies.
Complete-body comparisons across 1,022 runtime PHP-bearing paths found no
three-file group of at least 35 tokens after variable, identifier and literal
normalization. This audit does not rule out duplication outside those thresholds.
The delivery prerequisite remains unresolved; the architectural stop rule applies.
No extraction was made: runtime LOC delta 0 and concepts delta 0.

The recheck at `51c90e919` inventoried 3,669 source paths from 5,379 tracked
paths and examined 16,135 function declarations across 2,526 PHP-bearing paths.
Complete-body comparisons of at least 25 tokens, normalizing variables,
identifiers and literals, found no three-file group outside bundled/test trees.
Six-line comparisons also matched account-command and configuration-module
include lists; these imports are not duplicated operations. Source review of
the three facades and their compatibility fixture reconfirmed the delivery
prerequisite above. Apply the architectural stop rule: no runtime extraction,
runtime LOC delta 0 and concepts delta 0. Tests remain on the testing machine.

The recheck at `17d460adf` inventoried 3,689 source paths from 5,386 tracked
paths by source extension, PHP prefix or shebang, including bundled code.
Six-significant-line windows (140-byte minimum, variable normalization) across
1,102 paths outside test and bundled trees found seven overlapping three-file
groups, all in these facade fallbacks. Runtime function-body comparisons found
no three-file group of at least 25 tokens after variable, identifier and literal
normalization. These thresholds do not exclude other duplication. Reading the
facades, the customer statistics contract and `PanelFacadeLoaderCompatibilityTest`
confirmed the unresolved delivery prerequisite and the legacy absent-batch-API
contract. The architectural stop applies: no extraction, runtime LOC delta 0 and
concepts delta 0. No PHP or shell files changed; tests remain on CI/the testing VM.

The recheck at `005a31c84` inventoried 3,672 source paths from 5,386 tracked
paths by extension, PHP prefix or shebang. Variable-normalized four-significant-line
windows (90-byte minimum) across 1,058 non-bundled, non-test paths found 17
overlapping three-file matches. Besides these facades, matches selected iterator
construction, frontend action setup, process cleanup and path-segment setup;
short shared setup does not establish interchangeable caller policies.
Whole-function comparisons across 2,206 non-bundled PHP files found one
variable-normalized three-file group above 100 bytes: argv quoting across the
operator library, customer-local support and protected common test harness.
Reading these facades and `PanelFacadeLoaderCompatibilityTest` reconfirmed the
unresolved delivery prerequisite and legacy absent-batch-API contract. The
architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0. No runtime, cooling-period or protected harness files changed; test
execution remains on the testing VM/CI. These scan thresholds do not exclude
other duplication.

The recheck at `eff685946` inventoried 5,387 tracked paths and 3,599 source or
PHP-bearing candidates, including extensionless commands and bundled sources.
Whole-function comparisons outside bundled trees examined 4,126 runtime and
11,208 test declarations, counting interpolated-string opening tokens when
balancing braces. At a 30-token minimum, variable normalization and additional
identifier/literal normalization found no three-file runtime group. Four-line
windows across 1,089 non-test, non-bundled source paths (110-byte minimum,
variable normalization) found seven repeated groups: iterator setup and these
facade fallbacks. Source review and `PanelFacadeLoaderCompatibilityTest`
reconfirmed the delivery prerequisite above. The architectural stop applies;
no extraction was made. Runtime LOC delta 0; concepts delta 0. No runtime,
cooling-period or protected harness files changed. These thresholds do not
exclude other duplication; tests remain on CI/the testing VM.

The recheck at `b6a1230c2` inventoried 5,388 tracked paths and identified 3,600
source paths by extension, PHP prefix or language shebang, including bundled
and extensionless sources. Six-significant-line windows (140-byte minimum,
variable normalization) across 1,075 paths outside test and known bundled trees
found eight overlapping three-file groups, all in these facade fallbacks.
Reading all three facades, the customer statistics contract and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the delivery prerequisite and
the legacy loader's absent-batch-API contract. The architectural stop applies:
no extraction, runtime LOC delta 0 and concepts delta 0. These thresholds do
not exclude other duplication. No PHP or shell files changed, so syntax checks
and deleted-symbol searches do not apply; tests remain on CI/the testing VM.

The 2026-12-08 recheck at `4a6b8498c` inventoried 5,390 tracked paths and
3,601 source paths by extension, PHP prefix or PHP/shell shebang. Six-line
significant windows (120-byte minimum, variable normalization) across 1,059
paths outside test and known bundled trees found seven overlapping three-file
groups, all in these facade fallbacks. Whole-function comparisons across 2,539
PHP-bearing paths examined 16,229 declarations, balancing interpolation braces.
At a 35-token minimum, variable/identifier/literal normalization found five
three-file groups, all in bundled ruTorrent code. These thresholds do not exclude
other duplication. Reading the three facades, the customer statistics contract
and `PanelFacadeLoaderCompatibilityTest` confirmed the unresolved delivery
prerequisite and the legacy absent-batch-API contract. The architectural stop
applies: no extraction, runtime LOC delta 0 and concepts delta 0. No runtime,
cooling-period or protected harness files changed. No PHP/shell syntax checks or
deleted-symbol searches apply; tests remain on CI/the testing VM.

The 2026-12-08 recheck at `2f152a7bd` inventoried 5,391 tracked paths and
3,697 source/PHP-bearing candidates by extension, PHP content or language
shebang. Excluding 1,354 bundled and 1,252 test/testing paths left 1,091
paths for six-significant-line comparisons (140-byte minimum, variable
normalization). All seven overlapping three-file groups selected these facade
fallbacks. Separate 35- and 65-token window comparisons across 1,010 non-bundled,
non-test/testing PHP files also selected short process, metadata and cleanup
patterns or literal-map shapes; those matches do not establish interchangeable
caller policies. Reading the three facades, the customer statistics contract
and `PanelFacadeLoaderCompatibilityTest` reconfirmed the legacy loader's absent
batch API contract and the unresolved shared-helper delivery prerequisite. The architectural
stop applies: no extraction, runtime LOC delta 0 and concepts delta 0. No runtime,
cooling-period or protected harness files changed. No PHP/shell syntax checks or
deleted-symbol searches apply; tests remain on CI/the testing VM. These scan
thresholds do not exclude other duplication.

The recheck at `6d08ad06b` inventoried 5,398 tracked paths and 3,608 sources
selected by PHP/shell/JavaScript/Lua extension, PHP prefix or PHP/shell shebang.
Whole-function comparisons across 2,534 PHP files (45-token minimum, variables
and declaration names normalized) found two three-or-more-copy groups, both
in bundled ruTorrent login methods. Six-significant-line comparisons across
1,073 non-test, non-bundled sources (135-byte minimum, variable normalization)
found eight overlapping groups, all in these three facade fallbacks. Reading
the facades, customer statistics contract and compatibility test reconfirmed
the delivery prerequisite and absent-batch-API contract. The architectural stop
applies; no extraction was made. Runtime LOC delta 0; concepts delta 0. These
thresholds do not exclude other duplication. No PHP/shell files or symbols
changed; syntax checks and deleted-symbol searches do not apply. Tests remain
on CI/the testing VM.

The recheck at `843c3edc0` inventoried 5,399 tracked paths using NUL-delimited
Git output and skipped two non-file entries. Extension, PHP-prefix and language
shebang selection found 3,689 source paths, including bundled and extensionless
sources. Six-significant-line windows across 1,081 non-test, non-bundled paths
(140-byte minimum, variable normalization) found six overlapping three-file
groups, all in these facade fallbacks. PHP tokenization examined 16,206 function
declarations across 2,546 PHP-bearing paths; complete-body comparisons outside
test and bundled trees found no three-file group of at least 35 tokens after
variable, identifier and literal normalization. These thresholds do not exclude
other duplication. Reading the three facades and the compatibility fixture
reconfirmed the delivery prerequisite and legacy absent-batch-API contract.
The architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0. No runtime, cooling-period or protected harness files changed. No PHP
or shell syntax checks or deleted-symbol searches apply; tests remain on CI/the
testing VM. The consolidation objective remains unmet.

The recheck at `32a2ffbd2` inventoried 3,698 source candidates by extension,
PHP prefix or shebang, including bundled and extensionless sources. Five-line
windows across 1,079 paths outside test/testing and known bundled trees
(95-byte minimum, variable/literal normalization) found 22 overlapping three-file
groups: include lists, iterator construction, path setup, customer process cleanup
and these facade fallbacks. Eight-line windows across 2,333 source paths outside
known bundled trees (180-byte minimum, variable normalization) selected only
these fallbacks among groups with three runtime files. Nine-line development-test
windows (250-byte minimum, variable normalization) found no three-file group.
Reviewed path walkers retain different creation and validation policies; iterator
callers inspect ownership, build manifests or validate standalone snapshots.
These thresholds do not exclude other duplication. Reading the three facades,
customer statistics contract and compatibility fixture reconfirmed the unresolved
delivery prerequisite and legacy absent-batch-API contract. The architectural stop
applies: no extraction, runtime LOC delta 0 and concepts delta 0; consolidation
remains unmet. No runtime, cooling-period or protected harness files changed.
No PHP/shell syntax checks or deleted-symbol searches apply; tests stay on CI/the VM.

The recheck at `3110bab6f` inventoried 5,411 tracked paths and 3,699 source
candidates by extension, PHP prefix or shebang, including bundled and
extensionless sources. Five-significant-line windows across 1,079 paths outside
test/testing and known bundled trees (100-byte minimum, variable/declaration-name
normalization) matched these fallbacks alongside iterator, path-segment and
process-cleanup setup. Whole-function comparisons covered 2,546 PHP files;
a separate first-party PHP-bearing pass examined 15,403 declarations across
2,266 files, balancing interpolation braces and normalizing variables,
identifiers and literals at a 25-token minimum. These heuristics do not prove
equivalent behavior or exclude other duplication. Reading the three facades and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the delivery prerequisite and
legacy absent-batch-API contract. The architectural stop applies: no extraction,
runtime LOC delta 0 and concepts delta 0; consolidation remains unmet. No runtime,
cooling-period or protected harness files changed. No PHP/shell files or symbols
changed, so syntax checks and deleted-symbol searches do not apply. Tests remain
on CI/the testing machine.

The recheck at `ef018f75c` inventoried 3,628 source paths by PHP, shell,
JavaScript, Perl and C extensions or PHP/shell prefixes, including bundled code
and extensionless commands. Eight-significant-line windows (220-byte minimum,
variable normalization) found 423 repeated windows in 55 distinct file sets;
only these facade fallbacks formed a set with three first-party paths.
Whole-function comparisons across 1,015 first-party runtime PHP files found no
three-copy group at a 25-token minimum after variable, identifier and literal
normalization, balancing interpolation braces. These thresholds do not exclude
other duplication. Reading the three facades, customer statistics contract and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the delivery prerequisite and
legacy absent-batch-API contract. The architectural stop applies: no extraction,
runtime LOC delta 0 and concepts delta 0; consolidation remains unmet. No runtime,
cooling-period or protected harness files changed. No PHP/shell files or symbols
changed, so syntax checks and deleted-symbol searches do not apply. Tests remain
on CI/the testing VM.

The recheck at `acf1070b9` inventoried 3,673 source paths among 5,420 tracked
paths by PHP/shell/JavaScript extensions, PHP prefixes and shebangs, including
bundled code. Six-significant-line windows across 1,076 runtime/support paths
outside tests, testing helpers and known bundled trees (140-byte minimum,
variable normalization) found six overlapping three-file groups, all in these
facade fallbacks. Reading the three facades and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the delivery prerequisite and
legacy absent-batch-API contract. These fingerprints do not exclude other
duplication. The architectural stop applies: no extraction, runtime LOC delta 0
and concepts delta 0; consolidation remains unmet. No runtime, cooling-period
or protected harness files changed. No PHP/shell files or symbols changed, so
syntax checks and deleted-symbol searches do not apply. Tests remain on CI/the
testing VM; the devbox lesson records this boundary separately.

The recheck at `8d23de966` inventoried 3,636 source paths by PHP, shell,
JavaScript, Python and Perl extensions, PHP prefixes or shebangs. Five-line
significant windows across 1,081 runtime/support paths (135-byte minimum,
variable and string-literal normalization) found eight three-file groups:
facade fallbacks, dependency imports and recursive-iterator construction.
Shorter four-line windows also selected process cleanup and path traversal setup.
The iterator consumers retain distinct ownership, manifest and standalone
bootstrap validation policies. Import-only substitutions through the existing
`pmssRequireRelativeFiles()` do not establish the substantial consolidation
required by this run; profiling and callback tests also pin some direct imports.
Reading these facades and `PanelFacadeLoaderCompatibilityTest` reconfirmed the
delivery prerequisite and legacy absent-batch-API contract. The architectural
stop applies: no extraction, runtime LOC delta 0 and concepts delta 0;
consolidation remains unmet. These heuristic thresholds do not exclude other
duplication. No runtime, cooling-period or protected harness files changed.
Documentation diff/whitespace review applies; no PHP/shell files or symbols
changed, so syntax checks and deleted-symbol searches do not apply. Tests remain
on CI/the testing VM.

The architectural review at `9ba07c5f0` also considered the Welcome app-grid
helpers and the browser-action generator, rather than only repeated facade
preflights. `welcome.php` defines its app helpers in the page itself;
`scriptsIncActionJs.php` emits its browser helpers from one local file.
`scriptsInc.php` loads a fixed part list, and
`UserSkeletonDeliveryCharacterizationTest` pins the watchdog's separate delivery
list. Extracting either group introduces a sibling delivery prerequisite;
changing the current manifests alone does not establish an older-host delivery
baseline. The review stopped at this architectural boundary without a runtime
change. Runtime LOC delta 0; concepts delta 0; the simplification objective and
new behavior lock remain unmet. Existing compatibility tests were read, not run;
execution remains on the testing machine/CI.

The 2026-12-10 decompose survey also checked the larger media-stack panel.
Its explicit delivery list is in `update/users/filesystem.php`, which this run's
cooling period excludes. `pmssUserMediaStackPanelDeliveryCheck()` verifies only
`mediaStack.php` and `userMediaStackPanel.php`; that pair's matching bytes and
valid syntax would not prove availability of extracted siblings. A split needs
complete-group delivery and readback coverage before introducing those includes.
The survey stopped without runtime changes or a new behavior lock: cumulative
runtime LOC delta 0; concepts delta 0; the net-negative objective remains unmet.
No cooling-period or protected harness files changed. Documentation diff and
whitespace review apply; tests remain on CI/the testing machine.

The DRY recheck at `fece09f56` inventoried 3,649 source paths among 5,443 tracked
paths by source extensions, PHP prefixes or shebangs. Complete-body comparisons
examined 16,310 PHP function declarations; variable/literal normalization with
a 30-token minimum found five groups spanning at least three files, all in
bundled ruTorrent code. Five-significant-line windows across 1,089 paths outside
known bundled, development-test and testing-runner trees (100-byte minimum,
variable normalization) found twelve overlapping groups: these facade fallbacks,
recursive-iterator construction and customer child-process cleanup. Iterator
callers retain ownership, manifest and standalone-bootstrap policies; the cleanup
delivery prerequisite is already recorded in `docs/TODO.md`. Reading the three
facades, the statistics contract and `PanelFacadeLoaderCompatibilityTest`
reconfirmed the independent-delivery and legacy absent-batch-API boundary above.
These comparisons do not exclude other duplication or establish equivalence.
The architectural stop applies: no extraction, cumulative runtime LOC delta 0
and concepts delta 0; consolidation remains unmet. No PHP/shell files or symbols
changed, so syntax checks and deleted-symbol searches do not apply. Documentation
diff/whitespace review applies; test execution stays on CI/the testing machine.

The DRY recheck at `a4aca8f67` inventoried 3,651 source paths among 5,444
tracked paths by source extension, PHP prefix or language shebang. Six-significant-line
windows (140-byte minimum, variable normalization) found 503 groups spanning
three or more files. Outside the selected bundled and test/testing trees, 1,086
paths yielded six overlapping three-file groups, all in these facade fallbacks.
These thresholds do not exclude other duplication or establish equivalence.
Reading the three facades, the customer statistics contract and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the unresolved shared-helper
delivery prerequisite and legacy absent-batch-API contract. The architectural
stop applies: no extraction, cumulative runtime LOC delta 0 and concepts delta 0;
consolidation remains unmet. No runtime, cooling-period or protected harness
files changed. Documentation diff/whitespace review applies; no PHP/shell syntax
checks or deleted-symbol searches apply. Tests remain on CI/the testing machine.

The recheck at `d25cb6990` inventoried 5,447 tracked paths and 3,650 source
candidates by PHP/shell/JavaScript extension, PHP prefix or shell/PHP shebang.
Variable-normalized four-significant-line windows across 1,083 first-party
non-test sources found 19 groups with three or more occurrences, including
repeats within one file; literal normalization found 32 groups. These thresholds
do not exclude other duplication or establish interchangeable behavior. Reading
the three facades, customer statistics contract and compatibility test confirmed
the delivery prerequisite and legacy absent-batch-API contract above. The
architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0; consolidation remains unmet. No runtime, cooling-period or protected
harness files changed. Diff/whitespace review applies; no PHP/shell syntax checks
or deleted-symbol searches apply. Tests remain on CI/the testing machine.

The recheck at `6e3052212` inventoried 5,449 tracked paths and 3,654 source
candidates by extension, PHP prefix or shebang. Variable-normalized PHP bodies
of at least 25 tokens outside named bundled directories matched one three-file
group: argv quoting across customer support, the operator runtime and the
protected common TestCase. Four-line variable-normalized windows, three-line
windows with additional quoted-literal normalization and 30-token runtime PHP
windows also selected partial patterns; these thresholds do not exclude other
duplication or prove equivalent operations. Source review of all three facades
and `PanelFacadeLoaderCompatibilityTest` reconfirmed the independent-delivery
and absent-batch-API prerequisite above. Five execute/assert/decode fixture
wrappers also retain exit-status and separate-stderr contracts absent from
`pmssRunInlinePhpJson()`; their shared TestCase is protected by this run's
harness restriction. The architectural stop applies: no extraction, cumulative
runtime LOC delta 0 and concepts delta 0; consolidation remains unmet. No
cooling-period or protected harness files changed. Documentation whitespace
review applies; no PHP/shell files or symbols changed, so syntax checks and
deleted-symbol searches are inapplicable. Tests remain on the testing VM/CI.

The recheck at `f9642c5c7` inventoried 5,451 tracked paths and 3,654 source
candidates by extension, PHP prefix or shell/PHP shebang. Five-significant-line
windows (110-byte minimum, variable normalization) across 2,353 PHP/shell/JS
files outside named bundled trees found 41 overlapping three-file groups.
Four-line runtime windows additionally normalizing quoted literals selected
imports, iterator setup, launcher scaffolding and help catalogs as well as these
facades; matches alone do not establish interchangeable operations. The existing
`scripts/lib/testing/processFixture.php` is named by 246 development test files,
so extending that shared fixture also reaches this lane's 100-test scope limit.
Reading all three facades and `PanelFacadeLoaderCompatibilityTest` reconfirmed
the independent-delivery and absent-batch-API prerequisite above. The
architectural stop applies: consolidation remains unmet, cumulative runtime
LOC delta 0 and concepts delta 0. Only this audit record changed; no symbols
were deleted or renamed. Documentation whitespace review applies; no changed
PHP/shell files require syntax checks. Tests remain on the testing VM/CI.

The mode-3 survey at `682a4962d` also inspected operator-side resource acquisition,
aggregation and reporting, statistics dispatch, transfer codecs and phase-2
orchestration before returning to customer panel candidates. These source reads
do not establish that the whole tree lacks further simplification opportunities.
For the 767-line `userMediaStackPanel.php`, `update/users/filesystem.php` names
the delivered files explicitly, while `pmssUserMediaStackPanelDeliveryCheck()` in
`update/users/panelCompatibility.php` checks only `mediaStack.php` and
`userMediaStackPanel.php`. Neither check establishes availability of extracted
siblings. The existing complete-group delivery prerequisite triggers this run's
architectural stop: no runtime split or new behavior lock was landed. Cumulative
runtime LOC delta 0; concepts delta 0; the net-negative objective remains unmet.
Only this audit record changed; no symbols were deleted or renamed. Documentation
whitespace review applies; no changed PHP/shell files require syntax checks.
Tests remain on the testing VM/CI; cooling-period and protected harness files
remain untouched.

The 2026-12-11 mode-4 recheck inventoried 5,455 tracked paths and selected
3,658 source candidates by extension, PHP prefix or PHP/shell shebang.
Variable-normalized six-significant-line windows (140-byte minimum) across
1,090 sources outside named bundled and test/testing trees found eight
overlapping three-file groups, all in these facade fallbacks. PHP body and
token-window comparisons also examined smaller patterns and embedded test
fixtures; fingerprints alone do not establish interchangeable behavior.
Reading all three facades, the customer statistics contract and
`PanelFacadeLoaderCompatibilityTest` reconfirmed the shared-helper delivery
prerequisite and absent-batch-API contract above. The architectural stop applies:
no extraction, cumulative runtime LOC delta 0 and concepts delta 0; consolidation
remains unmet. Only this audit record changed; no symbols were deleted or
renamed. Documentation whitespace review applies; no changed PHP/shell files
require syntax checks. Tests remain on the testing VM/CI; cooling-period and
protected harness paths remain unchanged.

A subsequent 2026-12-11 pass compared 45-token windows across 1,038 runtime
PHP files outside selected bundled and test/testing trees, normalizing variables
and literals. The 115 three-file window groups also selected imports, literal
maps, process setup and cleanup, proc-status readers and these facade fallbacks;
overlapping fingerprints do not establish interchangeable behavior. A separate
six-line development-fixture pass selected imports, source composition and
caller-owned cleanup matrices. Iterator source review retained fixture-copy,
ownership-inspection, content-manifest and standalone-bootstrap contracts.
Facade and compatibility-test review reconfirmed the delivery prerequisite above;
customer process cleanup retains its separate prerequisite in
`docs/security/testing.md`. The architectural stop applies: no runtime extraction,
cumulative runtime LOC delta 0 and concepts delta 0; consolidation remains unmet.
Documentation whitespace review applies; no PHP/shell files or symbols changed.
Tests remain on the testing VM/CI; cooling-period and protected harness files
remain untouched. These scan thresholds do not exclude other duplication.

The 2026-12-11 mode-3 size survey also considered the large panel index, not
only the three facades. `etc/skel/www/index.php` documents that remote frame
evaluation can replace the executing index during an on-load heal, followed by
a single redirect to the refreshed wrapper. Its quota and tab-discovery helpers
currently reside in that page. Extracting them adds sibling dependencies to an
independently refreshed entrypoint; the local skeleton manifest alone does not
establish delivery through that external path. The complete-group delivery
prerequisite therefore also applies to a proposed index split.

Bounded source review additionally covered older account statistics, resource
aggregation, storage benchmark reporting, network discovery, resource-option
projection, configuration storage and application installers. No safe, substantial
net-negative arc was established within 20 files/2,000 changed lines. This does
not establish that no further simplification exists. The architectural/uncertainty
stop applies: cumulative runtime LOC delta 0; concepts delta 0; no new behavior
lock, so the simplification objective remains unmet. Only this record changed;
runtime, tests, cooling-period and protected harness paths remain unchanged.
Documentation diff/whitespace review applies; no PHP/shell files or symbols
changed. Test execution stays on the testing VM/CI.

The subsequent 2026-12-11 mode-4 pass scanned 3,653 tracked PHP, shell,
JavaScript, Perl, C, C++ and Ruby paths by extension. Ten-line and five-line
windows normalized variables, quoted literals and whitespace; eligible
three-file matches selected imports, recursive-iterator construction and these
facade preflights. A separate PHP pass compared 12,997 function bodies of at
least 100 normalized bytes across 2,589 files; its three repeated groups were
bundled login methods or methods within one test file. Additional literal
normalization did not select a three-file first-party function group.
Iterator review retained fixture-copy, ownership, manifest and standalone
bootstrap responsibilities. The facade compatibility test and customer contract
still require the legacy batch API to remain undefined. These bounded scans do
not exclude other duplication. The architectural stop applies without a runtime
extraction: cumulative runtime LOC delta 0; concepts delta 0; consolidation
remains unmet. Documentation whitespace review applies, no symbols changed,
and test execution remains on the testing VM/CI.

The next 2026-12-11 mode-4 survey inventoried 5,462 tracked paths and 3,668
source candidates by extension, PHP prefix or shebang. Runtime PHP function
comparisons counted interpolated-string opening tokens when balancing braces;
at a 25-token minimum, variable normalization found no three-file group.
Additional identifier/literal normalization selected path-policy accessors and
distinct package, unit-list and drop-in predicates, rather than one operation.
Eight-significant-line windows (180-byte minimum, variable normalization)
again selected these three facade preflights. Reading the facades and
`PanelFacadeLoaderCompatibilityTest` confirmed the delivery prerequisite and
absent-batch-API contract above. These thresholds do not exclude other duplication.
The architectural stop applies: no extraction, cumulative runtime LOC delta 0,
concepts delta 0; consolidation remains unmet. Only this audit record changed;
cooling-period and protected harness paths remain unchanged. Documentation
whitespace review applies; no PHP/shell files or symbols changed. Test execution
remains on the testing VM/CI.

The next mode-4 recheck inventoried 5,463 tracked paths and 3,759 source
candidates. Variable-normalized four-line windows across 1,088 first-party
non-test paths (100-byte minimum) found ten overlapping groups: these fallbacks,
iterator setup and frontend action setup. Five-line literal-normalized windows
also matched imports, path setup and process cleanup. Runtime PHP body comparisons
examined 3,993 declarations, balancing interpolation braces; variable, identifier
and literal normalization found no three-file group at a 25-token minimum.
Eight-line test windows (200-byte minimum) across 1,255 PHP files found no
three-file group. These thresholds do not exclude other duplication. Reading
the facades, customer contract and compatibility test reconfirmed the delivery
blocker above. The architectural stop applies: no extraction, cumulative runtime
LOC delta 0 and concepts delta 0; consolidation remains unmet. Documentation
whitespace review applies; no PHP/shell files or symbols changed. Test execution
stays on the testing VM/CI; cooling-period and protected harness files are untouched.

The mode-4 recheck at `772c3b6b4` inventoried 5,472 tracked paths and selected
3,676 sources by PHP/shell/JavaScript extension, PHP prefix or shebang.
Three-significant-line windows (80-byte minimum, variable normalization) across
1,090 paths outside selected bundled and test/testing trees found 17 overlapping
three-file groups, including imports, iterator construction, frontend setup,
process cleanup and these fallbacks. These thresholds do not exclude other
duplication. The facades and `testLegacyLoaderLoadsCompleteGroupsInOrder()`
retain the delivery prerequisite and absent-batch-API contract above. Fixture
extraction into `testing/processFixture.php` or `testing/inputFixture.php` would
already select 250 or 143 development test files by direct filename references,
exceeding the supplied lane limit of 100 before transitive users. The architectural
stop applies: no extraction, cumulative runtime LOC delta 0 and concepts delta 0;
consolidation remains unmet. No runtime, test, cooling-period or protected harness
file changed. Documentation whitespace review applies; no PHP/shell syntax checks
or deleted-symbol searches apply. Tests remain on the testing VM/CI.

The mode-4 recheck at `5c7162763` inventoried 5,477 tracked paths and selected
3,682 sources by extension, PHP prefix or shebang. Excluding 1,278 bundled and
47 protected harness sources left 2,357 candidates. Variable-normalized
three-significant-line windows (100-byte minimum, comments/imports excluded)
found 26 overlapping three-file groups. Four-token-shingle comparisons of
2,499 named runtime PHP bodies (40–700 tokens, variables/literals normalized)
found 45 centers spanning three or more files at Jaccard similarity >= 0.35.
Leading matches included unrelated catalogs and distinct reader/delivery policies;
these thresholds neither establish equivalence nor exclude other duplication.
Reading the facades and compatibility test reconfirmed the delivery prerequisite
above. Five boot-tuning, locale and account-I/O fixture wrappers also retain the
protected common-harness prerequisite documented in `docs/testing.md`.
The architectural stop applies: no extraction, cumulative runtime LOC delta 0
and concepts delta 0; consolidation remains unmet. Only this audit record changed
in the tracked tree. Documentation whitespace review applies; no PHP/shell files
or symbols changed. Tests remain on the testing VM/CI; cooling-period and
protected harness files remain untouched.

The mode-4 recheck at `4d0732323` inventoried 5,486 tracked paths and selected
3,783 sources by extension, PHP prefix or shebang. Variable-normalized windows
(65 PHP tokens or seven significant non-PHP lines, 180-byte minimum) across
1,120 paths outside selected bundled and test/testing trees found 35 overlapping
three-file matches, all in these facade fallbacks. A variable/literal-normalized
body pass across 2,369 PHP-bearing paths outside selected bundled and protected
harness trees compared 12,518 bodies of at least 22 tokens; its 12 three-file
groups selected test wrappers. Parsing embedded fixture strings separately found
one variable-normalized three-file body group among 861 bodies of at least 25
tokens: close adapters already calling `pmssTestingMemoryStreamClose()`.
Shorter runtime windows also matched imports, catalogs, process selectors and
cleanup; fingerprints do not establish equivalence or exclude other duplication.
Reading the facades and `testLegacyLoaderLoadsCompleteGroupsInOrder()` confirmed
the delivery prerequisite and absent-batch-API contract above. The architectural
stop applies: consolidation remains unmet, cumulative runtime LOC delta 0 and
concepts delta 0. Only this audit record changed in the tracked tree; the devbox
lesson is separate. Documentation whitespace review applies; no PHP/shell files
or symbols changed. Tests remain on the testing VM/CI; cooling-period and
protected harness files remain untouched.

## Customer statistics decomposition review (2026-12-12)

A bounded mode-3 review covered the port allocator, quota snapshots, transfer
metadata, resource/traffic processors, MOTD, web configuration and customer
statistics beyond the recent-file candidates. The statistics page already
delegates resource projections, charts and traffic rendering to local helpers.
Its facade preflights the complete group before loading, retaining the legacy
single-file-loader fallback and the unavailable result for incomplete delivery.
`PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
also requires the batch API to remain absent with the older loader. Extracting
more presentation files alone does not establish fewer execution concepts or
resolve the delivery prerequisite above.

No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the architectural/uncertainty stop applies. Cumulative runtime
LOC delta 0; concepts delta 0; no new behavior lock. The simplification objective
remains unmet. Runtime, tests, cooling-period files and protected harness paths
are unchanged. Documentation whitespace review applies; no PHP/shell syntax
checks or deleted-symbol searches apply. Tests remain on the testing VM/CI.

## DRY review (2026-12-12)

The mode-4 inventory covered 5,489 tracked paths and selected 3,695 sources
by extension or initial PHP/shebang marker, including extensionless commands.
Seven-significant-line windows (180-byte minimum, variable normalization)
found 434 overlapping three-file groups across that source set. Filtering out
known bundled and test/testing trees left these three facade fallbacks.
Shorter PHP token windows and embedded-fixture function comparisons also selected
catalogs, process policies and close adapters already using shared primitives;
fingerprints do not establish equivalence or exclude other duplication.

Facade review and the legacy-loader compatibility assertion retain the delivery
prerequisite above. Shared-fixture extraction also exceeds the supplied lane's
100-test selection limit: 255 development test files directly name
`processFixture.php`, and 154 name `inputFixture.php`, before transitive users.
The architectural stop applies. Consolidation remains unmet; cumulative runtime
LOC delta 0; concepts delta 0. Only this audit record changed in the tracked tree;
the devbox lesson is separate. Documentation whitespace review applies, no
PHP/shell files or symbols changed, and tests remain on the testing VM/CI.

The subsequent mode-4 inventory covered 5,493 tracked paths and selected 3,696
sources: 2,631 PHP, 92 shell and 973 JavaScript files, including bundled code
and extensionless commands. Six-significant-line windows (140-byte minimum,
variables and quoted literals normalized, lines over 2,000 bytes omitted) found
569 overlapping groups with at least three occurrences, counting same-file
repetitions. Reviewed matches included upstream translation tables, import lists,
catalog rows and the facade fallback above; these are candidate fingerprints,
not evidence of interchangeable operations. The checked child-execution wrappers
retain their separate exit-status and stderr assertions. Direct fixture references
now number 257 for `processFixture.php` and 154 for `inputFixture.php`, before
transitive users, exceeding the lane's 100-test selection limit. The architectural
stop still applies: consolidation remains unmet, cumulative runtime LOC delta 0
and concepts delta 0. Only this audit record changed; no PHP/shell files or symbols
changed. Documentation whitespace review applies; tests remain on the testing VM/CI.

The mode-4 recheck at `9e135b6b9` inventoried 5,499 tracked paths and selected
3,704 sources by extension, PHP prefix or shebang. Five-significant-line windows
(130-byte minimum, variable normalization) over extension-selected sources outside
selected bundled and test trees found nine overlapping three-file groups: these
facade fallbacks and recursive-iterator setup. Four-line comparisons including
development tests (145-byte minimum, variables and quoted literals normalized)
also selected text-container captures, source composition, assertion sequences
and Deluge patch fixtures. The reviewed systemd, TTY and system-status capture
tests already call the shared capture helper; their embedded scenarios differ.
Fingerprints neither establish equivalence nor exclude other duplication.

Facade review, the customer statistics contract and the legacy-loader test retain
the independent-delivery prerequisite and absent-batch-API contract above. The
architectural stop applies: no extraction, cumulative runtime LOC delta 0 and
concepts delta 0; consolidation remains unmet. Only this audit record changed in
the tracked tree; the devbox lesson is separate. Documentation whitespace review
applies; no PHP/shell files or symbols changed. Tests remain on the testing VM/CI;
cooling-period and protected harness files remain untouched.

## DRY review (2026-12-13)

The mode-4 inventory selected 3,708 tracked sources by PHP, shell, JavaScript
or Perl extension, PHP prefix or shebang, including extensionless commands.
Function and significant-line fingerprints were candidate searches, not proof
of equivalent behavior or absence of other duplication. Reviewed argv quoting
spans operator runtime, customer-local support and the protected common harness;
it does not supply three eligible callers in one delivery boundary.

Reading all three panel facades and the legacy-loader compatibility assertion
reconfirmed the independent-delivery prerequisite above. The architectural stop
applies before introducing a shared dependency. Consolidation remains unmet:
cumulative runtime LOC delta 0; concepts delta 0. Only this audit record changed
in the tracked tree; the devbox lesson is separate. Documentation whitespace
review applies; no PHP/shell files or symbols changed. Test execution stays on
the testing VM/CI; cooling-period and protected harness files are unchanged.

The subsequent recheck at `7ab458b8b` inventoried 5,507 tracked paths and
selected 3,711 sources, including bundled and extensionless code: 2,645 PHP,
92 shell and 974 other sources. Six-significant-line comparisons (140-byte
minimum, variables normalized, lines over 2,000 bytes omitted) examined 237,949
windows and found 527 groups spanning at least three files. Seven groups had
three paths outside the selected bundled/test trees; all seven overlapped the
three facade fallbacks above. These fingerprints do not exclude other duplication.

Source review and `testLegacyLoaderLoadsCompleteGroupsInOrder()` reconfirmed
the delivery prerequisite and absent-batch-API contract. Reviewed observation
fixtures already use shared primitives; 269 development test files directly name
`processFixture.php` and 158 name `inputFixture.php`, exceeding the lane's
100-test selection limit before transitive users. The architectural stop applies;
consolidation remains unmet. Cumulative runtime LOC delta 0; concepts delta 0.
Only this audit record changed; no PHP/shell files or symbols changed.
Documentation whitespace review applies; tests remain on the testing VM/CI.

The recheck at `fbc918796` tokenized 2,347 PHP files outside selected bundled
trees, finding 15,774 function declarations including closures. Variable/literal
body fingerprints and significant-line comparisons across extension-selected
PHP, shell, JavaScript, CSS and HTML sources included older code and tests.
Reviewed matches included the three facade preflights, import lists, catalogs,
process launch policies and cleanup-fixture drivers. These searches identify
candidates; they neither establish interchangeable behavior nor exclude other
duplication. The facade sources and legacy-loader test retain the delivery
prerequisite and absent-batch-API contract above. Direct development test
references to `processFixture.php` and `inputFixture.php` number 270 and 160,
respectively, exceeding the lane's 100-test limit before transitive users.
The architectural stop applies: no consolidation was implemented, cumulative
runtime LOC delta 0 and concepts delta 0. Only this record changed; no symbols
were deleted or renamed. Documentation whitespace review applies; no PHP/shell
syntax checks apply, and test execution remains on the testing VM/CI.

The recheck at `acd3e7dee` inventoried 5,512 tracked paths and selected 3,795
sources by extension, PHP prefix or shebang, including bundled and extensionless
code. Ten-significant-line windows (280-byte minimum, variable normalization)
found 686 three-file groups including bundled sources; only two overlapping
groups spanned three paths outside the selected bundled trees, both in these
facade fallbacks. PHP body comparisons examined 15,868 declarations outside
those trees. At a 25-token minimum with variables, identifiers and literals
normalized, 22 groups matched test shapes or argv quoting across operator,
customer-local and protected common-harness code. These fingerprints neither
prove equivalent behavior nor exclude duplication outside their thresholds.
The facade sources, customer statistics contract and legacy-loader assertion
retain the delivery prerequisite above. The architectural stop applies:
consolidation remains unmet; cumulative runtime LOC delta 0; concepts delta 0.
Only this audit record changed in the tracked tree; the devbox lesson is separate.
Documentation whitespace review applies; no PHP/shell files or symbols changed.
Tests remain on the testing VM/CI; cooling-period and protected paths are untouched.

The recheck at `595b30068` inventoried 5,520 tracked paths and selected 3,816
sources by extension, PHP prefix or shebang, including bundled and extensionless
code. Six-significant-line windows (140-byte minimum, variable normalization,
lines over 2,000 bytes omitted) examined 244,373 windows and found 932 groups
spanning at least three files. Seven groups spanned three paths outside selected
bundled and test/testing trees; all seven overlapped these facade fallbacks.
Shorter token comparisons also selected process checks. Reviewed cleanup fixtures
already call shared process or memory-stream primitives; their surrounding
scenarios differ. Direct development-test references to `processFixture.php`
and `inputFixture.php` number 277 and 161, exceeding this lane's 100-test limit.
These fingerprints neither establish equivalence nor exclude other duplication.
The facade sources, customer statistics contract and legacy-loader assertion
retain the delivery prerequisite and absent-batch-API contract above. The
architectural stop applies: consolidation remains unmet, cumulative runtime LOC
delta 0 and concepts delta 0. No runtime, test or cooling-period files changed;
no symbols were deleted or renamed. Documentation whitespace review applies;
test execution remains on the testing VM/CI. The devbox lesson is separate.

The recheck at `48bdce702` compared normalized significant-line windows across
tracked sources and 60-token windows across 1,028 selected runtime PHP files
and 1,316 test files outside selected bundled trees. Reviewed runtime matches
were table shapes and these three legacy-loader fallbacks; fingerprints do not
exclude other duplication. The customer statistics contract and
`testLegacyLoaderLoadsCompleteGroupsInOrder()` still require independent delivery
and an absent batch API with the legacy loader. The architectural stop applies:
consolidation remains unmet; cumulative runtime LOC delta 0; concepts delta 0.
Only this audit record changed; no symbols were deleted or renamed, and no
PHP/shell syntax checks apply. Tests remain on the testing VM/CI.

The 2026-12-22 recheck inventoried 5,665 tracked paths, selecting 2,570
PHP/shell/JavaScript/CSS sources outside selected bundled trees and finding
13 additional PHP-bearing/shebang candidates. Six-significant-line comparisons
found four overlapping three-file groups, all in these facade fallbacks.
Function-shape comparisons also examined 901 heredocs containing declarations;
matching fixture shapes do not establish equivalent scenarios. The legacy-loader
test still requires complete groups to load without the batch API. No safe,
substantial consolidation was established before the context stop. The goal
remains unmet; runtime LOC delta 0; concepts delta 0. Only this record changes;
documentation whitespace review applies, with tests left to the testing VM/CI.

The 2026-12-30 scan inventoried 5,824 tracked paths and selected 3,986 sources (PHP/shell/JavaScript, PHP prefix or shebang).
Variable-normalized six-significant-line windows (170-byte minimum) found six overlapping three-file runtime groups, all in these
facades, outside selected bundled/test/testing trees. Source and legacy-loader test review reconfirmed the delivery/absent-batch-API contract.
Architectural stop: consolidation unmet; cumulative runtime LOC delta 0; concepts delta 0. Only this record changes; no symbols change.
Documentation diff/whitespace review applies; tests stay on CI/the testing VM. Fingerprints do not establish equivalence or exclude duplication.

## References

- #1254
- ADRs 0016, 0022, 0099 and 0198
