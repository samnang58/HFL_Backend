# Telegram customer tracking — staging acceptance

**Do not enable automatic deployment or the existing customer bot yet.** This is a coordinated backend + frontend change. Do not merge or deploy until both CI runs are green and reviewed. Existing customer links require re-verification. Never roll back to the former linking behavior while the webhook is exposed.

## Isolated test prerequisites

- Use a separate BotFather test bot (not the developer CI bot, not the existing customer bot).
- Use only synthetic accounts and packages in a separate MySQL database and separate storage volumes. Do not point the worker at the existing staging database.
- Store the bot token and random URL-safe webhook secret in protected runtime secrets, never Git or a screenshot. Disable other integrations. Set APP_DEBUG=false.
- Use a public HTTPS hostname with a valid certificate and proxy only the approved webhook POST route (/api/v1/telegram/webhook) and protect the test portal. A localhost URL, SSH tunnel to localhost, and private CA on localhost are not a Telegram-accessible public webhook. Do not relax existing staging IP restrictions.
- Build on CI instead of rebuilding on the small VPS. Keep rollback images and independently verified backups. Verify storage space before pulling images.

## Runtime checks (read-only, example existing server)

    sudo docker ps
    df -h /
    sudo docker exec hfl-backend php artisan route:list --path=telegram
    sudo docker exec hfl-backend php artisan hfl:queue-preflight
    sudo docker exec hfl-backend php -r 'echo extension_loaded("pcntl") ? "PCNTL available\n" : "PCNTL missing\n";'

These checks do not prove that the worker is live or that Telegram can access a webhook.

## Isolated deployment

Run migrations only against the isolated test database after checking its identity and backup. Configure QUEUE_CONNECTION=database, DB_QUEUE_RETRY_AFTER=90 (greater than worker timeout), CACHE_STORE=database, TELEGRAM_BOT_TOKEN, TELEGRAM_WEBHOOK_SECRET. Run a separate container using the same new backend image, runtime env, MySQL network and isolated volumes; its command is:

    php artisan queue:work database --queue=telegram-notifications --timeout=60 --tries=3 --sleep=3 --max-time=3600

Use restart unless-stopped, bounded container logs and a memory limit sized for the host after checking resource use. Do not consume other queues. Recreate this worker on each approved backend release. Do not start it on the old database.

Configure the test bot webhook with Telegram Bot API setWebhook (https URL, secret_token matching runtime secret, allowed_updates=["message"]). Inspect getWebhookInfo without printing secrets. Remove only the test bot webhook when done.

## Acceptance checklist

- An invalid webhook secret returns 401; valid secret accepts a private /start; group update is ignored.
- Portal login for two synthetic customers works; guest and staff cannot generate customer linking codes.
- Code expires in five minutes, is single use, and creating a new code invalidates prior code.
- A verified customer sees only their packages; another customer's tracking number returns no data. An unverified or inactive account sees no package data.
- Change a synthetic package status; authorized test recipient receives update. Check queue/failed_jobs and notification log counts without printing secrets or customer content. Verify retries and duplicate handling. Exactly-once delivery is not guaranteed across provider/network failures.
- Restart worker and backend; check readiness, worker logs, test tracking and another status update.
- No real customer is notified. Review opt-in, reset/relink procedure, backup restore, disk/CPU/RAM and HTTPS before any production activation.

After all checks pass, plan the production host with a public HTTPS domain, private database, isolated queue worker, monitored backups and coordinated release approval.
