# Converse web chat over HTTP

No Converse frontend package is installed. A client reaches a bot's `web` connection through these routes:

- `POST /converse/{bot}/web` sends a message. It answers `202` with `threadId`, `runId`, and `offset`, or `409` when the thread is already answering or the message is a duplicate.
- `GET /converse/{bot}/web/{thread}/stream` streams the turn's events from `offset` as server-sent events.
- `POST /converse/{bot}/web/{thread}/runs/{run}/cancel` cancels a running turn.
- `Converse::chat($bot)` returns the payload a page renders, with the thread's newest messages and these URLs.

For a Vue or React page, install `@laravel/converse-vue` or `@laravel/converse-react`, then run `php artisan boost:update`.
