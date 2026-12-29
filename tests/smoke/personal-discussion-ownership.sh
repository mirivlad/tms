#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${APP_URL:-http://127.0.0.1:18080}"
ADMIN_COOKIES=/tmp/tms-cookies
SECOND_COOKIES=/tmp/tms-personal-second-cookies

db() {
  docker compose exec -T db mariadb -N -utms -p"$DB_PASS" tms -e "$1"
}

csrf_from() {
  grep -m1 -o 'name="_csrf" value="[^"]*"' "$1" | sed 's/.*value="//;s/"$//'
}

login() {
  local username="$1" password="$2" cookies="$3"
  curl --fail --silent --cookie-jar "$cookies" "$BASE_URL/login" > /tmp/personal-ownership-login.html
  local csrf
  csrf=$(csrf_from /tmp/personal-ownership-login.html)
  test -n "$csrf"
  test "$(curl --silent -o /dev/null -w '%{http_code}' \
    --cookie "$cookies" --cookie-jar "$cookies" \
    --data-urlencode "_csrf=$csrf" --data-urlencode "username=$username" \
    --data-urlencode "password=$password" "$BASE_URL/login")" = "302"
}

admin_id=$(db "SELECT id FROM users WHERE username='ciadmin' LIMIT 1")
test -n "$admin_id"
db "DELETE FROM users WHERE username='personalowner2'"
second_hash=$(docker compose exec -T app php -r 'echo password_hash("personal-owner-second-password", PASSWORD_DEFAULT);')
second_hash_sql=$(printf '%s' "$second_hash" | sed "s/'/''/g")
db "INSERT INTO users (
      username, email, password_hash, role, is_active, email_verified_at, approved_at
    ) VALUES (
      'personalowner2', 'personalowner2@example.invalid', '$second_hash_sql',
      'user', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
    )"
second_id=$(db "SELECT id FROM users WHERE username='personalowner2' LIMIT 1")
test -n "$second_id"
login personalowner2 personal-owner-second-password "$SECOND_COOKIES"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/teams" > /tmp/personal-ownership-teams.html
admin_teams_csrf=$(csrf_from /tmp/personal-ownership-teams.html)
test -n "$admin_teams_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_teams_csrf" --data-urlencode 'name=Personal Ownership Team' \
  --data-urlencode 'description=Two leads ownership smoke' "$BASE_URL/teams")
test "$code" = "302"
team_id=$(db "SELECT id FROM teams WHERE created_by=$admin_id AND name='Personal Ownership Team' ORDER BY id DESC LIMIT 1")
test -n "$team_id"
db "INSERT INTO team_members (team_id,user_id,role,joined_at)
    VALUES ($team_id,$second_id,'lead',UTC_TIMESTAMP())"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects?owner=personal" > /tmp/personal-ownership-projects.html
project_csrf=$(csrf_from /tmp/personal-ownership-projects.html)
test -n "$project_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$project_csrf" --data-urlencode 'owner_scope=personal' \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects")
test "$code" = "302"
project_id=$(db "SELECT id FROM projects WHERE owner_user_id=$admin_id AND name='Personal Ownership Project' LIMIT 1")
test -n "$project_id"

response=$(curl --fail --silent -H 'Accept: application/json' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$project_csrf" --data-urlencode 'title=Personal ownership task' \
  --data-urlencode 'description=Original ownership task description' \
  --data-urlencode "project_id=$project_id" "$BASE_URL/tasks/quick-add")
printf '%s' "$response" | grep -q '"success":true'
task_id=$(db "SELECT id FROM tasks WHERE project_id=$project_id AND title='Personal ownership task' LIMIT 1")
test -n "$task_id"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-admin-project.html
admin_discussion_csrf=$(csrf_from /tmp/personal-ownership-admin-project.html)
test -n "$admin_discussion_csrf"
grep -q 'id="discussion"' /tmp/personal-ownership-admin-project.html
grep -q 'class="discussion-composer discussion-editor"' /tmp/personal-ownership-admin-project.html
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_discussion_csrf" \
  --data-urlencode 'body=<p>Admin personal project root</p>' \
  "$BASE_URL/projects/$project_id/discussion")
test "$code" = "302"
admin_root=$(db "SELECT id FROM discussion_comments WHERE project_id=$project_id AND parent_comment_id IS NULL AND author_user_id=$admin_id ORDER BY id DESC LIMIT 1")
test -n "$admin_root"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_discussion_csrf" \
  --data-urlencode 'body=<p>Admin personal project reply</p>' \
  "$BASE_URL/projects/$project_id/discussion/$admin_root/reply")
test "$code" = "302"
admin_reply=$(db "SELECT id FROM discussion_comments WHERE parent_comment_id=$admin_root ORDER BY id DESC LIMIT 1")
test -n "$admin_reply"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_discussion_csrf" \
  --data-urlencode 'body=<p>Admin personal project root edited</p>' \
  "$BASE_URL/projects/$project_id/discussion/$admin_root")
test "$code" = "302"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-admin-task.html
admin_task_csrf=$(csrf_from /tmp/personal-ownership-admin-task.html)
test -n "$admin_task_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_task_csrf" \
  --data-urlencode 'body=<p>Admin personal task root</p>' \
  "$BASE_URL/tasks/$task_id/discussion")
test "$code" = "302"
admin_task_root=$(db "SELECT id FROM discussion_comments WHERE task_id=$task_id AND parent_comment_id IS NULL AND author_user_id=$admin_id ORDER BY id DESC LIMIT 1")
test -n "$admin_task_root"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_task_csrf" \
  --data-urlencode 'body=<p>Admin personal task reply</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$admin_task_root/reply")
test "$code" = "302"
admin_task_reply=$(db "SELECT id FROM discussion_comments WHERE parent_comment_id=$admin_task_root ORDER BY id DESC LIMIT 1")
test -n "$admin_task_reply"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_task_csrf" \
  --data-urlencode 'body=<p>Admin personal task root edited</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$admin_task_root")
test "$code" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE id IN ($admin_root,$admin_reply,$admin_task_root,$admin_task_reply) AND team_id IS NULL")" = "4"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_root AND event_type='discussion.comment.created' AND visibility_user_id=$admin_id AND visibility_team_id IS NULL")" = "1"
test "$(db "SELECT description FROM projects WHERE id=$project_id")" = "Original ownership description"
test "$(db "SELECT description FROM tasks WHERE id=$task_id")" = "Original ownership task description"

# Transfer A's personal project to the shared team. Both A and B are leads.
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-admin-settings.html
admin_settings_csrf=$(csrf_from /tmp/personal-ownership-admin-settings.html)
test -n "$admin_settings_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_settings_csrf" --data-urlencode "owner_scope=team:$team_id" \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_team_id FROM projects WHERE id=$project_id")" = "$team_id"
test "$(db "SELECT owner_user_id IS NULL FROM projects WHERE id=$project_id")" = "1"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-team-admin.html
team_admin_csrf=$(csrf_from /tmp/personal-ownership-team-admin.html)
if grep -q 'Admin personal project root' /tmp/personal-ownership-team-admin.html; then
  echo 'Personal project history leaked into team context.' >&2
  exit 1
fi
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$team_admin_csrf" --data-urlencode 'body=<p>Admin team history</p>' \
  "$BASE_URL/projects/$project_id/discussion")
test "$code" = "302"
team_note_a=$(db "SELECT id FROM discussion_comments WHERE project_id=$project_id AND body_html LIKE '%Admin team history%' LIMIT 1")
test -n "$team_note_a"
test "$(db "SELECT team_id FROM discussion_comments WHERE id=$team_note_a")" = "$team_id"

curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-team-second.html
team_second_csrf=$(csrf_from /tmp/personal-ownership-team-second.html)
test -n "$team_second_csrf"
grep -q 'Admin team history' /tmp/personal-ownership-team-second.html
if grep -q 'Admin personal project root' /tmp/personal-ownership-team-second.html; then
  echo 'Personal project history leaked to second team lead.' >&2
  exit 1
fi
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$team_second_csrf" --data-urlencode 'body=<p>Second team history</p>' \
  "$BASE_URL/projects/$project_id/discussion")
test "$code" = "302"
team_note_b=$(db "SELECT id FROM discussion_comments WHERE project_id=$project_id AND body_html LIKE '%Second team history%' LIMIT 1")
test -n "$team_note_b"
test "$(db "SELECT team_id FROM discussion_comments WHERE id=$team_note_b")" = "$team_id"

# Second team lead B takes the project into personal ownership.
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-second-settings.html
second_settings_csrf=$(csrf_from /tmp/personal-ownership-second-settings.html)
test -n "$second_settings_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_settings_csrf" --data-urlencode 'owner_scope=personal' \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_user_id FROM projects WHERE id=$project_id")" = "$second_id"
test "$(db "SELECT owner_team_id IS NULL FROM projects WHERE id=$project_id")" = "1"

# B's personal view must not expose A's personal history or team history.
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-b-empty-project.html
second_discussion_csrf=$(csrf_from /tmp/personal-ownership-b-empty-project.html)
test -n "$second_discussion_csrf"
grep -q 'id="discussion"' /tmp/personal-ownership-b-empty-project.html
grep -q 'src="/assets/discussions.js"' /tmp/personal-ownership-b-empty-project.html
for marker in 'Admin personal project root' 'Admin personal project reply' 'Admin team history' 'Second team history'; do
  if grep -q "$marker" /tmp/personal-ownership-b-empty-project.html; then
    echo "Historical comment leaked to new personal owner: $marker" >&2
    exit 1
  fi
done
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-b-empty-task.html
second_task_csrf=$(csrf_from /tmp/personal-ownership-b-empty-task.html)
test -n "$second_task_csrf"
if grep -q 'Admin personal task root\|Admin personal task reply' /tmp/personal-ownership-b-empty-task.html; then
  echo 'Personal task history leaked to new personal owner.' >&2
  exit 1
fi
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id" > /tmp/personal-ownership-b-project-show.html
if grep -q 'Admin personal project root' /tmp/personal-ownership-b-project-show.html; then
  echo 'Personal project history leaked into new owner overview.' >&2
  exit 1
fi

# B can create, reply, edit and delete own personal comments/tasks.
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" --data-urlencode 'body=<p>Second personal project root</p>' \
  "$BASE_URL/projects/$project_id/discussion")
test "$code" = "302"
b_root=$(db "SELECT id FROM discussion_comments WHERE project_id=$project_id AND author_user_id=$second_id ORDER BY id DESC LIMIT 1")
test -n "$b_root"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" --data-urlencode 'body=<p>Second personal project reply</p>' \
  "$BASE_URL/projects/$project_id/discussion/$b_root/reply")
test "$code" = "302"
b_reply=$(db "SELECT id FROM discussion_comments WHERE parent_comment_id=$b_root ORDER BY id DESC LIMIT 1")
test -n "$b_reply"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" --data-urlencode 'body=<p>Second personal project root edited</p>' \
  "$BASE_URL/projects/$project_id/discussion/$b_root")
test "$code" = "302"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" \
  "$BASE_URL/projects/$project_id/discussion/$b_reply/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NOT NULL FROM discussion_comments WHERE id=$b_reply")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$b_root AND event_type='discussion.comment.created' AND visibility_user_id=$second_id AND visibility_team_id IS NULL")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$b_root AND event_type='discussion.comment.updated' AND visibility_user_id=$second_id AND visibility_team_id IS NULL")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$b_reply AND event_type='discussion.comment.deleted' AND visibility_user_id=$second_id AND visibility_team_id IS NULL")" = "1"

code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Second personal task root</p>' \
  "$BASE_URL/tasks/$task_id/discussion")
test "$code" = "302"
b_task_root=$(db "SELECT id FROM discussion_comments WHERE task_id=$task_id AND author_user_id=$second_id AND parent_comment_id IS NULL ORDER BY id DESC LIMIT 1")
test -n "$b_task_root"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Second personal task reply</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$b_task_root/reply")
test "$code" = "302"
b_task_reply=$(db "SELECT id FROM discussion_comments WHERE parent_comment_id=$b_task_root ORDER BY id DESC LIMIT 1")
test -n "$b_task_reply"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Second personal task reply edited</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$b_task_reply")
test "$code" = "302"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Second personal task temp</p>' \
  "$BASE_URL/tasks/$task_id/discussion")
test "$code" = "302"
b_task_temp=$(db "SELECT id FROM discussion_comments WHERE task_id=$task_id AND body_html LIKE '%Second personal task temp%' ORDER BY id DESC LIMIT 1")
test -n "$b_task_temp"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" "$BASE_URL/tasks/$task_id/discussion/$b_task_temp/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NOT NULL FROM discussion_comments WHERE id=$b_task_temp")" = "1"
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-b-task-counts.html
grep -q '2 messages' /tmp/personal-ownership-b-task-counts.html
if grep -q '4 messages' /tmp/personal-ownership-b-task-counts.html; then
  echo 'Personal task comment counters included old owner history.' >&2
  exit 1
fi

# B cannot mutate or reply to A's hidden personal comments.
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" --data-urlencode 'body=<p>Forged reply to A</p>' \
  "$BASE_URL/projects/$project_id/discussion/$admin_root/reply")
test "$code" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE parent_comment_id=$admin_root")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" --data-urlencode 'body=<p>Forged edit of A</p>' \
  "$BASE_URL/projects/$project_id/discussion/$admin_root")
test "$code" = "302"
grep -q 'Admin personal project root edited' < <(db "SELECT body_html FROM discussion_comments WHERE id=$admin_root")
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_discussion_csrf" \
  "$BASE_URL/projects/$project_id/discussion/$admin_reply/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NULL FROM discussion_comments WHERE id=$admin_reply")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Forged task reply to A</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$admin_task_root/reply")
test "$code" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE parent_comment_id=$admin_task_root")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" --data-urlencode 'body=<p>Forged task edit of A</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$admin_task_root")
test "$code" = "302"
grep -q 'Admin personal task root edited' < <(db "SELECT body_html FROM discussion_comments WHERE id=$admin_task_root")
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_task_csrf" \
  "$BASE_URL/tasks/$task_id/discussion/$admin_task_reply/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NULL FROM discussion_comments WHERE id=$admin_task_reply")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_root AND event_type='discussion.comment.updated'")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_root AND visibility_user_id=$second_id")" = "0"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_task_root AND visibility_user_id=$second_id")" = "0"

# B returns the project to the team; team rights/history remain available to both leads.
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-b-settings-return.html
second_return_csrf=$(csrf_from /tmp/personal-ownership-b-settings-return.html)
test -n "$second_return_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$second_return_csrf" --data-urlencode "owner_scope=team:$team_id" \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_team_id FROM projects WHERE id=$project_id")" = "$team_id"
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-team-after-b.html
grep -q 'Admin team history' /tmp/personal-ownership-team-after-b.html
grep -q 'Second team history' /tmp/personal-ownership-team-after-b.html
if grep -q 'Admin personal project root\|Second personal project root' /tmp/personal-ownership-team-after-b.html; then
  echo 'Personal history leaked back into team context.' >&2
  exit 1
fi

# Original owner A takes the project back from the team.
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-a-settings-return.html
admin_return_csrf=$(csrf_from /tmp/personal-ownership-a-settings-return.html)
test -n "$admin_return_csrf"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$admin_return_csrf" --data-urlencode 'owner_scope=personal' \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_user_id FROM projects WHERE id=$project_id")" = "$admin_id"
test "$(db "SELECT owner_team_id IS NULL FROM projects WHERE id=$project_id")" = "1"

curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-a-restored-project.html
restored_project_csrf=$(csrf_from /tmp/personal-ownership-a-restored-project.html)
test -n "$restored_project_csrf"
grep -q 'Admin personal project root edited' /tmp/personal-ownership-a-restored-project.html
grep -q 'Admin personal project reply' /tmp/personal-ownership-a-restored-project.html
grep -q '2 messages' /tmp/personal-ownership-a-restored-project.html
for marker in 'Second personal project root' 'Second personal project reply' 'Admin team history' 'Second team history'; do
  if grep -q "$marker" /tmp/personal-ownership-a-restored-project.html; then
    echo "Foreign history restored into A's project discussion: $marker" >&2
    exit 1
  fi
done
if grep -q '3 messages' /tmp/personal-ownership-a-restored-project.html; then
  echo 'Project comment counter included another owner history.' >&2
  exit 1
fi
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-a-restored-task.html
restored_task_csrf=$(csrf_from /tmp/personal-ownership-a-restored-task.html)
test -n "$restored_task_csrf"
grep -q 'Admin personal task root edited' /tmp/personal-ownership-a-restored-task.html
grep -q 'Admin personal task reply' /tmp/personal-ownership-a-restored-task.html
grep -q '2 messages' /tmp/personal-ownership-a-restored-task.html
if grep -q 'Second personal task' /tmp/personal-ownership-a-restored-task.html || grep -q '4 messages' /tmp/personal-ownership-a-restored-task.html; then
  echo 'Another owner task history leaked to restored original owner.' >&2
  exit 1
fi
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id" > /tmp/personal-ownership-a-restored-show.html
grep -q 'Admin personal project root edited' /tmp/personal-ownership-a-restored-show.html
if grep -q 'Second personal project root' /tmp/personal-ownership-a-restored-show.html; then
  echo 'Another owner history leaked into original owner overview.' >&2
  exit 1
fi

# A cannot mutate or reply to B's hidden personal comments.
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" --data-urlencode 'body=<p>Forged reply to B</p>' \
  "$BASE_URL/projects/$project_id/discussion/$b_root/reply")
test "$code" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE parent_comment_id=$b_root")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" --data-urlencode 'body=<p>Forged edit of B</p>' \
  "$BASE_URL/projects/$project_id/discussion/$b_root")
test "$code" = "302"
grep -q 'Second personal project root edited' < <(db "SELECT body_html FROM discussion_comments WHERE id=$b_root")
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" \
  "$BASE_URL/projects/$project_id/discussion/$b_root/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NULL FROM discussion_comments WHERE id=$b_root")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_task_csrf" --data-urlencode 'body=<p>Forged task reply to B</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$b_task_root/reply")
test "$code" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE parent_comment_id=$b_task_root")" = "1"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_task_csrf" --data-urlencode 'body=<p>Forged task edit of B</p>' \
  "$BASE_URL/tasks/$task_id/discussion/$b_task_root")
test "$code" = "302"
grep -q 'Second personal task root' < <(db "SELECT body_html FROM discussion_comments WHERE id=$b_task_root")
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_task_csrf" \
  "$BASE_URL/tasks/$task_id/discussion/$b_task_root/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NULL FROM discussion_comments WHERE id=$b_task_root")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$b_root AND visibility_user_id=$admin_id")" = "0"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$b_task_root AND visibility_user_id=$admin_id")" = "0"

# Original owner can again edit/delete own comments after history restoration.
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" \
  --data-urlencode 'body=<p>Admin personal project root restored edited</p>' \
  "$BASE_URL/projects/$project_id/discussion/$admin_root")
test "$code" = "302"
grep -q 'Admin personal project root restored edited' < <(db "SELECT body_html FROM discussion_comments WHERE id=$admin_root")
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" --data-urlencode 'body=<p>Admin temporary delete</p>' \
  "$BASE_URL/projects/$project_id/discussion")
test "$code" = "302"
admin_temp=$(db "SELECT id FROM discussion_comments WHERE project_id=$project_id AND body_html LIKE '%Admin temporary delete%' ORDER BY id DESC LIMIT 1")
test -n "$admin_temp"
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$restored_project_csrf" \
  "$BASE_URL/projects/$project_id/discussion/$admin_temp/delete")
test "$code" = "302"
test "$(db "SELECT deleted_at IS NOT NULL FROM discussion_comments WHERE id=$admin_temp")" = "1"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_root AND event_type='discussion.comment.updated' AND visibility_user_id=$admin_id")" = "2"
test "$(db "SELECT COUNT(*) FROM domain_events WHERE comment_id=$admin_temp AND event_type='discussion.comment.deleted' AND visibility_user_id=$admin_id")" = "1"

# Repeating the transfer cycle restores each owner's own history only.
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-cycle-admin-settings.html
cycle_admin_settings_csrf=$(csrf_from /tmp/personal-ownership-cycle-admin-settings.html)
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$cycle_admin_settings_csrf" --data-urlencode "owner_scope=team:$team_id" \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-cycle-b-settings.html
cycle_b_settings_csrf=$(csrf_from /tmp/personal-ownership-cycle-b-settings.html)
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$cycle_b_settings_csrf" --data-urlencode 'owner_scope=personal' \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_user_id FROM projects WHERE id=$project_id")" = "$second_id"
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-cycle-b-project.html
grep -q 'Second personal project root edited' /tmp/personal-ownership-cycle-b-project.html
if grep -q 'Admin personal project root restored edited' /tmp/personal-ownership-cycle-b-project.html; then
  echo 'Original owner history leaked on repeated ownership cycle.' >&2
  exit 1
fi
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-cycle-b-task.html
grep -q 'Second personal task root' /tmp/personal-ownership-cycle-b-task.html
grep -q '2 messages' /tmp/personal-ownership-cycle-b-task.html
if grep -q 'Admin personal task root restored edited' /tmp/personal-ownership-cycle-b-task.html; then
  echo 'Original owner task history leaked on repeated ownership cycle.' >&2
  exit 1
fi
curl --fail --silent --cookie "$SECOND_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-cycle-b-return-settings.html
cycle_b_return_csrf=$(csrf_from /tmp/personal-ownership-cycle-b-return-settings.html)
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$SECOND_COOKIES" \
  --data-urlencode "_csrf=$cycle_b_return_csrf" --data-urlencode "owner_scope=team:$team_id" \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-cycle-admin-return-settings.html
cycle_admin_return_csrf=$(csrf_from /tmp/personal-ownership-cycle-admin-return-settings.html)
code=$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$cycle_admin_return_csrf" --data-urlencode 'owner_scope=personal' \
  --data-urlencode 'name=Personal Ownership Project' \
  --data-urlencode 'description=Original ownership description' \
  --data-urlencode 'lifecycle_status=active' "$BASE_URL/projects/$project_id")
test "$code" = "302"
test "$(db "SELECT owner_user_id FROM projects WHERE id=$project_id")" = "$admin_id"
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/discussion" > /tmp/personal-ownership-cycle-a-project.html
grep -q 'Admin personal project root restored edited' /tmp/personal-ownership-cycle-a-project.html
if grep -q 'Second personal project root edited' /tmp/personal-ownership-cycle-a-project.html; then
  echo 'Second owner history leaked on repeated ownership cycle.' >&2
  exit 1
fi
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/tasks/$task_id/discussion" > /tmp/personal-ownership-cycle-a-task.html
grep -q 'Admin personal task root edited' /tmp/personal-ownership-cycle-a-task.html
grep -q '2 messages' /tmp/personal-ownership-cycle-a-task.html
if grep -q 'Second personal task root' /tmp/personal-ownership-cycle-a-task.html; then
  echo 'Second owner task history leaked on repeated ownership cycle.' >&2
  exit 1
fi

# Cleanup project, task and team through the owning UI.
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/tasks/$task_id/edit" > /tmp/personal-ownership-task-delete.html
task_delete_csrf=$(csrf_from /tmp/personal-ownership-task-delete.html)
test "$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$task_delete_csrf" "$BASE_URL/tasks/$task_id/delete")" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE task_id=$task_id")" = "0"
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/projects/$project_id/settings" > /tmp/personal-ownership-project-delete.html
project_delete_csrf=$(csrf_from /tmp/personal-ownership-project-delete.html)
test "$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$project_delete_csrf" "$BASE_URL/projects/$project_id/delete")" = "302"
test "$(db "SELECT COUNT(*) FROM discussion_comments WHERE project_id=$project_id")" = "0"
curl --fail --silent --cookie "$ADMIN_COOKIES" "$BASE_URL/teams/$team_id/settings" > /tmp/personal-ownership-team-delete.html
team_delete_csrf=$(csrf_from /tmp/personal-ownership-team-delete.html)
test "$(curl --silent -o /dev/null -w '%{http_code}' --cookie "$ADMIN_COOKIES" \
  --data-urlencode "_csrf=$team_delete_csrf" "$BASE_URL/teams/$team_id/delete")" = "302"
test "$(db "SELECT COUNT(*) FROM teams WHERE id=$team_id")" = "0"
echo 'Personal discussion ownership regression passed'
