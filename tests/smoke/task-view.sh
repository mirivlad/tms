#!/usr/bin/env bash
set -euo pipefail

base_url="${APP_URL:?APP_URL is required}"
base_url="${base_url%/}"
admin_cookies=/tmp/tms-task-view-admin-cookies
foreign_cookies=/tmp/tms-task-view-foreign-cookies

db() {
  docker compose exec -T db mariadb -N -utms -p"$DB_PASS" tms -e "$1"
}

csrf_from() {
  grep -m1 -o 'name="_csrf" value="[^"]*"' "$1" | sed 's/.*value="//;s/"$//'
}

location_from() {
  awk 'BEGIN{IGNORECASE=1} /^Location:/ {gsub("\r",""); print $2}' "$1" | tail -n1
}

login() {
  local username="$1" password="$2" cookies="$3" page="$4"
  curl --fail --silent --cookie-jar "$cookies" "$base_url/login" > "$page"
  local csrf
  csrf=$(csrf_from "$page")
  test -n "$csrf"
  test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
    --cookie "$cookies" --cookie-jar "$cookies" \
    --data-urlencode "_csrf=$csrf" --data-urlencode "username=$username" \
    --data-urlencode "password=$password" "$base_url/login")" = "302"
}

admin_id=$(db "SELECT id FROM users WHERE username='ciadmin' LIMIT 1")
test -n "$admin_id"
admin_password="${TASK_VIEW_ADMIN_PASSWORD:-ci-admin-password-12345}"
login ciadmin "$admin_password" "$admin_cookies" /tmp/tv-login-admin.html

suffix="${RANDOM}-$(date +%s)"
project_name="Task View Project $suffix"
field_name="Task View Field $suffix"

# Personal project created through the real form.
curl --fail --silent --cookie "$admin_cookies" "$base_url/projects" > /tmp/tv-projects.html
project_csrf=$(csrf_from /tmp/tv-projects.html)
test -n "$project_csrf"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$project_csrf" \
  --data-urlencode 'owner_scope=personal' \
  --data-urlencode "name=$project_name" \
  --data-urlencode 'description=Task view project' \
  --data-urlencode 'lifecycle_status=active' \
  "$base_url/projects")" = "302"
project_id=$(db "SELECT id FROM projects WHERE owner_user_id=$admin_id AND name='$project_name' LIMIT 1")
test -n "$project_id"

db "INSERT INTO custom_fields (user_id,project_id,name,field_type,sort_order) VALUES (NULL,$project_id,'$field_name','text',99)"
field_id=$(db "SELECT id FROM custom_fields WHERE project_id=$project_id AND name='$field_name' LIMIT 1")
test -n "$field_id"

curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/new?project_id=$project_id" > /tmp/tv-task-new.html
task_csrf=$(csrf_from /tmp/tv-task-new.html)
test -n "$task_csrf"
project_status=$(sed -n 's/.*<option value="\([0-9][0-9]*\)" selected>.*/\1/p' /tmp/tv-task-new.html | head -n1)
test -n "$project_status"

rich_description='<p>Paragraph <strong>bold</strong> &amp; <a href="https://example.com/path?x=1&amp;y=2" onclick="bad()">safe link</a></p><ul><li>First item</li><li>Second item</li></ul><pre><code>code &lt;tag&gt; &amp; x</code></pre><p>Specials: &lt; &gt; &amp; "quotes"</p><script>alert(1)</script>'

rich_title="Task view rich $suffix"
create_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-create-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "title=$rich_title" \
  --data-urlencode "description=$rich_description" \
  --data-urlencode "status_id=$project_status" \
  --data-urlencode 'priority=high' \
  --data-urlencode 'scheduled_at=2026-10-01T09:30' \
  --data-urlencode 'deadline=2026-10-02T18:45' \
  --data-urlencode "project_id=$project_id" \
  --data-urlencode "custom_fields[$field_id]=Visible field value" \
  "$base_url/tasks")
test "$create_code" = "302"
task_id=$(db "SELECT id FROM tasks WHERE created_by=$admin_id AND title='$rich_title' ORDER BY id DESC LIMIT 1")
test -n "$task_id"
test "$(location_from /tmp/tv-create-headers.txt)" = "/tasks/$task_id"

stored_description=$(db "SELECT description FROM tasks WHERE id=$task_id")
case "$stored_description" in
  *$'\n'*) echo 'Stored description still contains raw newlines next to br tags.' >&2; exit 1 ;;
esac
printf '%s' "$stored_description" | grep -q '<p>Paragraph <strong>bold</strong> &amp; <a href="https://example.com/path?x=1&amp;y=2" rel="noopener noreferrer">safe link</a></p>'
printf '%s' "$stored_description" | grep -q '<ul><li>First item</li><li>Second item</li></ul>'
printf '%s' "$stored_description" | grep -q '<pre><code>code &lt;tag&gt; &amp; x</code></pre>'
printf '%s' "$stored_description" | grep -q 'Specials: &lt; &gt; &amp; "quotes"'
for forbidden in '<script' 'onclick' 'javascript:'; do
  if printf '%s' "$stored_description" | grep -qi "$forbidden"; then
    echo "Unsafe rich description survived sanitization: $forbidden" >&2
    exit 1
  fi
done
test "$(db "SELECT value FROM task_custom_field_values WHERE task_id=$task_id AND field_id=$field_id")" = "Visible field value"
test "$(db "SELECT DATE_FORMAT(scheduled_at,'%Y-%m-%d %H:%i:%s') FROM tasks WHERE id=$task_id")" = "2026-10-01 09:30:00"
test "$(db "SELECT DATE_FORMAT(deadline,'%Y-%m-%d %H:%i:%s') FROM tasks WHERE id=$task_id")" = "2026-10-02 18:45:00"

# Permanent task card is directly accessible and contains all core attributes.
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id" > /tmp/tv-card.html
grep -q 'data-task-view' /tmp/tv-card.html
grep -q "data-task-id=\"$task_id\"" /tmp/tv-card.html
grep -q "#$task_id" /tmp/tv-card.html
grep -q "$rich_title" /tmp/tv-card.html
grep -q "$project_name" /tmp/tv-card.html
grep -q 'High' /tmp/tv-card.html
grep -q '<strong>bold</strong>' /tmp/tv-card.html
grep -q 'href="https://example.com/path?x=1&amp;y=2"' /tmp/tv-card.html
grep -q 'First item' /tmp/tv-card.html
grep -q 'Second item' /tmp/tv-card.html
grep -q '<code>code &lt;tag&gt; &amp; x</code>' /tmp/tv-card.html
grep -q "$field_name" /tmp/tv-card.html
grep -q 'Visible field value' /tmp/tv-card.html
grep -q 'id="discussion"' /tmp/tv-card.html
grep -q 'data-discussion-command="bold"' /tmp/tv-card.html
grep -q 'data-copy-task-link' /tmp/tv-card.html
grep -q "value=\"$base_url/tasks/$task_id\"" /tmp/tv-card.html
grep -q "href=\"/tasks/$task_id/edit\"" /tmp/tv-card.html
if grep -q 'data-task-form' /tmp/tv-card.html; then
  echo 'Task card must not duplicate the edit form.' >&2
  exit 1
fi
if grep -q "data-task-preview=\"$task_id\"" /tmp/tv-card.html; then
  echo 'Task card must not use the legacy preview link.' >&2
  exit 1
fi

# The card is stable after reload and the edit page is an explicit separate action.
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id" > /tmp/tv-card-reload.html
cmp /tmp/tv-card.html /tmp/tv-card-reload.html
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id/edit" > /tmp/tv-edit.html
grep -q 'data-rich-editor' /tmp/tv-edit.html
grep -q "action=\"/tasks/$task_id\"" /tmp/tv-edit.html
grep -q "href=\"/tasks/$task_id\"" /tmp/tv-edit.html
grep -q '&lt;strong&gt;bold&lt;/strong&gt;' /tmp/tv-edit.html
if grep -q '&amp;lt;strong&amp;gt;' /tmp/tv-edit.html; then
  echo 'Edit source double-escaped the task description.' >&2
  exit 1
fi

# The editable description remains unchanged across repeated editor save cycles.
for cycle in 1 2 3; do
  update_code=$(curl --silent --cookie "$admin_cookies" \
    --dump-header /tmp/tv-update-headers.txt --output /dev/null --write-out '%{http_code}' \
    --data-urlencode "_csrf=$task_csrf" \
    --data-urlencode "title=$rich_title" \
    --data-urlencode "description=$stored_description" \
    --data-urlencode "status_id=$project_status" \
    --data-urlencode 'priority=high' \
    --data-urlencode 'scheduled_at=2026-10-01T09:30' \
    --data-urlencode 'deadline=2026-10-02T18:45' \
    --data-urlencode "project_id=$project_id" \
    --data-urlencode "custom_fields[$field_id]=Visible field value" \
    "$base_url/tasks/$task_id")
  test "$update_code" = "302"
  test "$(location_from /tmp/tv-update-headers.txt)" = "/tasks/$task_id"
  test "$(db "SELECT description FROM tasks WHERE id=$task_id")" = "$stored_description"
done

# Quick-add multiline description has no mixed br/newline storage and REST returns clean text.
quick_title="Task view quick $suffix"
quick_response=$(curl --fail --silent -H 'Accept: application/json' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "title=$quick_title" \
  --data-urlencode $'description=Line one\n\nLine two & <3' \
  "$base_url/tasks/quick-add")
printf '%s' "$quick_response" | grep -q '"success":true'
quick_id=$(db "SELECT id FROM tasks WHERE created_by=$admin_id AND title='$quick_title' ORDER BY id DESC LIMIT 1")
test -n "$quick_id"
test "$(db "SELECT description FROM tasks WHERE id=$quick_id")" = 'Line one<br><br>Line two &amp; &lt;3'
curl --fail --silent --cookie "$admin_cookies" "$base_url/api/tasks/$quick_id" > /tmp/tv-quick.json
python3 - /tmp/tv-quick.json <<'PY'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as handle:
    payload = json.load(handle)
assert payload["description"] == "Line one\n\nLine two & <3", payload["description"]
assert payload["description_html"] == "Line one<br><br>Line two &amp; &lt;3", payload["description_html"]
assert "<br>" not in payload["description"]
PY

# REST quick-edit has an explicit format contract: HTML by default and optional markdown/text.
quick_status=$(db "SELECT status_id FROM tasks WHERE id=$quick_id")
test -n "$quick_status"
quick_markdown=$'Use `<script>` as text\n\n- parent\n  - child\n- next\n\n[link](https://example.org/a_(b))'
quick_edit=$(curl --fail --silent --cookie "$admin_cookies" -H 'Accept: application/json' \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "status_id=$quick_status" \
  --data-urlencode "description=$quick_markdown" \
  --data-urlencode 'description_format=markdown' \
  "$base_url/api/tasks/$quick_id/quick-edit")
printf '%s' "$quick_edit" | grep -q '"success":true'
quick_html=$(db "SELECT description FROM tasks WHERE id=$quick_id")
printf '%s' "$quick_html" | grep -q '<code>&lt;script&gt;</code>'
printf '%s' "$quick_html" | grep -q '<li>parent<ul><li>child</li></ul></li><li>next</li>'
printf '%s' "$quick_html" | grep -q 'href="https://example.org/a_(b)"'
if printf '%s' "$quick_html" | grep -q '<script>'; then
  echo 'REST markdown conversion leaked a script element.' >&2
  exit 1
fi
curl --fail --silent --cookie "$admin_cookies" "$base_url/api/tasks/$quick_id" > /tmp/tv-quick-markdown.json
python3 - /tmp/tv-quick-markdown.json <<'PYCHECK'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as handle:
    payload = json.load(handle)
assert payload["description"].startswith("Use <script> as text"), payload["description"]
assert "• parent" in payload["description"] and "• child" in payload["description"]
assert "<code>&lt;script&gt;</code>" in payload["description_html"]
assert '<a href="https://example.org/a_(b)"' in payload["description_html"]
PYCHECK
literal_description=$'Literal <b>bold</b> & line\nnext'
quick_text_edit=$(curl --fail --silent --cookie "$admin_cookies" -H 'Accept: application/json' \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "status_id=$quick_status" \
  --data-urlencode "description=$literal_description" \
  --data-urlencode 'description_format=text' \
  "$base_url/api/tasks/$quick_id/quick-edit")
printf '%s' "$quick_text_edit" | grep -q '"success":true'
test "$(db "SELECT description FROM tasks WHERE id=$quick_id")" = 'Literal &lt;b&gt;bold&lt;/b&gt; &amp; line<br>next'
curl --fail --silent --cookie "$admin_cookies" "$base_url/api/tasks/$quick_id" > /tmp/tv-quick-text.json
python3 - /tmp/tv-quick-text.json <<'PYCHECK'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as handle:
    payload = json.load(handle)
assert payload["description"] == "Literal <b>bold</b> & line\nnext", payload["description"]
assert payload["description_html"] == "Literal &lt;b&gt;bold&lt;/b&gt; &amp; line<br>next"
PYCHECK
before_invalid=$(db "SELECT description FROM tasks WHERE id=$quick_id")
invalid_format_code=$(curl --silent --cookie "$admin_cookies" -H 'Accept: application/json' --output /tmp/tv-invalid-format.json --write-out '%{http_code}' \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "status_id=$quick_status" \
  --data-urlencode 'description=ignored' \
  --data-urlencode 'description_format=unknown' \
  "$base_url/api/tasks/$quick_id/quick-edit")
test "$invalid_format_code" = "422"
test "$(db "SELECT description FROM tasks WHERE id=$quick_id")" = "$before_invalid"

# Old mixed HTML/newline descriptions still render and edit without an implicit DB rewrite.
legacy_title="Task view legacy $suffix"
response=$(curl --fail --silent -H 'Accept: application/json' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$task_csrf" \
  --data-urlencode "title=$legacy_title" \
  "$base_url/tasks/quick-add")
printf '%s' "$response" | grep -q '"success":true'
legacy_id=$(db "SELECT id FROM tasks WHERE created_by=$admin_id AND title='$legacy_title' ORDER BY id DESC LIMIT 1")
test -n "$legacy_id"
db "UPDATE tasks SET description=CONCAT('Legacy line 1<br />','\n','<br />','\n','Legacy &amp; &lt;safe&gt;') WHERE id=$legacy_id"
legacy_before=$(db "SELECT description FROM tasks WHERE id=$legacy_id")
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$legacy_id" > /tmp/tv-legacy-card.html
grep -q 'Legacy line 1<br><br>Legacy &amp; &lt;safe&gt;' /tmp/tv-legacy-card.html
test "$(db "SELECT description FROM tasks WHERE id=$legacy_id")" = "$legacy_before"
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$legacy_id/edit" > /tmp/tv-legacy-edit.html
grep -q 'Legacy line 1&lt;br&gt;&lt;br&gt;Legacy &amp;amp; &amp;lt;safe&amp;gt;' /tmp/tv-legacy-edit.html

# Checklist and attachments are visible and checklist toggling returns to the card.
card_csrf=$(csrf_from /tmp/tv-card.html)
test -n "$card_csrf"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode 'text=Card checklist item' \
  "$base_url/tasks/$task_id/checklist")" = "302"
checklist_id=$(db "SELECT id FROM task_checklist_items WHERE task_id=$task_id AND item_text='Card checklist item' LIMIT 1")
test -n "$checklist_id"
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id" > /tmp/tv-card-checklist.html
grep -q 'Card checklist item' /tmp/tv-card-checklist.html
grep -q "name=\"return_to\" value=\"/tasks/$task_id\"" /tmp/tv-card-checklist.html
toggle_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-toggle-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode "return_to=/tasks/$task_id" \
  "$base_url/tasks/$task_id/checklist/$checklist_id/toggle")
test "$toggle_code" = "302"
test "$(location_from /tmp/tv-toggle-headers.txt)" = "/tasks/$task_id#checklist"
test "$(db "SELECT is_completed FROM task_checklist_items WHERE id=$checklist_id")" = "1"

printf 'task card attachment\n' > /tmp/tv-card-attachment.txt
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  -F "_csrf=$card_csrf" \
  -F 'attachments[]=@/tmp/tv-card-attachment.txt;filename=card-note.txt;type=text/plain' \
  "$base_url/tasks/$task_id/attachments")" = "302"
attachment_id=$(db "SELECT id FROM attachments WHERE task_id=$task_id AND original_name='card-note.txt' ORDER BY id DESC LIMIT 1")
test -n "$attachment_id"
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id" > /tmp/tv-card-attachments.html
grep -q 'card-note.txt' /tmp/tv-card-attachments.html
grep -q "href=\"/tasks/$task_id/attachments/$attachment_id\"" /tmp/tv-card-attachments.html
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id/attachments/$attachment_id" > /tmp/tv-card-attachment-download.txt
cmp /tmp/tv-card-attachment.txt /tmp/tv-card-attachment-download.txt

# Comments are added, replied to, edited and deleted directly on the card.
card_csrf=$(csrf_from /tmp/tv-card-attachments.html)
root_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-comment-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode 'return_to=/tasks/'"$task_id" \
  --data-urlencode 'body=<p>Card root <strong>bold</strong><script>alert(9)</script></p>' \
  "$base_url/tasks/$task_id/discussion")
test "$root_code" = "302"
test "$(location_from /tmp/tv-comment-headers.txt)" = "/tasks/$task_id#discussion"
root_id=$(db "SELECT id FROM discussion_comments WHERE task_id=$task_id AND parent_comment_id IS NULL ORDER BY id DESC LIMIT 1")
test -n "$root_id"
root_body=$(db "SELECT body_html FROM discussion_comments WHERE id=$root_id")
printf '%s' "$root_body" | grep -q '<strong>bold</strong>'
if printf '%s' "$root_body" | grep -qi '<script'; then
  echo 'Card comment sanitizer preserved script content.' >&2
  exit 1
fi
reply_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-reply-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode 'return_to=/tasks/'"$task_id" \
  --data-urlencode 'body=<p>Card reply</p>' \
  "$base_url/tasks/$task_id/discussion/$root_id/reply")
test "$reply_code" = "302"
test "$(location_from /tmp/tv-reply-headers.txt)" = "/tasks/$task_id#discussion"
reply_id=$(db "SELECT id FROM discussion_comments WHERE task_id=$task_id AND parent_comment_id=$root_id ORDER BY id DESC LIMIT 1")
test -n "$reply_id"
edit_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-comment-edit-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode 'return_to=/tasks/'"$task_id" \
  --data-urlencode 'body=<p>Card reply edited</p>' \
  "$base_url/tasks/$task_id/discussion/$reply_id")
test "$edit_code" = "302"
test "$(location_from /tmp/tv-comment-edit-headers.txt)" = "/tasks/$task_id#discussion"
test "$(db "SELECT body_html FROM discussion_comments WHERE id=$reply_id")" = '<p>Card reply edited</p>'
curl --fail --silent --cookie "$admin_cookies" "$base_url/tasks/$task_id" > /tmp/tv-card-comments.html
grep -q 'Card root' /tmp/tv-card-comments.html
grep -q '<strong>bold</strong>' /tmp/tv-card-comments.html
grep -q 'Card reply edited' /tmp/tv-card-comments.html
grep -q 'ciadmin' /tmp/tv-card-comments.html
grep -q 'discussion-comment-meta' /tmp/tv-card-comments.html
delete_code=$(curl --silent --cookie "$admin_cookies" \
  --dump-header /tmp/tv-delete-comment-headers.txt --output /dev/null --write-out '%{http_code}' \
  --data-urlencode "_csrf=$card_csrf" \
  --data-urlencode 'return_to=/tasks/'"$task_id" \
  "$base_url/tasks/$task_id/discussion/$reply_id/delete")
test "$delete_code" = "302"
test "$(location_from /tmp/tv-delete-comment-headers.txt)" = "/tasks/$task_id#discussion"
test "$(db "SELECT deleted_at IS NOT NULL FROM discussion_comments WHERE id=$reply_id")" = "1"

# Foreign users and missing tasks receive 404 and cannot mutate comments.
db "DELETE FROM users WHERE username='taskviewforeign'"
foreign_hash=$(docker compose exec -T app php -r 'echo password_hash("taskview-foreign-password", PASSWORD_DEFAULT);')
foreign_hash_sql=$(printf '%s' "$foreign_hash" | sed "s/'/''/g")
db "INSERT INTO users (username,email,password_hash,role,is_active,email_verified_at,approved_at)
    VALUES ('taskviewforeign','taskviewforeign@example.invalid','$foreign_hash_sql','user',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())"
foreign_id=$(db "SELECT id FROM users WHERE username='taskviewforeign' LIMIT 1")
test -n "$foreign_id"
login taskviewforeign taskview-foreign-password "$foreign_cookies" /tmp/tv-login-foreign.html
test "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$foreign_cookies" "$base_url/tasks/$task_id")" = "404"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$foreign_cookies" "$base_url/tasks/$task_id/edit")" = "404"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$foreign_cookies" "$base_url/api/tasks/$task_id")" = "404"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$foreign_cookies" "$base_url/tasks/2147483647")" = "404"
curl --fail --silent --cookie "$foreign_cookies" "$base_url/settings/profile" > /tmp/tv-foreign-profile.html
foreign_csrf=$(csrf_from /tmp/tv-foreign-profile.html)
test -n "$foreign_csrf"
comments_before=$(db "SELECT COUNT(*) FROM discussion_comments WHERE task_id=$task_id")
curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$foreign_cookies" \
  --data-urlencode "_csrf=$foreign_csrf" \
  --data-urlencode 'return_to=/tasks/'"$task_id" \
  --data-urlencode 'body=<p>Foreign card comment</p>' \
  "$base_url/tasks/$task_id/discussion" > /tmp/tv-foreign-comment-code.txt
test "$(cat /tmp/tv-foreign-comment-code.txt)" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE task_id=$task_id")" = "$comments_before"

# Cleanup this smoke fixture through the real routes where possible.
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$card_csrf" \
  "$base_url/tasks/$task_id/delete")" = "302"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$card_csrf" \
  "$base_url/tasks/$quick_id/delete")" = "302"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$card_csrf" \
  "$base_url/tasks/$legacy_id/delete")" = "302"
curl --fail --silent --cookie "$admin_cookies" "$base_url/projects/$project_id/settings" > /tmp/tv-project-settings.html
project_delete_csrf=$(csrf_from /tmp/tv-project-settings.html)
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
  --cookie "$admin_cookies" \
  --data-urlencode "_csrf=$project_delete_csrf" \
  "$base_url/projects/$project_id/delete")" = "302"
db "DELETE FROM custom_fields WHERE id=$field_id"
db "DELETE FROM users WHERE id=$foreign_id"
test "$(db "SELECT COUNT(*) FROM tasks WHERE id IN ($task_id,$quick_id,$legacy_id)")" = "0"
test "$(db "SELECT COUNT(*) FROM projects WHERE id=$project_id")" = "0"
test "$(db "SELECT COUNT(*) FROM custom_fields WHERE id=$field_id")" = "0"

echo "Task view card and description round-trip smoke passed"
