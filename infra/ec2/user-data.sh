#!/bin/bash
# EC2 first-boot script for a CampusHub server (Rocky Linux 9, arm64, us-east-1).
# Paste it into "User data" from a text editor, not from a terminal: terminals add spaces and break lines,
# and cloud-init then silently skips the script.
# Progress: /var/log/cloud-init-output.log, then: journalctl -u campushub-provision
set -euxo pipefail

readonly REPO_URL="https://github.com/patilchetan25/campushub-platform.git"
readonly CHECKOUT="/opt/campushub-platform"

# SSM agent (not in Rocky's image): shell access without SSH keys or an open port 22.
dnf install -y https://s3.us-east-1.amazonaws.com/amazon-ssm-us-east-1/latest/linux_arm64/amazon-ssm-agent.rpm
systemctl enable --now amazon-ssm-agent

# Provisioning runs as its own service, so cloud-init and the SSM agent never wait on it.
dnf install -y git
[ -d "${CHECKOUT}" ] || git clone "${REPO_URL}" "${CHECKOUT}"
systemd-run --unit=campushub-provision "${CHECKOUT}/infra/provision.sh"
