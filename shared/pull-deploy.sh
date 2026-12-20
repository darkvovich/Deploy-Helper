#!/bin/sh
set -e
REPO="$1"
if [ -z "$REPO" ] || [ ! -d "$REPO" ]; then
    echo "ERR: no repo path"
    exit 1
fi
TARGET=$(git --git-dir="$REPO" config --get deploy.target || true)
BRANCH=$(git --git-dir="$REPO" config --get deploy.branch || echo "main")
if [ -z "$TARGET" ]; then
    echo "ERR: no deploy.target"
    exit 1
fi
echo "Fetch $BRANCH"
if ! git --git-dir="$REPO" fetch --no-tags origin "+refs/heads/$BRANCH:refs/heads/$BRANCH"; then
    echo "ERR: fetch failed (branch '$BRANCH'?)"
    exit 1
fi
echo "Deploy $BRANCH -> $TARGET"
mkdir -p "$TARGET"
git --git-dir="$REPO" --work-tree="$TARGET" reset --hard "$BRANCH"
echo "OK"
