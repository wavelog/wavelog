#!/bin/bash

# Lists Weblate translators which are missing in the README, as ready-to-paste Markdown.
#
# Usage: WEBLATE_TOKEN=wlu_xxx .github/new_translators.sh [days]    (default: 90)
#
# The token is required because anonymous API access is heavily rate limited.
# Get yours at https://translate.wavelog.org/accounts/profile/#api
# Requires: curl, git, jq

set -euo pipefail

: "${WEBLATE_TOKEN:?is not set, see https://translate.wavelog.org/accounts/profile/#api}"

host="https://translate.wavelog.org"
readme="$(dirname "$0")/../README.md"
since=$(jq -rn --argjson days "${1:-90}" 'now - $days * 86400 | todate')

# Weblate usernames of the core team, not listed as translators
ignore="HB9HIL DF2ET DJ7NT LA8AJA AndreasK79"

# Actions: 2 = translation changed, 5 = translation added, 7 = suggestion accepted
url="$host/api/projects/wavelog/changes/?page_size=1000&action=2&action=5&action=7&timestamp_after=$since"
authors=""
while [[ -n "$url" ]]; do
	page=$(curl -fsS -H "Authorization: Token $WEBLATE_TOKEN" "$url")
	authors+=$(jq -r '.results[].author // empty | sub(".*/users/"; "") | rtrimstr("/")' <<< "$page")$'\n'
	url=$(jq -r '.next // empty' <<< "$page")
done

known=$(grep -oE 'translate\.wavelog\.org/user/[^/)]+' "$readme" | sed 's|.*/||'; tr ' ' '\n' <<< "$ignore")

translators=$(sed -n '/^Translators:/,/^If you/p' "$readme")
git_authors=$(git -C "$(dirname "$0")" log --format='%ae%x09%an' | sort -u)

# Names containing a colon are bots (e.g. webhook:github)
sort -fu <<< "$authors" | grep -vE '^$|:|^anonymous$|^deleted-' | grep -vixFf <(echo "$known") | while read -r user; do
	# The full name is only publicly available in the title of the profile page
	name=$(curl -fsS "$host/user/$user/" | sed -n 's/^ *\(.*\) @ Wavelog Translations$/\1/p' | head -n 1)
	echo "[${name:-$user}]($host/user/$user/)"

	# Renamed accounts: same commit mail address, but another author name which is already in the README
	awk -F'\t' -v name="${name:-$user}" '
		$2 == name { mails[$1] }
		{ mail[NR] = $1; author[NR] = $2 }
		END { for (i in mail) if (mail[i] in mails && author[i] != name) print author[i] }
	' <<< "$git_authors" | sort -u | while read -r alias; do
		if grep -qiF -e "[$alias]" -e "[$alias (" <<< "$translators"; then
			echo "  ^ probably renamed, already listed as: $alias"
		fi
	done
done || true
