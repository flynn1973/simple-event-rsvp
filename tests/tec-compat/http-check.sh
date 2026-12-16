#!/usr/bin/env bash
# Opens the test events like a visitor would and submits a registration.
#   http-check.sh <urls-file> <wordpress-dir>
# <urls-file> lines: "<kind> <url> <event_id>" (written by check.php).
set -uo pipefail

urls_file=$1
wp_dir=$2
failures=0
ok()   { echo "  ok    $*"; }
fail() { echo "  FAIL  $*"; failures=$((failures + 1)); }

echo "Event pages over HTTP"
first_url=""
first_id=""
while read -r kind url id; do
	[ -z "$kind" ] && continue
	html=$(curl -sSL --max-time 30 "$url") || { fail "$kind: could not load $url"; continue; }
	count=$(grep -o 'class="serv-rsvp__form"' <<<"$html" | wc -l)
	if [ "$count" -eq 1 ]; then
		ok "$kind: event page shows the RSVP form exactly once"
	else
		fail "$kind: event page shows the RSVP form $count times (expected 1) - $url"
		# Evidence for debugging: which TEC template rendered the page, and any RSVP markup.
		echo "        body classes: $(grep -oP '<body[^>]*class="\K[^"]+' <<<"$html" | head -1)"
		echo "        RSVP markup:  $(grep -o 'serv-rsvp[a-z_-]*' <<<"$html" | sort | uniq -c | tr '\n' ' ')"
		echo "        TEC markers:  $(grep -oE 'tribe-events-single[a-z_-]*|tribe-blocks-editor|tribe-block[a-z_-]*|tec-events-single[a-z_-]*' <<<"$html" | sort -u | head -12 | tr '\n' ' ')"
		echo "        content:      $(grep -c 'made with the block editor' <<<"$html") occurrence(s) of the event text"
	fi
	price_count=$(grep -o 'class="serv-price"' <<<"$html" | wc -l)
	if [ "$price_count" -eq 1 ]; then
		ok "$kind: event page shows the price exactly once"
	else
		fail "$kind: event page shows the price $price_count times (expected 1) - $url"
	fi
	price_pos=$(grep -bo 'class="serv-price"' <<<"$html" | head -1 | cut -d: -f1)
	form_pos=$(grep -bo 'class="serv-rsvp__form"' <<<"$html" | head -1 | cut -d: -f1)
	if [ -n "$price_pos" ] && [ -n "$form_pos" ] && [ "$price_pos" -lt "$form_pos" ]; then
		ok "$kind: price comes before the RSVP form"
	elif [ -n "$price_pos" ] && [ -n "$form_pos" ]; then
		fail "$kind: price comes after the RSVP form"
	fi
	if [ -z "$first_url" ] && [ "$count" -ge 1 ]; then
		first_url=$url
		first_id=$id
		first_html=$html
	fi
done <"$urls_file"

echo "Registration"
if [ -z "$first_url" ]; then
	fail "no event page with a form to register on"
else
	token=$(grep -oP 'name="_serv_nonce" value="\K[^"]+' <<<"$first_html" | head -1)
	action=$(grep -oP '<form class="serv-rsvp__form" method="post" action="\K[^"]+' <<<"$first_html" | head -1)
	if [ -z "$token" ] || [ -z "$action" ]; then
		fail "form token or action not found on $first_url"
	else
		redirect=$(curl -sS --max-time 30 -o /dev/null -w '%{redirect_url}' \
			--data-urlencode "action=serv_rsvp" \
			--data-urlencode "serv_event=$first_id" \
			--data-urlencode "_serv_nonce=$token" \
			--data-urlencode "serv_name=Compat Test" \
			--data-urlencode "serv_email=compat-test@example.com" \
			"$action")
		if [[ "$redirect" == *"serv_msg=checkemail"* ]]; then
			ok "submitting the form leads to the \"check your email\" step"
		else
			fail "unexpected redirect after submitting: ${redirect:-<none>}"
		fi
		pending=$(cd "$wp_dir" && wp eval-file "$(dirname "$0")/count-pending.php" 2>/dev/null)
		if [ "$pending" = "1" ]; then
			ok "one unconfirmed registration is stored"
		else
			fail "expected 1 unconfirmed registration, found ${pending:-?}"
		fi
	fi
fi

if [ "$failures" -gt 0 ]; then
	echo
	echo "$failures HTTP check(s) failed."
	exit 1
fi
echo
echo "All HTTP checks passed."
