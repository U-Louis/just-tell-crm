![lazy meat proxy](assets/logo-light.svg#gh-light-mode-only)![lazy meat proxy](assets/logo-dark.svg#gh-dark-mode-only)

# Just Tell CRM

A forms CRM you can also talk to. Pick an acting user from the session dropdown, create a contact, qualify it, and send the test email. Hold the talk button and the clip is transcribed by Whisper, then a Cursor agent whose only tools are the CRM carries out the instruction.

![The board, with the hold-to-talk button and the transcript Hello world.](docs/board.png)

The stack is one Laravel 12 application, Inertia v2, React 19, and TypeScript, on one origin with a session cookie. PostgreSQL is the application database (`pgsql`, database `just_tell_crm`). Product routes live in `routes/web.php`.

This app belongs to the [lazy meat proxy suite](https://github.com/U-Louis/lazy-meat-proxy-suite). The pages use the [Lazy meat proxy design system](https://github.com/U-Louis/Lazy-meat-proxy-design-system). Speech-to-text is [fast-whisper-api](https://github.com/U-Louis/fast-whisper-api).

## Architecture

```mermaid
flowchart LR
  Browser["Browser"] --> App["Laravel"]
  Design["Design system"] -.-> Browser
  Vite["Vite"] -.-> Browser
  App --> Postgres[(Postgres)]
  App -->|"clip"| Whisper["fast-whisper-api"]
  App --> Queue["Queue"]
  Queue --> Agent["LLM agent"]
  Agent -->|"CRM tools"| App
```

A form posts through Inertia to Laravel, which writes Postgres. Hold-to-talk posts the clip to `voice.store`. Laravel sends it to fast-whisper-api, then the queue starts a Cursor agent whose only tools are the CRM. That agent calls back into the same app.

## Run

Docker is required. PHP, Composer, and Node are not required on the host for this boot. The Whisper service is built from the sibling checkout [`../fast-whisper-api`](https://github.com/U-Louis/fast-whisper-api).

```bash
./init.sh
```

The script copies `.env.example` to `.env` when `.env` is missing, builds the app image, migrates, seeds, and starts Postgres, the PHP app, the queue worker, Vite, and Whisper. It prints `origin http://127.0.0.1:8000`. A second run migrates, seeds, and serves. The Postgres volume stays.

`./init.sh gpu` uses the CUDA Whisper image from `docker-compose.gpu.yml`.

Speech needs `CURSOR_API_KEY`, `WHISPER_TOKEN`, `WHISPER_KEYS`, and `VOICE_TOKEN` in `.env`. `CURSOR_API_KEY` stays on the server. Mail is Laravel's log mailer: the contact page shows the body `This is a test.` as plain text.

## Walk through

The seed users are Ada, Ben, and Cam. The seed products are Cable at unit price 10 and Lamp at unit price 5. Products are shared. A contact belongs to the acting user who created it. The kanban, the contact list, and the estimate list show that user's rows.

1. Open http://127.0.0.1:8000 and choose Ada (no need for auth).
2. Create a contact named Northwind (using your voice !). It appears in the column `new`.
3. Qualify it with `northwind@example.com` and company Northwind. The column becomes `qualified`.
4. Set Cable quantity to 2 and Lamp quantity to 1. The grand total is 25. Validate the estimate. The column becomes `estimate sent` and the page shows `This is a test.`
5. Choose Ben. Northwind is absent from the board, the contact list, and the estimate list.

Lists page 15 rows. Each list has a count of the whole scoped set, a CSV download, and a PDF on the detail page. Users and products can be created, updated, and deleted by any acting user. Opening another user's contact is a 404.

## Checks

```bash
docker compose exec app php artisan test
npx playwright test
docker compose exec app vendor/bin/pint --test
```

PHPUnit uses sqlite in memory. The running app uses Postgres. Playwright's journey is `e2e/scenario-1.spec.ts` against the origin above. Run it on the host, with that origin already up.

The app image needs PHP `mbstring`, `dom`, `pdo_pgsql`, and `pdo_sqlite`.

## Read next

- [`docs/constitution.md`](docs/constitution.md) — stack locks and the rules an edit has to keep
- [`docs/features.json`](docs/features.json) — the feature list
- [`docs/product-specs/`](docs/product-specs/) — scenario 1 and the later use cases
- [`docs/exec-plans/decisions.md`](docs/exec-plans/decisions.md) — proof-of-concept choices
- [`docs/progress.md`](docs/progress.md) — what each session passed
- [`AGENTS.md`](AGENTS.md) — boot, checks, and the rules that are easy to miss
