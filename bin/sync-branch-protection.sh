#!/usr/bin/env bash
#
# Sync the required status checks of the `main` branch protection with the
# check runs actually reported by CI on the latest `main` commit.
#
# The non-blocking Doctrine ORM 4 job is excluded from the required checks.
#
# Usage: bin/sync-branch-protection.sh [--yes]
#   --yes   apply the change without asking for confirmation
#
# Environment:
#   REPO    owner/name of the GitHub repository (default: deduced with `gh repo view`)

set -euo pipefail

BRANCH=main
ASSUME_YES=false

usage() {
    sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
}

for arg in "$@"; do
    case "$arg" in
        -y | --yes) ASSUME_YES=true ;;
        -h | --help)
            usage
            exit 0
            ;;
        *)
            echo "Unknown argument: $arg" >&2
            usage >&2
            exit 2
            ;;
    esac
done

for cmd in gh jq diff; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "Error: '$cmd' is required but not installed." >&2
        exit 1
    fi
done

if ! gh auth status >/dev/null 2>&1; then
    echo "Error: the GitHub CLI is not authenticated. Run 'gh auth login' first." >&2
    exit 1
fi

REPO="${REPO:-$(gh repo view --json nameWithOwner -q .nameWithOwner)}"
echo "Repository: $REPO (branch: $BRANCH)"

# Check runs reported on the latest commit of the branch, minus the non-blocking ORM 4 job.
desired="$(
    gh api "repos/$REPO/commits/$BRANCH/check-runs" --paginate --jq '.check_runs[].name' \
        | { grep -viF 'orm 4' || true; } \
        | sort -u
)"

if [[ -z "$desired" ]]; then
    echo "Error: no check runs found on the latest '$BRANCH' commit; CI has not run there yet." >&2
    exit 1
fi

# Current required checks; a 404 means the branch is not protected yet.
current=""
if protection="$(gh api "repos/$REPO/branches/$BRANCH/protection" 2>&1)"; then
    current="$(jq -r '.required_status_checks.contexts // [] | .[]' <<<"$protection" | sort -u)"
elif [[ "$protection" == *"HTTP 404"* ]]; then
    echo "No protection rule on '$BRANCH' yet: it will be created."
else
    echo "Error: cannot read the protection of '$BRANCH':" >&2
    echo "$protection" >&2
    exit 1
fi

echo
echo "Required status checks (- current, + new):"
if [[ "$current" == "$desired" ]]; then
    echo "  (no change)"
    while IFS= read -r check; do
        echo "  $check"
    done <<<"$desired"
    exit 0
fi
diff -u --label current --label new \
    <(if [[ -n "$current" ]]; then printf '%s\n' "$current"; fi) \
    <(printf '%s\n' "$desired") || true
echo

if [[ "$ASSUME_YES" != true ]]; then
    answer=""
    read -r -p "Apply this protection to '$BRANCH'? [o/N] " answer || true
    case "$answer" in
        o | O | oui | Oui | OUI | y | Y | yes | Yes | YES) ;;
        *)
            echo "Aborted, nothing changed."
            exit 0
            ;;
    esac
fi

payload="$(
    jq -n --arg contexts "$desired" '{
        required_status_checks: {
            strict: true,
            contexts: ($contexts | split("\n") | map(select(length > 0)))
        },
        enforce_admins: false,
        required_pull_request_reviews: null,
        restrictions: null
    }'
)"

gh api --method PUT "repos/$REPO/branches/$BRANCH/protection" --input - <<<"$payload" >/dev/null

echo "Protection updated. Required status checks now on '$BRANCH':"
gh api "repos/$REPO/branches/$BRANCH/protection" --jq '.required_status_checks.contexts[]' \
    | sort | sed 's/^/  /'
