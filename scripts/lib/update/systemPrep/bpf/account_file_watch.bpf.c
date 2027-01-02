// SPDX-License-Identifier: GPL-2.0
/*
 * Counts file opens per account and per owner of the home the file is in, when the two differ.
 *
 * Observe only: the open hook always returns 0, so it never refuses an open. No file name or path is read;
 * the walk compares inode numbers and owners. Rebuild instructions: README.md in this directory.
 */
#include <linux/types.h>
#include <stdbool.h>
#include <linux/bpf.h>
#include <bpf/bpf_helpers.h>
#include <bpf/bpf_tracing.h>

#define ACCOUNT_FIRST 1000
#define ACCOUNT_END 65534 /* nobody and above are not accounts */
#define SUBORDINATE_FIRST 65536 /* ids handed out by /etc/subuid; the reader maps them to their account */
#define MAX_DEPTH 256
#define MAX_NS_LEVEL 34
#define SEEN_OPEN 1
#define SEEN_HELD 2

char LICENSE[] SEC("license") = "GPL";

/* Only the members used here; CO-RE relocates them against the running kernel. */
#pragma clang attribute push(__attribute__((preserve_access_index)), apply_to = record)
typedef struct { __u32 val; } kuid_t;
struct super_block { __u32 s_dev; };
struct inode { kuid_t i_uid; struct super_block *i_sb; unsigned long i_ino; };
struct dentry { struct dentry *d_parent; struct inode *d_inode; };
struct path { struct dentry *dentry; };
struct user_namespace { struct user_namespace *parent; int level; kuid_t owner; };
struct cred { kuid_t uid; kuid_t fsuid; struct user_namespace *user_ns; };
struct file { struct path f_path; struct inode *f_inode; const struct cred *f_cred; };
struct task_struct { int tgid; const struct cred *cred; char comm[16]; };
struct bpf_iter_meta;
struct bpf_iter__task_file {
	union { struct bpf_iter_meta *meta; __u64 : 64; } __attribute__((aligned(8)));
	union { struct task_struct *task; __u64 : 64; } __attribute__((aligned(8)));
	__u32 fd __attribute__((aligned(8)));
	union { struct file *file; __u64 : 64; } __attribute__((aligned(8)));
};
#pragma clang attribute pop

struct home_root { __u64 ino; __u32 dev; __u32 pad; };
/* home_ino tells the home itself apart from its owner: an account in its own, wrongly owned home is not in another one. */
struct pair { __u64 home_ino; __u32 account; __u32 home_uid; __u32 seen; __u32 pad; };
/* comm is kept as numbers: a process picks its own name, so only the reader's fixed labels are ever printed. */
struct seen { __u64 count; __u64 first_ns; __u64 last_ns; __u32 pid; __u32 comm[4]; __u32 pad; };

struct { __uint(type, BPF_MAP_TYPE_ARRAY); __uint(max_entries, 1); __type(key, __u32); __type(value, struct home_root); } home_root SEC(".maps");
struct { __uint(type, BPF_MAP_TYPE_HASH); __uint(max_entries, 8192); __type(key, struct pair); __type(value, struct seen); } pairs SEC(".maps");
/* 0 = a pair that did not fit, 1 = a path deeper than MAX_DEPTH, 2 = files seen in the opener's own home (shows the watch works) */
struct { __uint(type, BPF_MAP_TYPE_ARRAY); __uint(max_entries, 3); __type(key, __u32); __type(value, __u64); } counters SEC(".maps");

static __always_inline bool is_account(__u32 uid) { return uid >= ACCOUNT_FIRST && uid < ACCOUNT_END; }

static __always_inline void tally(__u32 which)
{
	__u64 *n = bpf_map_lookup_elem(&counters, &which);

	if (n)
		__sync_fetch_and_add(n, 1);
}

/*
 * The account behind a credential: the ids first (a container's root has the account's own id), then the
 * creator of the outermost user namespace, then the plain id, which may be a subordinate one.
 */
static __always_inline __u32 account_of(const struct cred *cred)
{
	struct user_namespace *ns = cred->user_ns;
	__u32 fsuid = cred->fsuid.val, uid = cred->uid.val;
	int i;

	if (is_account(fsuid))
		return fsuid;
	if (is_account(uid))
		return uid;
	if (ns && ns->level > 0) {
		for (i = 0; i < MAX_NS_LEVEL && ns && ns->level > 1; i++)
			ns = ns->parent;
		if (ns && is_account(ns->owner.val))
			return ns->owner.val;
	}
	return fsuid;
}

static __always_inline void look(struct file *file, const struct cred *cred, __u32 pid, const char *comm, __u32 how)
{
	struct pair key = { .seen = how };
	struct seen fresh = {}, *old;
	long rc;
	struct home_root *root;
	struct dentry *d, *up;
	struct inode *in;
	__u32 zero = 0;
	__u64 now;
	int i;

	root = bpf_map_lookup_elem(&home_root, &zero);
	in = file->f_inode;
	if (!root || !root->ino || !in || !cred || in->i_sb->s_dev != root->dev)
		return;
	key.account = account_of(cred);
	if (!is_account(key.account) && key.account < SUBORDINATE_FIRST)
		return;
	d = file->f_path.dentry;
	for (i = 0; i < MAX_DEPTH; i++) {
		if (!d)
			return;
		up = d->d_parent;
		if (!up || up == d)
			return; /* reached the filesystem root without passing the home root */
		in = up->d_inode;
		if (in && in->i_ino == root->ino)
			break;
		d = up;
	}
	if (i == MAX_DEPTH) {
		tally(1);
		return;
	}
	in = d->d_inode;
	if (!in)
		return;
	key.home_ino = in->i_ino;
	key.home_uid = in->i_uid.val;
	if (key.home_uid == key.account) {
		tally(2);
		return;
	}
	if (!is_account(key.home_uid))
		return;

	now = bpf_ktime_get_boot_ns();
	if (comm)
		bpf_probe_read_kernel(fresh.comm, sizeof(fresh.comm), comm);
	else
		bpf_get_current_comm(fresh.comm, sizeof(fresh.comm));
	old = bpf_map_lookup_elem(&pairs, &key);
	if (!old) {
		fresh.count = 1;
		fresh.first_ns = fresh.last_ns = now;
		fresh.pid = pid;
		rc = bpf_map_update_elem(&pairs, &key, &fresh, BPF_NOEXIST);
		if (!rc)
			return;
		/* Another CPU made the row first: count this one in it. */
		old = bpf_map_lookup_elem(&pairs, &key);
		if (!old) {
			tally(0);
			return;
		}
	}
	__sync_fetch_and_add(&old->count, 1);
	old->last_ns = now;
	old->pid = pid;
	__builtin_memcpy(old->comm, fresh.comm, sizeof(fresh.comm));
}

SEC("lsm/file_open")
int BPF_PROG(file_open_seen, struct file *file, int ret)
{
	look(file, file->f_cred, bpf_get_current_pid_tgid() >> 32, 0, SEEN_OPEN);
	return 0;
}

SEC("iter/task_file")
int file_held_seen(struct bpf_iter__task_file *ctx)
{
	struct task_struct *task = ctx->task;
	struct file *file = ctx->file;

	if (task && file)
		look(file, task->cred, task->tgid, task->comm, SEEN_HELD);
	return 0;
}
