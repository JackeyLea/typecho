#!/usr/bin/env bash
# Local-only PR helper: check whether the current branch is ready for an upstream
# pull request, then print a ready-to-paste title, body and compare link.
#
#   tools/pr-prepare.sh                    # readiness check + title/body
#   tools/pr-prepare.sh --title "..."      # use an explicit PR title
#   tools/pr-prepare.sh --with-tests       # also run the 8.2 + 7.4 suites first
#   tools/pr-prepare.sh --base dev         # compare against another base branch
#
# Env: UPSTREAM_REPO (default typecho/typecho), BASE_BRANCH (default master).
# This file is in .git/info/exclude: never commit it.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

UPSTREAM_REPO="${UPSTREAM_REPO:-typecho/typecho}"
BASE_BRANCH="${BASE_BRANCH:-master}"
TITLE=""
WITH_TESTS=0

usage() {
    sed -n '2,12p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

while [ $# -gt 0 ]; do
    case "$1" in
        --title)
            TITLE="$2"
            shift 2
            ;;
        --with-tests)
            WITH_TESTS=1
            shift
            ;;
        --base)
            BASE_BRANCH="$2"
            shift 2
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            echo "error: unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

branch="$(git rev-parse --abbrev-ref HEAD)"
fail=0

check() {
    if [ "$1" = 1 ]; then
        printf '  [ok]   %s\n' "$2"
    else
        printf '  [FAIL] %s\n' "$2"
        fail=1
    fi
}

echo "== PR readiness for '$branch' -> ${UPSTREAM_REPO}:${BASE_BRANCH}"

if [ "$branch" != "$BASE_BRANCH" ] && [ "$branch" != "HEAD" ]; then
    check 1 "not on $BASE_BRANCH"
else
    check 0 "not on $BASE_BRANCH (create a topic branch first)"
fi

# Never let an unreachable remote hang the check: bounded fetch, silent failure
if command -v timeout >/dev/null 2>&1; then
    GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="${GIT_SSH_COMMAND:-ssh -o ConnectTimeout=5 -o BatchMode=yes}" \
        timeout 10 git fetch origin "$BASE_BRANCH" -q 2>/dev/null || true
fi

if git rev-parse --verify -q "origin/$BASE_BRANCH" >/dev/null; then
    ahead="$(git rev-list --count "origin/$BASE_BRANCH..HEAD")"
    if [ "$ahead" -gt 0 ]; then
        check 1 "commits ahead of origin/$BASE_BRANCH: $ahead"
    else
        check 0 "commits ahead of origin/$BASE_BRANCH: 0"
    fi
else
    check 0 "origin/$BASE_BRANCH exists (run: git fetch origin $BASE_BRANCH)"
fi

if git diff --quiet && git diff --cached --quiet && [ -z "$(git ls-files --others --exclude-standard)" ]; then
    check 1 "working tree clean"
else
    check 0 "working tree clean (commit or stash changes; untracked files count)"
fi

if git rev-parse --verify -q "origin/$branch" >/dev/null; then
    if [ "$(git rev-parse HEAD)" = "$(git rev-parse "origin/$branch")" ]; then
        check 1 "branch pushed and up to date (origin/$branch)"
    else
        check 0 "branch pushed and up to date (push: git push origin $branch)"
    fi
else
    check 0 "branch pushed to origin ($branch)"
fi

if [ "$WITH_TESTS" = 1 ]; then
    if [ -x tools/docker-test.sh ]; then
        for ver in 8.2 7.4; do
            if tools/docker-test.sh --php "$ver" >/dev/null 2>&1; then
                check 1 "PHPUnit on PHP $ver"
            else
                check 0 "PHPUnit on PHP $ver"
            fi
        done
    else
        check 0 "tools/docker-test.sh available (run the suites manually)"
    fi
fi

echo

if [ "$fail" -ne 0 ]; then
    echo "=> NOT ready: fix the [FAIL] items above, then re-run."
    exit 1
fi

owner=""
origin_url="$(git remote get-url origin 2>/dev/null || true)"

case "$origin_url" in
    git@github.com:*) owner="$(printf '%s' "$origin_url" | sed -E 's|git@github.com:([^/]+)/.*|\1|')" ;;
    ssh://git@github.com/*) owner="$(printf '%s' "$origin_url" | sed -E 's|ssh://git@github.com/([^/]+)/.*|\1|')" ;;
    https://github.com/*) owner="$(printf '%s' "$origin_url" | sed -E 's|https://github.com/([^/]+)/.*|\1|')" ;;
esac

commits="$(git log --reverse --format='%s' "origin/$BASE_BRANCH..HEAD" 2>/dev/null || true)"
commit_count="$(printf '%s\n' "$commits" | grep -c . || true)"

if [ -z "$TITLE" ]; then
    if [ "$commit_count" -eq 1 ]; then
        TITLE="$commits"
    else
        TITLE="$(printf '%s' "$commits" | tail -n 1)"
        echo "note: $commit_count commits; the title below is only a suggestion — adjust it." >&2
    fi
fi

echo "== Suggested PR title"
echo
echo "$TITLE"
echo
echo "== Suggested PR body (upstream template)"
echo
echo 'Fixes #<issue-number>'
echo
echo '## Proposed Changes'
echo
while IFS= read -r subject; do
    [ -n "$subject" ] && printf -- '- %s\n' "$subject"
done <<< "$commits"

if [ -n "$owner" ]; then
    echo
    echo "== Compare link"
    echo
    echo "https://github.com/${UPSTREAM_REPO}/compare/${BASE_BRANCH}...${owner}:${branch}?expand=1"
fi

echo
echo "Reminder: ${UPSTREAM_REPO} PRs need base '${BASE_BRANCH}' from your fork; local-only"
echo "files (docker env, docs) are already excluded from git and must stay out of the PR."
