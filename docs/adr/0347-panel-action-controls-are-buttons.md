# ADR 0347: Render panel action controls as buttons

Date: 2026-11-28
Category: domain
Status: Proposed

## Context
Most customer-panel actions use buttons, but OpenVPN configuration downloads
and Configure's persistent tmux session still appear as plain hyperlinks.
Stats also hides a download link in the OpenVPN status label, leaving the
action unclear and linking to `#` when the bundle is absent.

## Options Considered
- Retain plain links: leaves action controls visually inconsistent.
- Style each link independently: duplicates styling and keeps action semantics
  implicit.
- Use button elements with the shared panel styling: selected.

## Decision
In first-party `etc/skel/www/*.php` panel pages, controls that perform an action
(download, start/stop, open a session, change a setting) are buttons.
Hyperlinks serve navigation, including panel sections, documentation and
external sites. Bundled third-party pages, including the file manager, are
outside this convention's scope.

Use the existing `screen.css` button styling and existing handlers. Configure
and the legacy Welcome fallback offer a clearly labelled OpenVPN download
button only when the bundle exists. Configure's persistent tmux button opens
the existing console URL in a new window with `noopener`. Stats displays
OpenVPN as plain text alongside its existing service status.

## Consequences
Actions become recognisable and keyboard-operable through native buttons.
These download and session buttons use JavaScript, following existing panel
controls. Existing availability guards, destinations and session behaviour
remain intact. This targeted correction does not migrate every panel control.

No customer-side helper or delivery dependency is added. Welcome and Stats
retain the guiv delivery path (ADR 0022); Configure retains updater-manifest
delivery and Welcome keeps its mixed-delivery fallback (ADR 0103).

## References
- Issue #1116; issue #839's earlier download-button correction.
- ADR 0022: self-contained guiv-delivered customer-panel files.
- ADR 0031: browser console and persistent sessions.
- ADR 0103: Configure tab and legacy Welcome fallback.
