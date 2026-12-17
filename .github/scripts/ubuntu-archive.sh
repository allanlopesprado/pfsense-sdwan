#!/bin/bash
set -euo pipefail

sources=$(mktemp)
trap 'rm -f "$sources"' EXIT

# Use the same verified HTTPS archive for apt calls made by VM actions.
sudo tee /etc/apt/apt.conf.d/70-sdwan-archive >/dev/null <<'APT'
Dir::Etc::sourcelist "/etc/apt/sdwan-ubuntu.list";
Dir::Etc::sourceparts "-";
Acquire::Retries "2";
Acquire::https::Timeout "20";
APT

# Some hosted runners cannot reach the mirror. Keep one signed archive for
# all suites, including subsequent installs made inside the VM actions.
for archive in https://mirrors.mit.edu/ubuntu/ https://archive.ubuntu.com/ubuntu/; do
    for suite in noble noble-updates noble-security; do
        printf 'deb [signed-by=/usr/share/keyrings/ubuntu-archive-keyring.gpg] %s %s main universe\n' "$archive" "$suite"
    done > "$sources"
    sudo install -m 0644 "$sources" /etc/apt/sdwan-ubuntu.list
    if sudo apt-get -o APT::Update::Error-Mode=any update -qq; then
        exit 0
    fi
    printf 'Unable to refresh signed package indexes from %s\n' "$archive" >&2
done
exit 1
