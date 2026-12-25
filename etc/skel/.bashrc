# ============================================================================
#  PULSED MEDIA — MANAGED FILE, DO NOT EDIT
#  This file is owned by root and is REPLACED on every host/service update.
#  Any change you make here will be silently reverted.
#  Put your own shell customizations in  ~/.bashrc.user  — it is sourced
#  automatically at the end of this file and is never overwritten.
# ============================================================================

# Keep newly-created files private before any early shell return.
umask 077

# Normalize PATH before the interactive guard so SSH commands find user bins.
pmss_normalize_path() {
    local sys_paths="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
    local new_path=""
    local entry
    local path_value="${PATH:-}"
    local -a parts=()

    IFS=':' read -r -a parts <<< "$path_value"
    for entry in "${parts[@]}"; do
        case "$entry" in
            ""|"$HOME/.bin"|"$HOME/bin"|"$HOME/.local/bin") continue ;;
        esac
        case ":$new_path:" in
            *":$entry:"*) ;;
            *) new_path="${new_path:+$new_path:}$entry" ;;
        esac
    done

    new_path="${sys_paths}${new_path:+:$new_path}"
    for entry in "$HOME/.bin" "$HOME/bin" "$HOME/.local/bin"; do
        if [ -d "$entry" ]; then
            case ":$new_path:" in
                *":$entry:"*) ;;
                *) new_path="${new_path}:$entry" ;;
            esac
        fi
    done

    export PATH="$new_path"
}
pmss_normalize_path
unset -f pmss_normalize_path

# ~/.bashrc: executed by bash(1) for non-login shells.
# see /usr/share/doc/bash/examples/startup-files (in the package bash-doc)
# for examples

# Keep the remaining shell setup interactive-only.
[ -z "$PS1" ] && return

# don't put duplicate lines in the history. See bash(1) for more options
# don't overwrite GNU Midnight Commander's setting of `ignorespace'.
export HISTCONTROL=$HISTCONTROL${HISTCONTROL+,}ignoredups
# ... or force ignoredups and ignorespace
export HISTCONTROL=ignoreboth

# append to the history file, don't overwrite it
shopt -s histappend

# for setting history length see HISTSIZE and HISTFILESIZE in bash(1)

# check the window size after each command and, if necessary,
# update the values of LINES and COLUMNS.
shopt -s checkwinsize

# Set locale
export LANG=en_US.UTF-8
export LANGUAGE=en_US.UTF-8
export LC_ALL=en_US.UTF-8

# make less more friendly for non-text input files, see lesspipe(1)
#[ -x /usr/bin/lesspipe ] && eval "$(SHELL=/bin/sh lesspipe)"

# set variable identifying the chroot you work in (used in the prompt below)
if [ -z "$debian_chroot" ] && [ -r /etc/debian_chroot ]; then
    debian_chroot=$(cat /etc/debian_chroot)
fi

# set a fancy prompt (non-color, unless we know we "want" color)
case "$TERM" in
    xterm-color) color_prompt=yes;;
esac

# uncomment for a colored prompt, if the terminal has the capability; turned
# off by default to not distract the user: the focus in a terminal window
# should be on the output of commands, not on the prompt
#force_color_prompt=yes

if [ -n "$force_color_prompt" ]; then
    if [ -x /usr/bin/tput ] && tput setaf 1 >&/dev/null; then
	# We have color support; assume it's compliant with Ecma-48
	# (ISO/IEC-6429). (Lack of such support is extremely rare, and such
	# a case would tend to support setf rather than setaf.)
	color_prompt=yes
    else
	color_prompt=
    fi
fi

#if [ "$color_prompt" = yes ]; then
    PS1='${debian_chroot:+($debian_chroot)}\[\033[01;32m\]\u@\h\[\033[00m\]:\[\033[01;34m\]\w\[\033[00m\]\$ '
#else
#    PS1='${debian_chroot:+($debian_chroot)}\u@\h:\w\$ '
#fi
unset color_prompt force_color_prompt



# If this is an xterm set the title to user@host:dir
case "$TERM" in
xterm*|rxvt*)
    PS1="\[\e]0;${debian_chroot:+($debian_chroot)}\u@\h: \w\a\]$PS1"
    ;;
*)
    ;;
esac

# Alias definitions.
# You may want to put all your additions into a separate file like
# ~/.bash_aliases, instead of adding them here directly.
# See /usr/share/doc/bash-doc/examples in the bash-doc package.

#if [ -f ~/.bash_aliases ]; then
#    . ~/.bash_aliases
#fi

# enable color support of ls and also add handy aliases
if [ -x /usr/bin/dircolors ]; then
    eval "`dircolors -b`"
    alias ls='ls --color=auto'
    #alias dir='dir --color=auto'
    #alias vdir='vdir --color=auto'

    #alias grep='grep --color=auto'
    #alias fgrep='fgrep --color=auto'
    #alias egrep='egrep --color=auto'
fi

# some more ls aliases
#alias ll='ls -l'
#alias la='ls -A'
#alias l='ls -CF'
alias ls='ls --color=auto'

# enable programmable completion features (you don't need to enable
# this, if it's already enabled in /etc/bash.bashrc and /etc/profile
# sources /etc/bash.bashrc).
if [ -f /etc/bash_completion ]; then
    . /etc/bash_completion
fi


alias arrinfo='echo "RADARR-URL = https://$(hostname)/public-$(whoami)/radarr/" && echo "SONARR-URL = https://$(hostname)/public-$(whoami)/sonarr/" && echo "PROWLARR-URL = https://$(hostname)/public-$(whoami)/prowlarr/" && echo "LIDARR-URL = https://$(hostname)/public-$(whoami)/lidarr/" && echo "READARR-URL = https://$(hostname)/public-$(whoami)/readarr/" && echo "JELLYFIN-URL = https://$(hostname)/public-$(whoami)/jellyfin/web/" && echo ""'
passwordChange() {
    local length=16
    local newPassword=""
    local currentPassword=""
    local user
    local userId
    user="$(whoami)" || return 1
    userId="$(id -u)" || return 1

    if [[ $# -gt 0 ]]; then
        if [[ "$1" =~ ^[0-9]+$ ]]; then
            length="$1"
        else
            newPassword="$1"
        fi
    fi

    if [[ -z "$newPassword" ]]; then
        if [[ "$length" -lt 12 ]]; then
            length=12
        fi
        newPassword=$(< /dev/urandom tr -dc A-NP-Za-km-np-z2-9 | head -c"${length}"; echo)
    fi

    if ! pmssPasswordValidate "$newPassword"; then
        return 1
    fi

    # Refuse an incomplete reset before changing the Unix credential.
    if ! command -v htpasswd >/dev/null 2>&1; then
        echo "Error: htpasswd is required to update the web password." >&2
        return 1
    fi

    # Non-root PAM conversations require current, new, then retyped passwords.
    if [[ "$userId" != 0 ]]; then
        if ! IFS= read -r -s -p 'Current password: ' currentPassword; then
            echo >&2
            echo "Error: could not read the current password." >&2
            return 1
        fi
        echo >&2
    fi
    if ! {
        if [[ "$userId" != 0 ]]; then
            printf '%s\n' "$currentPassword"
        fi
        printf '%s\n%s\n' "$newPassword" "$newPassword"
    } | passwd "$user"; then
        echo "Error: password change failed."
        return 1
    fi

    local htpasswdFile="$HOME/.lighttpd/.htpasswd"
    local htpasswdFlags="-i -B"
    if [[ ! -f "$htpasswdFile" ]]; then
        htpasswdFlags="$htpasswdFlags -c"
    fi
    # Match the operator reset's stdin transport and bcrypt storage (ADR 0137).
    if ! printf '%s\n' "$newPassword" | (
        umask 077
        htpasswd $htpasswdFlags "$htpasswdFile" "$user"
    ); then
        echo "Error: Unix password changed, but web password update failed. Contact support." >&2
        return 1
    fi

    echo "New password is: $newPassword"
}

pmssPasswordValidate() {
    local password="$1"
    local lower

    if [[ ${#password} -lt 12 ]]; then
        echo "Error: password must be at least 12 characters."
        return 1
    fi

    # Bcrypt truncates after 72 bytes; refuse a Unix/web credential mismatch.
    if ! (
        LC_ALL=C
        [[ ${#password} -le 72 ]]
    ); then
        echo "Error: password must not exceed 72 bytes."
        return 1
    fi

    if [[ "$password" =~ [[:space:]] ]]; then
        echo "Error: password must not contain whitespace."
        return 1
    fi

    if ! [[ "$password" =~ [a-z] ]]; then
        echo "Error: password must include lowercase letters."
        return 1
    fi
    if ! [[ "$password" =~ [A-Z] ]]; then
        echo "Error: password must include uppercase letters."
        return 1
    fi
    if ! [[ "$password" =~ [0-9] ]]; then
        echo "Error: password must include numbers."
        return 1
    fi

    lower=$(printf '%s' "$password" | tr 'A-Z' 'a-z')
    case "$lower" in
        password|password123|letmein|qwerty|admin|welcome|iloveyou|monkey|dragon|sunshine|football|baseball|abc123|123456|1234567|12345678|123456789|1234567890)
            echo "Error: password is too common."
            return 1
            ;;
    esac
    return 0
}

# Display rootless Docker usage instructions
docker-help() {
  cat <<'EOF'
Rootless Docker Usage
=====================

Docker runs in user mode on this system. The daemon is managed for you by the
platform (update-time hooks and cron watchdogs); in normal use you only need
the standard Docker CLI:

    docker ps           # list running containers
    docker images       # list downloaded images
    docker pull IMAGE   # fetch image
    docker run IMAGE    # run container

Optional AI help (if installed)
    pikkumies "Which containers are running?"

The environment variable DOCKER_HOST points at your user daemon:

    export DOCKER_HOST=unix:///run/user/$(id -u)/docker.sock

If you require docker-compose, download the latest binary to ~/bin and make it
executable.

See https://docs.docker.com/engine/security/rootless/ for limitations.

Wireguard container
-------------------
Install the linuxserver.io Wireguard container with:

    docker-install-wireguard.sh [PORT]

The script lives in ~/bin and defaults to a random free port if you do not
specify one. After launch, fetch client configs with
    docker container exec wireguard /app/show-peer 1
EOF
}


# Prefer the per-user systemd runtime directory when available so rootless
# daemons and other user services can attach to the correct socket.
if [ -z "${XDG_RUNTIME_DIR:-}" ]; then
    _uid="$(id -u 2>/dev/null || echo '')"
    if [ -n "$_uid" ] && [ -w "/run/user/$_uid" ]; then
        export XDG_RUNTIME_DIR="/run/user/$_uid"
    fi
    unset _uid
fi

export DOCKER_HOST=unix:///run/user/$(id -u)/docker.sock

# Installer-managed shell extensions (optional)
if [ -f "$HOME/.bashrc.custom" ]; then
    . "$HOME/.bashrc.custom"
fi

# User-specific extensions (optional)
if [ -f "$HOME/.bashrc.user" ]; then
    . "$HOME/.bashrc.user"
fi
