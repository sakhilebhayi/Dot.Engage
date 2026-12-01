# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Engage)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run on Dot.Engage on 2026-12-01.
Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs.
Every finding here was measured afresh on this repository.

**What was audited:** `main` at `1451d50` (2026-11-27). `gh repo view` confirms `main` is the default branch.
- The last deploy run (46033985618, 2026-11-27) shipped `1451d50`. Its final step, the outside probe of the app folder, went red; see O-06.
- Live site: `https://engage.infodot.co.za`. Deploys are manual (`deploy.yml`, `workflow_dispatch`), so merging does not deploy.

**Method:**
- Four read-only code audits in parallel:
  - sealed signing integrity;
  - engagement and meeting access control, guests and POPIA;
  - email, notifications, queue and scheduler;
  - operations, performance, code quality and CI.
- Findings that could be reproduced were reproduced with throwaway PHPUnit probes against an in-memory copy (14 probes; all reproduced what they claim).
- Tooling: the full PHPUnit suite, Pint, PHPStan, `composer audit`, `composer validate`, `npm audit`, the frontend build, `dot:cron-status`, `event:list`.
- A rendered pass on a local copy seeded with `EngageDemoSeeder`: the repository's own sweep (`tests/e2e/engagement/qa.e2e.mjs`). It runs axe (WCAG 2 A/AA plus best practice), checks for horizontal overflow and console errors, over 21 pages at 390, 768 and 1440 px in light and dark: 105 page states. The design detector from the Impeccable skill ran over `resources/views` and `resources/css`.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO sign-in path, exposure probes.
- Every High and the Critical were re-checked against the code, a probe, or the live site.

Nothing in production was changed and no real data was touched. The repository is public, so exploit detail and the probe tests are kept
out of it, in the owner's private folder `~/Dot/engage-audit-private/`. Findings below say what is wrong and what fixes it, not how to abuse it.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 158 PHP files in `app/`. 18 Engage services, 11 Engage controllers, 28 models. Hand-written PDF stack in `app/Services/Pdf` (parser 831 lines, stamper 462). Meeting client `resources/js/meeting/room.js` 1,215 lines. 63 test files under `tests/Feature` and `tests/Unit`, plus `packages/` tests | file counts |
| PHP tests | **739 tests: 731 pass, 8 skipped**, 10,736 assertions, 2 min 20 s on in-memory SQLite. Needs more than PHP's default 128 MB: at 128 MB the suite dies part-way (memory exhausted), so a local `php artisan test` looks broken | `phpunit -d memory_limit=1G` |
| Static analysis | **331 PHPStan level-5 errors**, no baseline. The CI header says 84; that figure is out of date. PHPStan is informational only | `phpstan analyse` |
| Style | Pint passes | `pint --test` |
| Dependencies | `composer audit`: **15 advisories in 7 packages**: symfony http-foundation ×5, routing ×3, http-kernel ×2, mailer ×2, mime (medium, email header injection), yaml, laravel/framework (low). `composer validate` passes. `npm audit`: 0 | `composer audit`, `npm audit` |
| Frontend build | Succeeds; the manifest check passes | `npm run build` |
| Live headers | CSP enforced, but `script-src` allows `'unsafe-inline' 'unsafe-eval'` and `connect-src` allows `ws:` (any host, plaintext). HSTS 180 days. nosniff, `X-Frame-Options: SAMEORIGIN`, Referrer-Policy, Permissions-Policy. Cookies secure, httponly, `samesite=lax` | `curl -I` |
| Live environment | The `ws:` in the live CSP is only added when `app()->isLocal()` (`SecurityHeaders.php:71`), so **production runs with `APP_ENV=local`**. `APP_DEBUG` is off (a bad method gets a plain 405) | live header + code |
| Live sign-in | `/login` 302 to `/sso/login`. `/up` 200. `/up/scheduler` 200 with scheduler and queue heartbeats a few seconds old. `/guardian/health` 401 without the token | `curl` |
| Live exposure | `/.env`, `/.git/config`, `/storage/logs/laravel.log` 403 (host page). From outside, `/engage/.env`, `/engage/database/database.sqlite` and `/engage/storage/logs/laravel.log` return 403 and `/engage/composer.json` 404. `/.well-known/security.txt` and `/security.txt` **404** | `curl` (status and type only) |
| Scheduler in production | Essential-only (owner order, 2026-11-27). `dot:cron-status`: only `scheduler-heartbeat` and `queue-heartbeat` run. **Paused: signing reminders and expiry, engagement expiry warnings, finishing of signed agreements that failed first time, meeting clean-up, the nightly audit-chain check**, the team report, the dependency scan and the SQLite copy. The queue worker has its own crontab line, so queued mail still goes out | `dot:cron-status`, `config/dot_cron.php` |
| Backups | InfoDot's `dot-backup` tool runs nightly at 02:40 for every app on the host (encrypted; it includes `storage/app` uploads), confirmed for the fleet on 2026-12-01 during the Dot.Design run. The Dot.Engage key has not been confirmed (run `backups.yml mode=inventory` before the first EA deploy). **There is no off-host copy.** The app's own `BackupSqliteDatabase` is paused and writes to the same host anyway | `InfoDot/.github/workflows/backups.yml`, `tools/backup-host.sh` |
| Accessibility (axe) | **101 of 105 page states clean.** The four failures are one rule on two public pages in dark mode (`aria-prohibited-attr`: an `aria-label` on a plain `span` wordmark). No horizontal overflow and no console errors anywhere. **Not swept:** the guest join and code pages, the signer's signing page and the meeting room | `qa.e2e.mjs` |
| Design detector | 0 slop findings in Engage views. Flagged: side-stripe borders (4, used for the margin leader lines and the mail theme: intentional), Roboto (owner rule R-52: intentional), 47 advisory colour literals outside DESIGN.md, mostly in the vendor mail theme | `impeccable detect` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **5.0** | Strong foundations, verified by probe and code read:<br>• SHA-256 hash-chained audit trail that the database refuses to update or delete;<br>• Ed25519-sealed evidence;<br>• original-document hash checked at send and before stamping;<br>• hashed 64-character links plus a hashed one-time code;<br>• every engagement handler checks access, and nested records are checked against the engagement.<br>Points lost on:<br>• one **Critical** (D-01: a member deleting their own account destroys the business's signed agreements);<br>• five **High**: S-01 a stale draft can send a superseded version for signature, bypassing approval; S-02 the public verify page trusts a key stored in the same row it checks; S-03 a removed party can be let back in by a reminder; S-04 `APP_ENV=local` in production widens the CSP; S-05 15 dependency advisories;<br>• Mediums on brute-force limits, guest roles and declines, removed meeting attendees, the seal key, timestamping and retention |
| Functional correctness and regression stability | 15% | **6.0** | 731 tests pass, idempotent finalising with an atomic lease, serialised signing under `IMMEDIATE` transactions.<br>Points lost on:<br>• F-01: a signed-in person from another business, invited as a party (a case the routes explicitly support), sees no documents, and five actions answer 500;<br>• F-02: with the scheduler essential-only, deadlines are never enforced, reminders never go out, and a signed agreement whose first finishing attempt failed is never finished;<br>• E-02: links in emails to outside parties lead to a bare 403;<br>• race windows in field saving and expiry |
| UX/UI quality and usability | 15% | **7.0** (partially verified) | "The Margin" design is coherent and calm at 390, 768 and 1440 px in both themes: the stage rail, the state headline and the document view read clearly, with no overflow.<br>Points lost on:<br>• dead ends for outside parties (E-02) and no sign-out for guests (U-02);<br>• the desk repeats "You are clear." twice on one screen (U-03);<br>• queued mail reported as "sent" (E-04);<br>• the guest, signing and meeting screens were not rendered in this pass |
| Accessibility | 10% | **7.0** (partially verified) | 101 of 105 states clean in axe, tap targets 44 px on public pages (R-52), labelled tray items.<br>Points lost on:<br>• A-01, a serious axe rule on two public pages in dark mode;<br>• A-02, no accessibility gate in CI (the sweep exists but is manual);<br>• A-03, the guest join, signing and meeting screens have never been swept, and no keyboard or screen-reader pass is recorded |
| Email and notification reliability | 10% | **4.0** | One audited notice class, never carrying document text; chat-style notices throttled; reminders capped; finalisation retried with backoff.<br>But:<br>• the scheduled mail (signing reminders, expiry warnings, expiry notices) is paused in production (F-02);<br>• E-01: the reminder path itself is a security bug (S-03), so it cannot simply be switched back on;<br>• E-02: outside parties get links that do not open;<br>• E-03: each new email to an outside party kills the links in the earlier ones;<br>• E-04: queued counts as "sent", and failed sends reach nobody;<br>• E-05: no security emails at all (password, two-factor, email change, new sign-in);<br>• whether the host's mailer is SMTP is unverified (O-08) |
| Performance and scalability | 10% | **5.5** | SQLite is tuned (WAL, busy timeout 5 s, synchronous NORMAL, `IMMEDIATE`); PDF work runs in queued jobs, not page requests; rate limits on every meeting endpoint.<br>But:<br>• P-01: the meeting room polls every 1–2.5 s and each poll makes about four writes to the single SQLite file (attendee touch, stale sweep, database session, database-cache rate limiter);<br>• P-02: the desk has N+1 and unbounded queries;<br>• P-03: missing indexes;<br>• nothing has been measured under load on SQLite, which is what production runs |
| Code quality and architecture | 10% | **6.0** | Clear service layer (`EngagementAccess`, `SigningService`, `EnvelopeFinaliser`, `AuditTrail`), 29 transaction sites, synced shared copies verified by checksum.<br>Points lost on:<br>• Q-01, 331 PHPStan errors with no baseline, concentrated in the signing code;<br>• Q-02, a hand-written PDF parser fed user uploads with no malformed-input tests;<br>• Q-03, dead weight (media library, legacy contract models, a second chat module still polling);<br>• Q-04, the test suite does not run at PHP's default memory |
| Infrastructure and operational reliability | 10% | **5.0** | Deploy engineering is strong: manual and confirm-gated, CI-gated, maintenance mode with a stay-down trap, atomic asset swap, crontab written under a lock with read-back, a database-aware `/up`, scheduler and queue heartbeats with a 15-minute watchdog, Guardian.<br>Points lost on:<br>• O-01 `APP_ENV=local` in production;<br>• O-02 no off-host backup;<br>• O-03 the deploy is not pinned to the tested commit;<br>• O-04 the rollback archive copies the live SQLite file before maintenance mode;<br>• O-05 no `security.txt` or `SECURITY.md`;<br>• O-06 every deploy ends red on a false positive, so a real red would be missed |
| **Weighted total** | 100% | **5.7 / 10** | 1.00 + 0.90 + 1.05 + 0.70 + 0.40 + 0.55 + 0.60 + 0.50 |

**Gate: failed.** D-01 is a Critical data-integrity risk. Under the brief, no overall score stands while it is open. It is the first item in EA-1.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built.
  - Here the `essential` list is empty, and that is **not correct**: `engage:housekeeping` sends signing reminders, expiry warnings and expiry notices, and `engage:finalise-pending` is the only recovery that produces and emails a signed agreement whose first finishing attempt failed. Both are mail-sending jobs under the owner's own rule. They are scored as F-02.
  - `engage:meetings-clean` and `engage:verify-audit` send no mail. Keeping them is an owner decision (see section 6).
  - The queue worker has its own crontab line, outside `schedule:run`, so the order does not stop queued mail.
- **Backups:** the app's own nightly copy is paused; InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS, host `.env` or a decision.
Detail and reproduction for the security findings: `~/Dot/engage-audit-private/SECURITY_DETAILS.md` and `probes/`.

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | **Critical** | Deleting a member's account (self-service, Jetstream account deletion is on) hard-deletes, through a database cascade that bypasses soft deletes, every engagement that member created, including **completed, signed agreements**, their envelopes, participants and audit chain. The retention guard covers only teams the user owns. The privacy policy promises seven-year retention of signed agreements. Files are left orphaned on disk | `2026_11_07_100000_create_engagements_tables.php:18` (`cascadeOnDelete`); `Actions/Jetstream/DeleteUser.php`; `resources/markdown/policy.md:42`; probe reproduced |
| S-01 | **High** | A signing request prepared on one version can still be sent after a newer version was uploaded and approved: parties then sign the superseded version while the approval sits on the newer one, and the signed copy becomes the current version. Readiness checks the current version; sending uses the draft's version | `SigningService.php:80-83,193-201`; `SigningReadiness.php:21,44-48`; probe reproduced |
| S-02 | **High** | The public verify page checks the evidence seal against the public key stored on the same database row, not against the platform's key. A seal therefore proves nothing beyond the database's own integrity. Related: a file's hash is matched against columns the seal does not cover (S-07) | `VerifyController.php:57`; `verify/show.blade.php:34`; probe reproduced |
| S-03 | **High** | A removed outside party is silently reinstated whenever the system mints them a new link: reminders, a sequential signing turn, a meeting invitation, completion. Minting a link clears the revocation, and the signing paths never check that the participant is still active | `ParticipantAccess.php:32`; `SigningService.php:217,248,449,523`; `EngagementService.php:143` |
| S-04 | **High** | Production runs with `APP_ENV=local`. Visible effect: the CSP adds `connect-src ws:` (any host, unencrypted). Anything else that branches on the environment is also wrong; log level is likely debug. The deploy only warns (**Owner**: host `.env`; code: make the deploy refuse it) | live CSP; `SecurityHeaders.php:71`; `deploy.yml:301` |
| S-05 | **High** | 15 published advisories in 7 locked packages, including symfony/mime email header injection (medium) and trusted-proxy and host-generation issues in http-foundation, http-kernel and routing. Audit is informational in CI | `composer audit` |
| S-06 | Medium | The one-time code's attempt counter resets on every resend, and the check and increment are not atomic, so a person holding a forwarded link gets unlimited guesses over the link's 14-day life | `ParticipantAccess.php:106-111,124-131` |
| S-07 | Medium | Verify matches an uploaded file's hash against database columns rather than the sealed evidence values, and does not check the audit chain, the stored file or the timestamp token | `VerifyController.php:32-46`; probe reproduced |
| S-08 | Medium | Signing fields can be replaced after the request was sent: the draft check uses the model read at the start of the request, with no lock or re-check | `SigningService.php:123-164`; probe reproduced |
| S-09 | Medium | The seal key falls back to one derived from `APP_KEY`, so rotating `APP_KEY` would make every earlier seal fail and leaking it compromises the seal. No key versioning (**Owner**: `ENGAGE_SEAL_SEED`, see section 6 before changing anything) | `EvidenceSeal.php:54-57`; `.env.example:80` |
| S-10 | Medium | Trusted timestamps are off unless `ENGAGE_TSA_URL` is set; when on, the token's imprint, nonce and signature are not validated, and a failed stamp is never retried, though verify still says "timestamped" when a token exists (**Owner**: TSA choice) | `Rfc3161Client.php:53-70`; `VerifyController.php:67` |
| S-11 | Medium | Anyone holding an invitation link can decline on the invitee's behalf, without the code, permanently deactivating them and emailing everyone a reason of their choosing | `JoinController.php:97-108`; probe reproduced |
| S-12 | Medium | A meeting attendee who was removed, denied or is still waiting keeps receiving the room's broadcast chat and roster | `MeetingController.php:35-46`; `MeetingService.php:246-249`; probe reproduced |
| S-13 | Medium | A guest with no account, invited on the host's side, can be given Admin in the engagement (invite admins, revoke, cancel, send for signing). Several of their actions then fail with 500 | `EngagementController.php:190,303`; `EngagementService.php:99,134`; probe reproduced |
| S-14 | Medium | CSP `script-src` allows `'unsafe-inline'` and `'unsafe-eval'` (other fleet hosts use nonces) | live header |
| S-15 | Low | A guest's session window is per participant, not per browser session: re-verifying in one browser revives an expired session in another | `EngagementAccess.php:73`; probe reproduced |
| S-16 | Low | `/verify/{reference}` is not throttled and references are sequential, so completion dates and signer counts across all businesses can be listed (no names) | probe reproduced |
| S-17 | Low | Meeting TURN credentials, whose username carries the person's name, are issued on page load before admission; the non-host command check can be sidestepped server-side (the client still ignores it) | `MeetingController.php:118`; `MeetingService.php:271` |
| S-18 | Low | Team chat lets a member add users from other businesses to a conversation (validated only as existing users) | `Livewire/Chat/NewConversation` |
| S-19 | Low | Expiry can race a last signature; the code-attempt check races; the final PDF is not re-hashed when downloaded; there are no append-only triggers for PostgreSQL; a rolled-back signature leaves an orphan image | `SigningService.php:503-507,349-356`; `SigningController.php:305` |
| P-04 | Medium | **POPIA:** there is no deletion, retention or export path for anything except completed agreements. Cancelled, expired and draft engagements, guest names and emails, IP addresses and user agents, messages and documents are kept forever. Purging a team removes rows but never the stored files. Names in the audit chain cannot be erased without breaking the chain; no pseudonymisation approach is documented | no `Prunable`, no delete route; `Team::purge`; `Actor.php:22,27` |
| P-05 | Medium | **POPIA:** the downloadable evidence record carries every signer's email, IP address and user agent and is available to any participant who can sign. Defensible as evidence, but the privacy policy does not say so; the policy also does not describe meeting data, guests or the audit chain's permanence (**Owner** approves wording) | `EnvelopeFinaliser.php:204-209`; `policy.md` |
| P-06 | Low | Guests have no way to sign out on a shared computer | no route |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** | A signed-in person from another business who is invited as a party gets an empty agreement tab, and replying, changing a note's status, reviewing or withdrawing a change, deciding an approval and the signing state all answer 500. The same happens to a member whose current company is a different one. Cause: document lookups keep the signed-in person's company scope. Fails closed: nothing leaks | `HasTeamScope.php:29`; `EngagementAccess.php:144`; `DocumentController.php:287-378`; `SigningController.php:107`; probe reproduced |
| F-02 | **High** | With the essential list empty, production never runs `engage:housekeeping` or `engage:finalise-pending`: no signing reminders, no expiry warnings, overdue signing requests stay "sent" with the contract locked, engagements past their end date never close, and a signed agreement whose first finishing attempt failed never gets its sealed copy, certificate or completion email. `/up/scheduler` stays green because the heartbeat runs, so nothing notices | `config/dot_cron.php:17`; `routes/console.php`; `dot:cron-status` |
| F-03 | Medium | If the completion emails fail after the agreement was sealed, the finished envelope is recorded as failed and the remaining participants are never told | `EnvelopeFinaliser.php:58-63,165-166` (code read) |
| F-04 | Medium | `engage:meetings-clean` is paused too: meetings nobody is in stay "live", and the signalling table grows without limit | `dot:cron-status` |
| F-05 | Low | Expiry warnings are de-duplicated only in the cache; clearing the cache re-sends them | `EngageHousekeeping.php:31` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Medium | Outside parties who follow most email links without a live code session land on a bare 403 page, with no way to ask for a code from there (ties to E-02) | `EngagementController.php:110` |
| U-02 | Low | Guests have no sign-out (P-06) | |
| U-03 | Low | The desk says "You are clear." twice on one screen at 390 px (headline and the "Waiting for you" section) | screenshot `owner-desk-dark-390` |
| U-04 | Low | Meeting times in emails are UTC while the interface promises local time | `MeetingService.php:64` |
| A-01 | Medium | Serious axe rule `aria-prohibited-attr` on `/how-signing-works` and `/verify` (dark mode, 390 and 1440): `aria-label` on a plain `span` wordmark | `qa.e2e.mjs` summary |
| A-02 | Medium | No accessibility or browser check runs in CI. `qa.e2e.mjs` and `negotiate-and-sign.e2e.mjs` exist but are manual | `ci.yml` |
| A-03 | Medium | The guest join and code pages, the signer's page and the meeting room have never been swept by axe; no keyboard walk or screen-reader pass is recorded | sweep page list |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | The mail that should run on a schedule (signing reminders, expiry warnings, expiry notices, finishing retries) is paused (F-02), and it cannot simply be switched back on: the reminder path is what reinstates removed parties (S-03). Fix S-03 first, then add the jobs to the essential list | F-02, S-03 |
| E-02 | **High** | Emails to outside parties (approval requests, proposed changes, mentions, notes) link straight to workspace pages. Without a code session from the last 12 hours they get a 403. The email footer promises a page that asks for a code; that is not what happens | `EngagementService.php:232-233`; `EngagementNotice.php:50` |
| E-03 | Medium | Every new email to an outside party mints a new link and invalidates all earlier ones, so the original invitation and older emails answer 410 | `ParticipantAccess.php:25-36`; `MeetingService.php:84` |
| E-04 | Medium | Queued mail is shown as sent ("Invitation sent to …", "Reminder sent.", the "Invitation sent" state). A failed send reaches only Guardian's failed-job count: the sender is never told and the audit trail records nothing | `EngagementController.php:203`; `SigningController.php:215`; `EngagementState.php:31` |
| E-05 | Medium | No security emails: nothing is sent on password change, two-factor change, email change (the old address is not told) or a new sign-in | `event:list` |
| E-06 | Medium | A failing code email gives the guest a 500 and still starts the 60-second resend lock (same on the SSO claim page) | `ParticipantAccess.php:98-107` |
| E-07 | Medium | Mail defaults are `log` and `hello@example.com`; the deploy checks the database, queue, session and cache drivers but not the mailer or sender | `config/mail.php:17,114`; `deploy.yml:308-319` |
| E-08 | Low | The one-time code is in the email subject (shows on lock screens); chat emails carry the message text; queued notices fail if the engagement is deleted first; the Jetstream team invitation link never expires | `VerificationCodeNotification.php:25` |
| E-09 | Low | In-app tray: opening a notice does not mark it read; notices are never pruned; no per-type preferences; the bell polls every 15 s per tab | `notification-tray.blade.php:24` |
| E-10 | Low | Mail layout forces a light scheme with no dark styles; the greeting is the literal text "Dot.Engage" | `resources/views/vendor/mail` |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | The meeting room polls every 1 s (busy) or 2.5 s (calm); each poll writes about four times to the single SQLite file (attendee touch, stale sweep, database session, database-cache rate limiter). Six attendees is roughly 24 writes and 6 PHP processes a second on a shared host. Not yet measured: EA-5 measures before changing | `room.js:15-18`; `MeetingService.php:218-238`; `AppServiceProvider.php:75` |
| P-02 | Medium | The desk runs one query per pending approval and counts proposed changes per engagement across all of a team's negotiations, with no limit | `DashboardController.php:37-55` |
| P-03 | Medium | Missing indexes on `engagement_participants.email`, `engagement_approvals.participant_id`, `meeting_signals.created_at` | migrations |
| P-07 | Low | Logs are not rotated (`LOG_STACK=single`; scheduled jobs append to their own files) | `.env.example`; `routes/console.php` |

### Code quality, tests and CI
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-01 | Medium | 331 PHPStan level-5 errors, no baseline, informational in CI; the signing code has the most (SigningService 51, SigningController 38) | `phpstan analyse` |
| Q-02 | Medium | The hand-written PDF parser and stamper take user uploads with no malformed-input or size/time-limit tests | `app/Services/Pdf` |
| Q-03 | Low | Dead weight: `spatie/laravel-medialibrary` has no model using it; pre-R-39 contract models kept only for legacy redirects; the older team chat module is live and polls every 5–15 s | `composer.json`; `routes/web.php:51,66-74` |
| Q-04 | Low | The suite needs more than 128 MB; at PHP's default it dies part-way, so a local run looks broken | local run |
| Q-05 | Low | `room.js` is 1,215 lines; `dot-ui` copy is 0.6.1 against canonical 0.6.2 (both copies match their checksums) | |
| C-01 | Medium | Only tests, Pint, the build and the manifest check block. PHPStan and the audits only inform; no browser, accessibility or route-wide authorisation test runs. Tests run only on SQLite | `ci.yml` |
| C-02 | Low | Authorisation lives in `EngagementAccess`/`ParticipantAccess`, not policies; there is no sweep test proving every engagement and meeting route refuses outsiders | tests |

### Infrastructure and operations
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| O-01 | **High** | Same as S-04: `APP_ENV=local` in production (**Owner**: host `.env`, `APP_ENV=production`, `LOG_LEVEL=warning`, then `config:cache`) | live CSP |
| O-02 | **High** | No off-host copy of the database or the signed documents. The nightly encrypted copies sit on the same host, so losing the host loses every engagement, signature and audit chain (**Owner**: off-host target and key) | `backups.yml`; `deploy.yml:174-176` |
| O-03 | Medium | The deploy is not pinned to the tested commit: CI runs on the dispatched ref, the host then resets to whatever `origin/main` is, and the frontend is built from the dispatched ref | `deploy.yml:101-111,255-258` |
| O-04 | Medium | The rollback archive copies the live SQLite file with `tar` before maintenance mode, so the main file and the WAL can be captured inconsistently | `deploy.yml:175,256` |
| O-05 | Medium | No `/.well-known/security.txt` (404) and no `SECURITY.md`, unlike the fleet standard (R-21/R-22) | live 404 |
| O-06 | Medium | The last three deploys ended red on the outside probe of the app folder: the runner got 200 for every path, including files that do not exist, which is the host's bot protection. Re-checked from an ordinary client: 403/404, nothing exposed. A probe that is always red hides a real exposure. Fix: probe a known-missing control path first and report "inconclusive" when it also answers 200 | runs 46033985618, 45991823557, 45991358088; `deploy.yml:542-548` |
| O-07 | Low | The deploy smoke check does not read `/up/scheduler`; `/up` proves only `select 1` | `deploy.yml` |
| O-08 | Low | Production mail settings (mailer, sender) were not verified in this audit; no deploy output records them (ties to E-07) (**Owner**: confirm, or run the fleet's `mail-config.yml` copy as on Dot.Files and Dot.Design) | |

**Counts:** 1 Critical, 10 High (S-01, S-02, S-03, S-04, S-05, F-01, F-02, E-01, E-02, O-02; O-01 repeats S-04 and is not counted twice), 32 Medium, 20 Low.

## 4. Verified strengths (keep these)

- **Audit trail:** SHA-256 hash chain, replayed by `verify()`; database triggers refuse UPDATE and DELETE (probe: a delete was refused); the chain head and its verification are pinned inside the sealed evidence.
- **Document integrity around signing:** the original's hash is checked at send and again before stamping; stamping is incremental, so the original bytes are an exact prefix of the signed PDF; the evidence holds the final, body, certificate and per-signature hashes plus field positions, sealed with Ed25519.
- **Signer authentication:** 64-character random links stored only as SHA-256, expiring, replaced on reissue; a 6-digit code, HMAC-hashed, 10-minute life, 5 attempts per code, 60-second resend gap, route throttles; the session is regenerated on verify and limited to one engagement for 12 hours.
- **Signing transaction:** envelope and signer locked; SQLite `IMMEDIATE` transactions serialise concurrent signers; repeat submissions are idempotent; IP, user agent, consent text hash, identity method, time and email are recorded.
- **Locking:** new versions and revisions are refused once a contract is locked or signed, re-checked under a lock.
- **Finalising:** an atomic claim with a 5-minute lease, dispatched after commit, six tries with backoff; finalising twice is a no-op; failures are audited.
- **Access control:** every engagement handler resolves `EngagementAccess` and checks a capability; nested records (participant, document, comment, change, approval, envelope, signer) are checked against the engagement; outside parties see only shared documents; revoking cuts off a live session immediately; meeting room keys are 32 random characters and access is re-derived on every call; broadcast channels authorise; Livewire components re-authorise; legacy routes keep the company scope.
- **Hygiene:** no personal data in logs; emails never carry document text; document responses are `no-store`, `nosniff`, `noindex`; the verify page shows no names; private storage disks; whitelisted download kinds with database paths.
- **Operations:** manual, confirm-gated, CI-gated deploy; maintenance mode with a stay-down trap; atomic asset swap; crontab under a lock with read-back; `APP_DEBUG` forced off; database-aware `/up`; scheduler and queue heartbeats watched every 15 minutes; no runtime files tracked in git.

## 5. Remediation plan

One PR per phase, each with regression tests for what it fixes, merged on green CI with the owner's go-ahead, and deployed only on the
owner's instruction, one Dot deploy at a time, after InfoDot `backups.yml` mode=run then mode=verify (key confirmed with mode=inventory first).
Migrations are additive. After each phase the full suite runs, and the fix is checked for new problems (the lesson from Dot.Design, where a
fix held a SQLite write lock and broke concurrent saves): anything that adds a lock or a transaction gets a concurrency test on SQLite.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Signed-record integrity** | Account deletion no longer destroys engagements: ownership moves to the team owner and the retention guard covers every engagement the person owns; the foreign key stops cascading (additive migration). Sending re-checks under a lock that the draft is on the current, agreed version. Verify checks the seal against the platform key (with a list of historical keys) and matches files only against sealed values, plus the audit chain head. Field saves and expiry re-check status under a lock. Completion emails move to their own job so a mail failure cannot mark a sealed agreement failed. Seal key versioning, so `ENGAGE_SEAL_SEED` can be introduced without breaking existing seals | D-01, S-01, S-02, S-07, S-08, S-09 (code part), F-03, S-19 (expiry race, re-hash on download) |
| **EA-2 Access control and guests** | Minting a link never clears a revocation; signing and reminder paths skip inactive participants; revoking voids or reassigns their outstanding signatures. Documents resolve without the company scope inside an engagement. Cumulative, atomic code-attempt lockout. Decline needs the code. Removed, denied and waiting attendees get nothing from the room; TURN credentials only after admission; command check on decoded JSON. Guests capped at external roles. Per-session guest window and a guest sign-out. Throttle on verify. Chat members limited to the team. The deploy refuses `APP_ENV=local`; CSP drops `ws:` and moves to nonces where Livewire allows. `composer update` for the advisories. `security.txt` and `SECURITY.md` | S-03, F-01, S-06, S-11, S-12, S-13, S-15, S-16, S-17, S-18, P-06, S-04 (code part), S-14, S-05, O-05 |
| **EA-3 Communication** | Add `engage:housekeeping` and `engage:finalise-pending` to the essential list, with a positive test that they run under essential-only (only after EA-2's S-03 fix). Outside-party emails carry a join link to the right place, and the 403 page offers "send me a code". Unexpired links are reused, not replaced. Copy says "queued", a failed send notifies the sender and is audited. Security emails. Code email failures handled. Deploy warns on `log` mailer or example sender. Code out of the subject; local times; tray mark-read, pruning and preferences; mail dark styles | E-01, F-02, E-02, U-01, E-03, E-04, E-05, E-06, E-07, E-08, E-09, E-10, F-05, U-04 |
| **EA-4 Privacy (POPIA)** | Retention schedule for non-completed engagements and guest data; file clean-up on purge and deletion; data-subject export; a documented pseudonymisation approach for the audit chain; evidence-record contents and meeting data stated in the privacy policy (owner approves the wording before deploy) | P-04, P-05 |
| **EA-5 Performance** | Measure the meeting room on SQLite with 2, 6 and 10 attendees first; then stateless poll (no session write), file or array cache for meeting limiters, throttle attendee touches, stale sweep in clean-up only; fix the desk queries; three indexes; daily log rotation. Re-measure and record | P-01, P-02, P-03, P-07, F-04 (with the owner's cron decision) |
| **EA-6 UX and accessibility** | Fix the axe rule; sweep the guest join, code, signing and meeting screens; keyboard walk of the signing and meeting flows; the desk duplicate; put `qa.e2e.mjs` into CI as a gate. Design work goes through the installed design skills, with the Impeccable check before it is called done | A-01, A-02, A-03, U-03 |
| **EA-7 Quality, CI and operations** | PHPStan baseline, then blocking on new errors, burning down the signing code first; malformed-PDF corpus with size and time limits; route-wide authorisation sweep test; composer audit blocking for high and critical; deploy pinned to the tested SHA and only from `main`; consistent SQLite copy after `artisan down`; smoke check reads `/up/scheduler`; the app-folder probe gets a control path; remove dead code; suite memory limit set in `phpunit.xml` | Q-01..Q-05, C-01, C-02, O-03, O-04, O-06, O-07 |
| **EA-8 Independent re-score and final report** | Three fresh reviewers who have not seen this report's reasoning score the brief's eight areas from the code, the tests and the live site; their findings are fixed; `docs/programme/EA_FINAL_REPORT.md` with the brief's 15 sections | Phase 12 and 13 |

Order follows the brief's priorities: integrity and security first, then broken access and workflows, then communication. EA-3's cron change
depends on EA-2; everything else can merge in sequence without waiting on deploys.

## 6. Owner items (listed, not done)

| Item | Action |
| --- | --- |
| `APP_ENV` (S-04/O-01) | On the host `.env`: `APP_ENV=production`, `LOG_LEVEL=warning`, then `php artisan config:cache`. Check first that nothing on the host depends on `local` |
| Off-host backup (O-02) | Choose an off-host target and give the backups workflow a key for it. Until then every copy lives on the one host |
| Backup key | Run InfoDot `backups.yml` with `mode=inventory` once to confirm the Dot.Engage key before the first EA deploy |
| Cron decision | EA-3 adds the two mail-sending jobs, which the existing order already covers. Decide whether `engage:meetings-clean` (signalling table growth) and `engage:verify-audit` (nightly tamper check) may run too; they send no mail |
| Seal key (S-09) | Do **not** set `ENGAGE_SEAL_SEED` before EA-1 ships key versioning: changing the key today would make every existing seal fail verification. After EA-1, set a dedicated seed and keep it out of the deploy logs |
| Timestamping (S-10) | Decide whether to use an RFC 3161 timestamp authority (`ENGAGE_TSA_URL`) and which one |
| Mail (O-08) | Confirm the host mailer is SMTP with the fleet sender, or approve running `mail-config.yml` as on Dot.Files and Dot.Design, then one live test send |
| Privacy wording (P-05) | Approve the privacy policy changes before EA-4 deploys |
| Branch protection | Confirm `main` requires the "Quality gate" check |
| DMARC | Fleet item: `infodot.co.za` DMARC is `p=none` (recorded on the Dot.Design run) |
