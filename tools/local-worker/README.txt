WorkLook local batch operator
============================

Structured processing (deployed to MyDevil, 2026-12-03; runtime 42bed22)
-------------------------------------------------------------------------
The current worker makes ONE Codex research/adaptation invocation per pending job.
Code builds ai-input.json from extracted text with stable source IDs, selected
sources/preferences, one search tip per selected site and up to 12 other KB entries
(private prompts first, 4000 characters each, omissions/truncation flagged).
Older packages use bundled tips. An explicit null from the server disables a tip.
No PDF images, OCR, credentials or other users.
AI writes ai-result.json using the shared resources/local-work/result-v3.schema.json:
a common candidate baseline once, current vacancies and per-vacancy summary/skill/
experience/project changes. Source references replace repeated full quotes.
Code inherits unchanged records, keeps protected source fields, resolves references,
checks URLs/language/date/domain/strict mode, and generates all template wording.
This verifies provenance, not semantic truth; operator review remains required.

New local commands (no network, no model call, no email):
 python tools/local-worker/worklook.py prepare --root <private-workspace>
 python tools/local-worker/worklook.py assemble --root <private-workspace>
05-Prepare-cached.cmd prepares cached queued packages without contacting MyDevil.
04-Assemble-local.cmd turns ai-result.json into preview/cv-*.pdf, preview/result.html,
preview/email.html and preview/rendered-result.json; result.json is promoted only
after successful validation/rendering. Uses the same PHP assembler/PDF/Twig/email
components as the website; PHP CLI and installed Composer dependencies are needed.
Existing reviewed result.json is never replaced with a different draft implicitly.
Preview pages have no account/deletion/publication forms. They are private files.

01-Download.cmd prepares modern cached inputs, including old schema-2 packages.
02-Download-and-Codex.cmd downloads, invokes Codex once per new request and assembles automatically.
A saved ai-result.json with a matching receipt is assembled again without calling Codex.
If the receipt is missing or different, review the draft and run 04-Assemble-local.cmd
or archive it explicitly before requesting a fresh response.
The old pipeline.py remains available for legacy three-stage drafts/receipts.
Protocol-1/2 saved results and publication retries remain compatible on the new server.
A server manifest must advertise protocol 3 before a new result can be uploaded;
MyDevil now advertises support for protocols 1, 2 and 3. Older servers are still
blocked before POST. Publication remains an explicit reviewed operator action.
Deployment validation made no real inference, result publication or notification.

This is a manual transfer utility, not a daemon or a scheduled automation.
It uses the Python standard library and Windows DPAPI. No OpenAI API key is needed.

Initial setup on Windows, inside the repository:
 python tools/local-worker/worklook.py setup --origin https://rh-additional.usermd.net

Default private workspace: sibling directory JOBFIND/WorkLook-Local.
The setup creates an encrypted credential and prints only its SHA256 server setting.
Install that hash as LOCAL_WORKER_TOKEN_SHA256 in the host's private .env.local.
The operator token can export all explicitly submitted requests and publish reviewed
results. It cannot administer accounts, read arbitrary paths or modify the shared KB.
Rotate/revoke it by replacing/clearing the server hash. Keep all local data private.
Never copy .connection.json into a job folder, Git, a prompt or an email.

Daily workflow:
 01-Download.cmd: download pending PDF/prompt packages and reviewed shared KB.
 02-Download-and-Codex.cmd: do the same, then run Codex CLI sequentially.
 03-Publish-reviewed.cmd: synchronize deletion/status, ask for explicit review,
                        upload results and send the owner's notification.
 04-Assemble-local.cmd: validate AI JSON and build local PDF/page/email previews.
 05-Prepare-cached.cmd: prepare cached queued inputs offline.

For the manual desktop-app route, use 01-Download.cmd (sync) or 05-Prepare-cached.cmd
(offline), open WorkLook-Local in the Codex app and follow RUN_TODAY.md. AI reads
AI-TASK.md, ai-input.json and ai-result.schema.json, writes ai-result.json, then the
operator/authorized chat runs 04-Assemble-local.cmd. Review the generated page,
PDFs, inferences, language and original vacancy links. Code creates result.json;
do not have AI write the final PDF, page, email or free-form CV text.
03-Publish-reviewed.cmd additionally requires a matching assembly receipt for the
exact protocol-3 document and a server manifest advertising support. Publication
may send email, so it remains separate from local assembly and review.
Do not confuse Windows launchers with commands to paste into a chat. Setup pins
Python and, when available, WORKLOOK_PHP_BINARY for Explorer launches.

The CLI button enforces forced_login_method=chatgpt and removes API key environment
variables. Legacy protocol-2 processing used three serial Codex invocations: 01-Intake.md produced
01-profile.json; 02-Search.md produced 02-vacancies.json; 03-Adapt.md produced
result.json. Only the search invocation enables live web search. The source text
and URL annotations are used; photos, images and OCR are excluded.
Each stage has its own JSON schema, log and input/output hash receipt in
pipeline-state.json. Limits/errors preserve completed stages and isolate incomplete
output. A retry reuses valid stages; changing inputs invalidates dependent stages.
Search is refreshed if resumed on another processing day. Result language follows
the CV unless explicitly selected, independently of the interface language.
Candidate links are classified and named; source coverage and explicit adaptation
notes accompany each match. Enhanced-mode inferences need customer confirmation.
It needs an installed, signed-in Codex CLI
on PATH or at the executable location saved during setup. Launchers pin the local
Python executable so they also work when double-clicked from Explorer. It consumes
the operator's subscription allowance only when clicked.
CLI flags are based on the installed integration and official configuration reference:
https://developers.openai.com/codex/config-reference/
Real inference is deliberately not run
by installation or tests. Job folders keep private logs. A failed/limited run
stops the batch, retains finished outputs, and names partial output
result.incomplete.json. No background timer or paid API fallback is configured.

Downloads verify PDF SHA256 and preserve draft result.json files across syncs.
Private prompts accompany only their owner's package; KB/shared.json contains
only published, reviewed shared entries. Source PDF filenames never control paths.
Deleted server request folders are removed on the next sync; unrelated operator
files are preserved. Local copies can persist until the operator syncs again.
An offline computer cannot receive a deletion immediately.

Publishing is idempotent: an existing completed result cannot be overwritten.
The reviewed JSON is transferred as raw document bytes (application/octet-stream,
fixed result.json filename). The deployed endpoint parses the same JSON and retains
all token, operator-review, source-hash, size and content checks. This handles a
hosting false positive observed with legitimate CV text in application/json bodies.
No hosting protection or account permission is changed. Older reviewed result.json
files remain compatible and do not need to be regenerated.
Failed email remains pending; repeat the publish command to retry. SMTP cannot
provide a strict exactly-once guarantee if the process fails immediately after
acceptance but before the database records delivery. Normal repeated uploads
are deduplicated. Emails contain a login-protected result link, never CV attachments.
Prepared PDFs are rendered by the website with bundled Zakon fonts and are owner-only.

Before public service operation, verify the controller identity/contact notice,
hosting/provider data arrangements, OpenAI account data controls and actual backup
retention. The checkbox acknowledges the service processing notice; it is not
blanket marketing consent. It does not by itself establish full GDPR compliance.
