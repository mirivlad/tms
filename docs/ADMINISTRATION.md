[English](ADMINISTRATION.md) | [Русский](ADMINISTRATION.ru.md)

# Administration

## First administrator

Create the initial administrator from the application container:

```bash
php bin/create-admin.php admin admin@example.com
```

After sign-in, administration pages are available from the user/admin navigation.

## Users and registration

Public registration is controlled by `REGISTRATION_ENABLED`.

When registration is enabled, email verification links use `APP_URL`. With `REGISTRATION_AUTO_APPROVE_AFTER_EMAIL=true`, successful verification also approves the account. Set it to `false` when every new account must be approved under **Administration → Pending users**.

Administrators can create users directly, change role/active state, approve accounts, mark email as verified, resend verification, inspect user details and impersonate an account for troubleshooting. Do not use impersonation as a substitute for reproducing authorization bugs with a normal test account.

A user who is the sole Lead of any team cannot be disabled or deleted. Promote another team member to Lead first; this prevents a team from becoming permanently unmanaged through an administrative account operation.

## Metadata and custom fields

Statuses, task types, customers and custom fields are user-owned. A user's metadata does not become global merely because the user is an administrator.

Status administration supports ordering, a default status and a completion status. TMS protects status/type/customer ownership at both application and database boundaries.

Custom fields support text, textarea, select, money, checkbox and checkbox-list types. Changing options may prune values that are no longer valid.

## SMTP

Container builds install the exact versions from the committed Composer lock file and audit production dependencies before publishing an image. SMTP uses the maintained PHPMailer 7.x series.

Open **Administration → System notifications**. Configure host, port, TLS/SSL mode, credentials and sender identity, enable the transport, save and use **Send SMTP test email**.

The SMTP password is encrypted before storage. The encryption key is either the external `NOTIFICATION_SECRET` or the automatically generated key in `tms-secrets`.

## Telegram

Create a bot with BotFather, then configure its username and token under **Administration → System notifications**. Use **Test Telegram connection** before configuring delivery mode.

Choose one command-receiving mode:

- **Long polling (recommended):** TMS calls `getUpdates`; no inbound Telegram connection is required. The `telegram-poller` service removes an existing webhook when polling becomes active and persists its update offset in MariaDB.
- **Webhook:** requires a public HTTPS `APP_URL`. Configure/generate a webhook secret, select Webhook and press **Set Telegram webhook**.

If direct access to `api.telegram.org` is filtered, configure the separate Telegram proxy block. Supported proxy URL schemes are `http://`, `https://`, `socks5://` and `socks5h://`. The URL describes the **proxy protocol**, not the protocol used by Telegram. An HTTP proxy used to reach HTTPS Telegram endpoints is therefore written as `http://proxy:port`.

The Telegram proxy is used for connection tests, outgoing messages, webhook API calls and Long polling.

See [Notifications](notifications.md) for the user-linking flow and troubleshooting.

## Outbound webhooks

**Administration → Webhooks** manages deployment-wide subscriptions to domain events. Each subscription selects an endpoint and event types. TMS generates the signing secret, shows plaintext only at creation/rotation, and stores it encrypted with the same key mechanism used for system notification credentials.

The webhook worker sends JSON asynchronously, signs the exact body with HMAC-SHA256 over `timestamp.body`, records HTTP status/errors, and retries failures with backoff. Failed deliveries can be manually retried after the endpoint is fixed. See [Webhooks](webhooks.md) for the exact protocol, headers and verification procedure.

Docker/Portainer deployments must run the dedicated `webhook-worker`; native deployments should run `php bin/webhooks.php` on a short schedule.

## Backups and upgrades

Treat `tms-db`, `tms-attachments` and `tms-secrets` as one logical backup set. Read [Installation](INSTALLATION.md) before upgrades or restores.

## Password recovery

Browser recovery can use configured email and/or a linked Telegram account. A self-hosted administrator can always issue or apply a local reset from the container console. See [Account recovery](ACCOUNT_RECOVERY.md).

## Operational checks

Useful checks after a deployment change:

```bash
docker compose -f compose.portainer.yaml ps
docker compose -f compose.portainer.yaml logs --tail=100 app
docker compose -f compose.portainer.yaml logs --tail=100 notifier
docker compose -f compose.portainer.yaml logs --tail=100 webhook-worker
docker compose -f compose.portainer.yaml logs --tail=100 telegram-poller
```

Do not enable `APP_DEBUG` on an Internet-facing production instance except for a short, controlled troubleshooting window.

## AI integrations (MCP)

TMS provides a stateless Streamable HTTP MCP endpoint at APP_URL + /mcp. It supports protocol revisions 2025-03-26, 2025-06-18 and 2025-11-25, JSON responses, initialize, ping and tools. GET/DELETE return 405; there is no SSE stream or session state. OAuth discovery is available from 0.6.1; protocol 2026-07-28 and direct ChatGPT connection are not yet verified. Use a client that supports custom Bearer headers, or a trusted adapter; never expose a token to a public proxy.

Each account can manage expiring or permanent credentials under Profile → AI integrations (MCP). Creation requires the current password; the secret is displayed once. Read-only is the default. Read/write allows project, task and checklist changes with the user's existing personal/team permissions; it does not grant administrator access or task deletion. A separate read/write/delete scope enables permanent deletion. Existing tokens retain their scopes; tools/list returns 25, 61 or 75 tools depending on the scope. Clients must discover schemas rather than hardcode counts. Project writes require the personal owner or team lead; task moves remain restricted to the task author. Project and task mutation receipts use distinct target IDs. Credentials are stored as SHA-256 hashes, and disabled/unapproved accounts and revoked or expired credentials are rejected. Enter 0 days to create a permanent token; the default remains 30 days. Permanent tokens have a NULL expiry and remain valid until revoked or the account is disabled. Revoke unused tokens explicitly; password changes do not automatically revoke MCP tokens.

Operators can also manage credentials through the app container:

    docker compose exec app php bin/mcp-token.php issue USER Codex read 30
    docker compose exec app php bin/mcp-token.php issue USER Codex-write write 30
    docker compose exec app php bin/mcp-token.php issue USER Codex-permanent write 0
    docker compose exec app php bin/mcp-token.php issue USER ChatGPT delete 0
    docker compose exec app php bin/mcp-token.php list USER
    docker compose exec app php bin/mcp-token.php revoke USER ID

Use HTTPS with a trusted reverse proxy that forwards Authorization; do not log Authorization headers. Store secrets in the client's secret store, not configuration committed to Git, shell history or chat. Browser Origin requests are rejected on the machine endpoint. Apply normal proxy request-size and rate limits. No new service or port is necessary. Database migrations add mcp_tokens and mcp_mutations; both are part of the normal database backup.

Each mutation requires a unique request_key (1–128 ASCII letters/digits or _ . : -); reuse that exact key with identical arguments for retries. The server serializes mutations for each token, records the token ID, tool, argument hash, task ID and time, and commits the task changes, events and audit record together. Deletion requires explicit confirmed=true and exact task IDs (1–100 unique IDs for a batch). All selected tasks must be accessible or none are deleted. Task records, deletion events and the receipt are transactional; physical attachment cleanup runs after commit and is retried on replay of the original request key. Failed cleanup is logged and reported. Keys are scoped to each token; distinct keys may intentionally create identical tasks. Existing task activity and notification rules still apply.

For a smoke test, use an isolated database and two users, issue read/write, read-only and foreign credentials, then run tests/smoke/mcp.py with APP_URL, MCP_WRITE_TOKEN, MCP_READ_TOKEN and MCP_FOREIGN_TOKEN set. For full browser/team tests also set MCP_TEST_USER, MCP_TEST_PASSWORD, MCP_FOREIGN_USER and MCP_FOREIGN_PASSWORD for disposable test accounts.


In 0.5.4 generic MCP receipts also store reference IDs and updated task ID sets, not custom-field contents. Atomic updates lock tasks in ID order and roll back the entire operation on failure. Recurrence/reference deletion and custom-field type/option replacement require a deletion-enabled credential and explicit confirmed=true. Clients need nested JSON Schema support (anyOf, object, array) for custom field values and filters. OAuth is implemented in 0.6.1.


In 0.5.5 MCP supports teams, invitations, discussions, and task/project attachments. Existing tokens retain their scopes and discover new tools within those scopes. Invitations, invitation responses and role changes require explicit confirmation; deleting a team/member/invitation/comment/attachment requires deletion scope and confirmation. Invitation delivery runs after commit using the existing delivery service; replay does not send again. Delivery failures do not undo the invitation. Uploads accept base64 up to 128 KiB per call (or the lower configured limit); reads use chunks of up to 32 KiB. For larger files in 0.6.0, use resumable uploads. Existing size, extension and actual MIME validation applies. Files remain outside public; no storage paths or keys are returned. Attachment deletion cleans bytes after commit and retries cleanup on replay. Failed metadata writes remove staged files; abrupt process termination can leave an orphan as with normal uploads.


### MCP 0.6.0: user workflows and interoperability

There are 25 read tools, 61 read/write tools and 75 tools with deletion permission. Existing tool names and arguments remain compatible. Token scopes control which operations are offered and the user's ordinary permissions control object access. Existing tokens discover additional tools in their current scope; revoke and replace a token with a narrower scope if necessary.

The new mcp_attachment_uploads and mcp_attachment_chunks tables hold unfinished uploads. Limit four uploads per user, 24-hour lifetime. Cancellation, completion and deletion of the user or target remove staged data; recurring.php periodically prunes expired rows. Send 128 KiB chunks (except the final remainder); sequence, size, SHA-256, access and the existing attachment policy are checked before publication. Small one-call uploads still work. Abrupt termination between final file creation and database commit can still leave an orphan file; expiry cleanup does not remove published attachments.

Ownership transfer requires explicit confirmation and permissions on the source and destination. MCP only deletes empty projects with deletion scope and explicit confirmation; file cleanup retries on replay. Nonempty personal project deletion in the web UI remains a difference: explicitly move tasks first in MCP to avoid silently losing field values. Notification schedules/channel switches do not expose or replace destination addresses or links. Account credentials and administrative operations are intentionally excluded. OAuth is implemented in 0.6.1.


OAuth connections: [OAuth 0.6.1 guide](MCP_OAUTH.md).
