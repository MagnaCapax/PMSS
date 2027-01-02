#!/bin/sh
# Load the socket-table-privacy BPF-LSM sock_diag filter (docs/adr/0068).
# Arguments (both optional): the object name without .bpf.o, and the pin directory. Without them it loads the filter above.
# Pure command orchestration. FAILS OPEN: any unmet precondition -> unload + exit 0
# (never blocks update or boot). Reloaded at boot (BPF state is not reboot-persistent).
set -u
DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
NAME="${1:-sockdiag_filter}.bpf.o"
OBJ="$DIR/$NAME"
PIN="${2:-${PMSS_SOCKET_PRIVACY_PIN:-/sys/fs/bpf/pmss-socket-privacy}}"
LSM="${PMSS_SECURITY_LSM_PATH:-/sys/kernel/security/lsm}"
BTF="${PMSS_BTF_PATH:-/sys/kernel/btf/vmlinux}"
unload() { rm -rf "$PIN" 2>/dev/null || true; }
# shellcheck disable=SC2015 # Reason: fail open, any unmet precondition in the chain unloads and exits 0.
command -v bpftool >/dev/null 2>&1 && [ -r "$BTF" ] &&
	grep -qw bpf "$LSM" 2>/dev/null && [ -f "$OBJ" ] &&
	(cd "$DIR" && sha256sum -c "$NAME.sha256") >/dev/null 2>&1 ||
	{
		unload
		exit 0
	}
unload
bpftool prog loadall "$OBJ" "$PIN" autoattach pinmaps "$PIN" >/dev/null 2>&1 || unload
exit 0
