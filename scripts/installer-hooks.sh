#!/usr/bin/env bash
# Active les hooks versionnés du dépôt (scripts/hooks/), dont le pre-push R7 (ai-engine-tools#17).
set -euo pipefail
trap 'echo "[ERR] code=installer_hooks_echec ligne=${LINENO}" >&2' ERR
ROOT="$(git rev-parse --show-toplevel)"
chmod +x "${ROOT}/scripts/hooks/"* "${ROOT}/scripts/verif-erreurs.sh"
git -C "${ROOT}" config core.hooksPath scripts/hooks
echo "[OK] core.hooksPath=scripts/hooks"
