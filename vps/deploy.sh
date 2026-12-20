#!/bin/sh
set -e

BASE_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
NAME="$1"
REPO="${BASE_DIR}/${NAME}.git"

if [ -z "$NAME" ] || [ ! -d "$REPO" ]; then
    echo "ERR: unknown repo '$NAME'"
    exit 1
fi

TARGET=$(git --git-dir="$REPO" config --get deploy.target || true)
BRANCH=$(git --git-dir="$REPO" config --get deploy.branch || echo "main")

if [ -z "$TARGET" ]; then
    echo "ERR: no deploy.target"
    exit 1
fi

echo "[$(date -Iseconds)] Fetch $NAME ($BRANCH)"
git --git-dir="$REPO" fetch --no-tags origin "+refs/heads/$BRANCH:refs/heads/$BRANCH"

echo "[$(date -Iseconds)] Deploy $NAME -> $TARGET"
mkdir -p "$TARGET"
git --git-dir="$REPO" --work-tree="$TARGET" reset --hard "refs/heads/$BRANCH"
echo "[$(date -Iseconds)] OK $NAME"
