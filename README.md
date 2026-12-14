# WorkLook

**AI-assisted job search for Poland and Ukraine, with relevance scoring and fact-grounded PDF CVs.**

WorkLook brings your CV, job preferences and relevant vacancies into one private
workspace. The default MVP queues requests for operator-triggered local processing
with Codex, then publishes reviewed matches and tailored PDF CVs to the account.
An API-based bounded agent remains available as an alternative configuration.
Confirmed facts remain grounded in the source CV. An optional enhanced local mode
adds cautious adjacent-skill inferences with an explicit customer-facing change
report and confirmation warning. Users review claims and control applications.

## Features

- On-demand searches queued for operator-triggered local processing.
- SOLID.Jobs JSON API and DOU/Djinni RSS integrations.
- Match scores, relevant experience and missing-requirement explanations.
- Private PDF CVs built from source-grounded structured data.
- Vacancy statuses: New, Reviewed, Applied and Skipped.
- Email-verified accounts and Ukrainian, Polish and English interfaces.
- The optional API flow provides one free AI search per verified account; payments are not implemented.
- A singleton administrator, private traffic statistics and searchable activity logs.
- Private database-backed text-PDF intake, privacy acknowledgement and saved search requests.
- Operator-triggered local downloads, optional Codex CLI processing and reviewed result uploads.
- One AI pass for CV/link analysis, selected-site vacancy research and structured CV adaptation; code validates and renders the results.
- Eight selectable job sites, per-site coverage reports and an output language separate from the interface language.
- Strict/enhanced adaptation settings with a conclusion and disclosed inferences above each vacancy.
- Account results, owner-only PDF CVs and branded email notifications.
- Branded CV layouts with embedded Zakon Text, shared colors, preserved clickable candidate links and a subtle "Powered by WorkLook" footer.
- Reviewed search knowledge and private saved prompts, accessible to the search agent.

There is no autonomous search schedule or automatic application submission.
Demo search and fabricated offers have been removed.

## Stack

| Layer | Technology |
| --- | --- |
| Application | PHP 8.2+, Symfony 7.4 LTS |
| Interface | Twig, Symfony UX Turbo/Stimulus, AssetMapper |
| Database | PostgreSQL, Doctrine ORM and migrations |
| Queue | Symfony Messenger with Doctrine transport |
| AI | Operator-triggered Codex processing; optional Responses API agent |
| PDF | Dompdf with locally hosted Zakon Text fonts |
| Hosting | MyDevil MD2, FreeBSD, native PHP and cron |

No Angular application, Node build or separate frontend server is required.

## Local setup

The owner chose **one shared WorkLook PostgreSQL database on MyDevil** for this
development pet project. Local access uses an SSH tunnel. A separate development
database is not required; automated tests use isolated, disposable SQLite fixtures.

Install Composer and PHP 8.2+ with the extensions required by composer.json,
including PostgreSQL support and SQLite support for tests. The existing Windows
executable is C:\Php82\php.exe; the host uses PHP 8.4. MySQL Workbench is an
administration client, not a PostgreSQL server.

From the repository root:

~~~sh
composer install
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
~~~

Store the generated secret and connection settings in the ignored .env.local.
See .env.prod.example and [deployment notes](docs/mydevil-deployment.txt) for hosted
configuration and the database tunnel. On a new installation:

~~~sh
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:user:create your@email.example
~~~

The CLI reads the password without displaying it and creates a trusted, verified
account. Public registration at /register requires configured SMTP; see
[email registration](docs/email-registration.txt).

Start the local server:

~~~sh
php -S 127.0.0.1:8000 -t public tools/router.php
~~~

Open [localhost:8000](http://127.0.0.1:8000/). With `LOCAL_BATCH_ENABLED=1`, requests
are processed using the [local operator utility](tools/local-worker/README.txt).
Downloads, AI processing, offline assembly and reviewed publication are separate
actions. Downloading and assembling cached files do not call AI or send mail.

Only the optional API flow (`LOCAL_BATCH_ENABLED=0`) uses a Messenger search worker.
When the hosted worker is not handling the shared queue, run one in another terminal:

~~~sh
php bin/console messenger:consume async --time-limit=3600 --memory-limit=128M --no-interaction
~~~

Avoid accidentally starting a duplicate hosted-queue worker. Restart workers after
code or environment changes. The command exits after an hour once the current
message finishes; Ctrl+C stops it sooner. Without a worker, a search stays queued.

Existing demo credentials are in the ignored var/deploy/mydevil-demo-access.txt.
The older var/local-access.txt may be obsolete. Credentials, databases, logs and
local environment files stay outside Git.

## Optional API agent

The default local flow uses Codex authenticated through the operator's ChatGPT
account and does not require an OpenAI API key. See
[local processing](docs/local-processing.txt) for setup, review and transfer.
To configure the separate API flow:

~~~dotenv
OPENAI_API_KEY=your_private_api_key
OPENAI_MODEL=your_available_model
~~~

Restart the worker and complete your profile with truthful experience, preferences
and search terms. Model access depends on your API account and environment settings.
Keep API keys out of web forms, chats and commits.

The API receives the search request, preferences, headline, canonical facts and
relevant vacancy descriptions. get_my_profile excludes separate name/contact fields;
personal details entered into facts or requests will still be sent. Requests use
store=false; this does not promise the absence of all provider-side logs.

Without an API key, the API flow preserves the free allowance. This does not
disable operator-assisted requests in the default local flow.

## API search limits

A run allows at most 12 model calls, 24 tool calls and 4 searches, with a cumulative
60,000-token budget and an approximately 300-second limit checked between steps.
A final call may exceed those token/time boundaries; this is not a monetary cap.
Output is capped at 3,500 tokens per response; model HTTP timeout is 60 seconds.

Cancellation is checked between calls, so an in-flight request may finish. Queued
cancellations also need a worker. Completed messages are not rerun on redelivery,
and paid calls have no automatic retry. A crash can leave a run marked running;
automatic crash recovery is not implemented.

The free allowance is enforced in PostgreSQL. Reservation, run creation and queue
dispatch share one transaction. Failure/cancellation before the first model attempt
releases only that reservation. An attempted model call consumes the free search.
The administrative live-AI switch does not grant extra searches. Future payments
need a separate entitlement ledger, not a reset of the trial pointer.

## Job sources

The local flow offers eight selectable sites: SOLID.Jobs, DOU, Djinni, Just Join IT,
No Fluff Jobs, Pracuj.pl, Work.ua and robota.ua. The result reports which sources
were checked or unavailable. These selections do not imply native API adapters.
The optional API agent uses the three adapters below:

| Source | Access | Current scope |
| --- | --- | --- |
| SOLID.Jobs | Public JSON API | Descriptions and structured salary/contract fields |
| DOU | Public RSS | Recent vacancy window; incomplete structured metadata |
| Djinni | Public RSS | Recent vacancy window; incomplete structured metadata |

Adapters return up to 10 jobs per request. SOLID supports pages 0–2; RSS supports
page 0 only. HTTPS requests use an allowlist, a one-hour cache, a 3 MB response cap
and a 25-second timeout, without redirects or unlimited retries. HTTP 429 and schema
changes surface errors rather than triggering protection bypasses.

RSS is not a complete archive and does not establish eligibility to work from Poland.
Unknown fields remain unknown. Job details use already fetched data without parsing
HTML pages. CV generation is blocked for summary-only jobs. SOLID currently treats
an inline description of at least 300 characters as complete; that heuristic still
needs broader validation.

The other selectable sites have no native API adapter. See
[source research](docs/research/02-job-sources.txt).
Manual diagnostics perform live GET requests without database writes:

~~~sh
php bin/console app:sources:check solidjobs PHP
php bin/console app:sources:check dou PHP
php bin/console app:sources:check djinni PHP
~~~

## CV integrity and languages

The default local flow assigns stable references to the uploaded CV text. AI
returns one structured candidate baseline and per-vacancy changes; PHP validates
the references, preserves source identity/employers/dates and renders the shared
branded template. Enhanced mode discloses adjacent-skill assumptions for review.
Source references do not prove that a paraphrase or assumption is true.

The optional API flow uses a manually confirmed profile with one fact per line.
Its model selects and orders known fact IDs, and PDFs copy those facts verbatim.

Text-based PDF import stores a private draft and supports a manual AI prompt/JSON
workflow with source-excerpt validation and explicit profile confirmation. OCR is
not supported. Local results and adapted CVs use the selected output language,
independently of the interface. Cover letters, geocoding and commute estimates
are not implemented. Match scores, explanations and CV claims require human review.

The interface supports **UA / PL / EN**. Ukrainian uses internal locale uk and is the
default. A validated browser cookie stores the choice for a year. Translations live
in translations/messages.{uk,pl,en}.yaml; new messages need all three translations.
Language changes use CSRF-protected POST and redirect only to known local pages.
Each run saves ui_locale in its snapshot; saved explanations and source text do not
change when the interface language changes. CV facts are never passed to Translator.

Zakon Text is served locally in four styles and embedded in PDFs. No font CDN is
used. The PDF font cache at var/pdf-fonts/ must be writable. See the original
[font provenance and checksums](assets/fonts/zakon/NOTICE.txt).

## Security

Password hashing, email verification, login throttling, CSRF and server-side owner
checks protect private runs, results and PDFs. The public job catalog is shared;
personal records belong to a user. PDFs disable remote fetch, JavaScript and PHP.
Twig escapes model explanations. CSP permits the exact pinned Turbo progress CSS
hash while keeping arbitrary inline styles blocked.

Job descriptions are untrusted data, not agent instructions. The server constrains
tools, URLs and ownership. Progress shows actions/errors, not hidden reasoning.
SQL logging is disabled; workers do not log prompts or API keys.

Private files and backups stay outside public/. Database contents and snapshots
are not application-encrypted. Applications sharing an OS account can read each
other's files; stronger isolation needs separate accounts or hosts. These controls
are not an independent security audit.

## Validation

~~~sh
php vendor/phpunit/phpunit/phpunit
php bin/console lint:container --env=test
php bin/console lint:twig templates --env=test
php bin/console lint:yaml config translations
php bin/console doctrine:schema:validate --env=test
python -m unittest discover -s tools/local-worker -p 'test_*.py'
composer validate --strict --no-check-publish
composer audit --locked
~~~

The PHP suite covers the application; the Python suite covers local transfer,
legacy pipeline compatibility and structured assembly, including Windows credential encryption. Tests guard the disposable
database name before rebuilding its schema and mock external API calls. Coverage
includes ownership, CSRF, login, escaping, PDFs, immutable facts, sources/XXE,
verification/expiry/token reuse/throttling, SMTP failures, quotas, queue rollback,
idempotency, the agent tool loop and the pinned Turbo stylesheet hash.
Administrator coverage includes the singleton identity, route authorization,
cross-user inspection, CSRF, audit rollback, secret-free activity records, retention
and the additive SQLite/PostgreSQL migration SQL.
Live source checks are manual diagnostics, not a required part of every test run.

## Deployment and documentation

WorkLook runs natively on MyDevil: PHP with public/ as the only document root,
PostgreSQL, a lock-protected cron worker and private shared configuration. Git
archives travel over SFTP/SSH into a new release, which is checked before switching
current. Docker is optional locally and is not a hosting requirement.

| Document | Contents |
| --- | --- |
| [Architecture](docs/architecture.txt) | Agent flow, tools, entities and implementation boundaries |
| [December review](docs/code-review-2026-12-14.txt) | Security updates, focused fixes, copy review and remaining limits |
| [Deployment](docs/mydevil-deployment.txt) | Verified release, workers, backups and host operations |
| [Email registration](docs/email-registration.txt) | Confirmation flow, SMTP and safeguards |
| [Administration](docs/administration.txt) | Owner account, traffic statistics, activity audit, GeoIP and retention |
| [Local processing](docs/local-processing.txt) | Manual daily transfer, private PDFs, reviewed results and notifications |
| [Resume intake and knowledge](docs/resume-and-knowledge.txt) | Text PDF import, manual AI review, shared KB and private prompts |
| [Hosting](docs/hosting.txt) | Multiple runtimes, domains and process management |
| [Specification](docs/specification.txt) | Original goals and later product decisions |
| [Research](docs/research/00-README.txt) | API/RSS findings, contracts, requests and dated evidence |

Administrator CV notifications are deployed: an unread inbox/bell, protected
request/CV links and a retryable branded email outbox for new submissions.
The counter refreshes every 30 seconds; the WorkLook email job runs every minute.
See [administration](docs/administration.txt).

Verified hosted runtime: **b6bf8b8**, deployed 2026-12-04. Structured protocol 3
moves CV/page/email assembly into code and uses one Codex research/adaptation
invocation per request. The worker creates offline PDF/result/email previews from
ai-result.json, and the server advertises support for protocols 1, 2 and 3.
Previously reviewed results remain compatible. Audited administrator impersonation
and return are active; the separate admin profile editor has been removed.

Native PHP 8.4.28 validation, synthetic structured/legacy PDF generation, HTTPS
account/admin pages, transfer authentication and demo-account impersonation passed.
A pre-migration PostgreSQL backup was created. Account/request/result hashes and
existing data were preserved. One additive notification table and one WorkLook
cron job were added; configuration and all other cron entries were preserved.
Native outbox validation used a null mail transport and rolled back synthetic rows.
No real model call, result publication or SMTP test email was made. Temporary SSH
access was revoked and fresh key-only login denied. See [local processing](docs/local-processing.txt)
and [deployment](docs/mydevil-deployment.txt) for details.
Older text-only drafts still require a reupload to retain the original PDF and
acknowledge the current processing notice.

An explicit test reset is available after stopping the WorkLook worker:

~~~sh
php84 bin/console app:reset-test-data --keep-user=demo@worklook.local --confirm=RESET_WORKLOOK_TEST_DATA --env=prod
~~~

It deletes other WorkLook users and clears profiles, jobs, matches, runs and queue
messages. It preserves the chosen login/password, verifies/enables the account and
restores one free search. Bot databases are unaffected. Git restores code; deleted
database contents require a separate backup. Once a separate administrator exists,
the reset refuses to delete that administrator.
