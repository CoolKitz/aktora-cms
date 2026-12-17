#!/usr/bin/env bash

# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
#
# SPDX-License-Identifier: GPL-2.0-or-later

# Developer Certificate of Origin (CONTRIBUTING.md): every commit between <base> and <head> must carry a line
# "Signed-off-by: Name <email>" with the email of its author, as written by "git commit -s".
#   .github/scripts/dco-check.sh <base sha> <head sha>
set -euo pipefail
BASE=${1:?base}
HEAD=${2:?head}

bad=0
count=0
for sha in $(git rev-list --no-merges "$BASE..$HEAD"); do
  count=$((count + 1))
  email=$(git show -s --format='%ae' "$sha")
  # Bots (Dependabot) do not certify anything: their changes are reviewed in the pull request.
  if [[ "$email" == *'[bot]@users.noreply.github.com' ]]; then
    echo "bot  $(git show -s --format='%h %s' "$sha")"
    continue
  fi
  if git show -s --format='%(trailers:key=Signed-off-by,valueonly)' "$sha" | grep -qiF "<$email>"; then
    echo "ok   $(git show -s --format='%h %s' "$sha")"
  else
    echo "::error::Commit $(git show -s --format='%h' "$sha") senza «Signed-off-by: … <$email>»: $(git show -s --format='%s' "$sha")"
    bad=$((bad + 1))
  fi
done

if [ "$bad" -gt 0 ]; then
  echo "$bad commit su $count senza firma DCO. Per aggiungerla: git rebase --signoff $BASE && git push --force-with-lease"
  exit 1
fi
echo "Tutti i $count commit hanno la firma DCO."
