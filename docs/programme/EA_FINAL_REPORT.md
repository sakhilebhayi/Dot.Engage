# Enterprise readiness audit: final report (Dot.Engage)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **5.7 / 10**, Critical D-01 (signed agreements deleted with a member's account) |
| Independent re-score (EA-8, `58abce1`) | **7.2 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers could not break cross-engagement access, reading an unshared document, guest-to-signer escalation, replaying a
signing request, OTP brute force, or tampering with a stored signed file or evidence record. They did reproduce one High in the signing
lifecycle (N-F1) and a cluster of Mediums, and two operational Highs that need the owner.

**Why the target is not reached.**

1. **Backups (N-O1, N-O2, High).** `DOT_CRON_ESSENTIAL_ONLY` pauses the nightly database backup, the POPIA retention purge and
   `engage:verify-audit` (the only tamper detector). The backup covers the SQLite file only, on the same host. Signed PDFs, certificates,
   evidence and signature images are not backed up anywhere, and nothing is copied off-host.
2. **Erasure versus the policy (N-S6).** An erase leaves audit rows (name and email in the actor label, IP, user agent) and signature images in
   place, while the policy says they are removed from closed engagements. Either the policy wording or the retention rule must change; that is a
   legal decision.
3. **Signing-lifecycle gaps** that need a design decision (N-F3 approvals, N-S1 reassign, N-U2 the sign screen).
4. **Seal key and timestamp (N-S4, N-S5).** Unless `ENGAGE_SEAL_SEED` is set, the seal key derives from `APP_KEY`, and there is no external
   timestamp anchor while the TSA is off.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #166 | Baseline 5.7, findings register, plan |
| EA-1 integrity | #167 | Account deletion no longer destroys signed agreements (D-01) and the other integrity findings |
| EA-2 access | #168 | Access control and token handling |
| EA-3 communication | #169 | Notices, links and mail |
| EA-4 privacy | #170 | Privacy and retention |
| EA-5 performance | #171 | Query counts, indexes and limits |
| EA-6 accessibility gate | #172 | 27 pages at 390/768/1440 in light and dark through axe, overflow, console and a keyboard walk, in CI |
| CI faster deploys, smoke fix | #173, #174 | Central sign-in redirect accepted; deploy reuses a green CI run |
| EA-7 quality, CI and operations | #175 | PHPStan 345 to 97 with a baseline that only shrinks, blocking audits, a 40-input malformed-PDF corpus (and a real memory-exhaustion defect fixed: inflate cap 256 to 32 MB), a route-wide authorisation sweep, deploy pinned to the tested commit and only from main, a consistent SQLite snapshot, a control path for the app-folder probe |
| EA-8 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `58abce1`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.4** | Security and operations | Hashed tokens, HMACed codes, atomic attempt counting, Ed25519 evidence seal, audit rows immutable by trigger, hand-written PDF parser survived a fuzz set; deducted for markdown injection, `unsafe-eval`, reassign without a party check, erase vs policy |
| Functional correctness | 15% | **6.5** | Functional | Signing core idempotent and lock-protected; one High reproduced (a fully signed agreement could be marked expired) plus stale state and approval gaps |
| UX/UI quality | 15% | **7.6** | UX and code | Restrained and coherent, no AI-slop styling; heavy mobile header, a sign screen whose primary action points away from signing, native dialogs |
| Accessibility | 10% | **8.0** | UX and code | axe zero serious or critical on 34 page types at 3 widths, light and dark, owner, anonymous and guest; real signature dialog with focus return |
| Email and notifications | 10% | **6.8** | Functional | One queued notice class with retries and idempotent completion mails; an emailed link died after 10 further notices |
| Performance and scalability | 10% | **7.5** | Functional | Query counts flat from 1 to 40 participants; dashboard 30 to 25 queries; meeting polling not cached |
| Code quality and architecture | 10% | **7.4** | UX and code | PHPStan clean at level 5 but 67 baselined entries hide dead-branch conditions; long `sign()` closure; 904 tests pass |
| Infrastructure and operations | 10% | **6.6** | Security and operations | Careful deploy (main only, pinned SHA, snapshot, smoke, probe); backups paused and local only |
| **Weighted total** | 100% | **7.2** | | 5.7 at baseline |

## 4. New findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| N-F1 | High | Everyone signed, finalisation pending, the engagement date passed: housekeeping marked it Expired, and the finaliser later sealed it, leaving the agreement permanently reading Expired | **Fixed**: expiry skips an engagement whose envelope is fully signed. Test added |
| N-F2 | Medium | An invitee verifying or declining never synced the engagement state, so lists and dashboards were stale | **Fixed**: both paths sync the state |
| N-E1 | Medium | An emailed link died after ten further notices to the same person | **Fixed**: the newest fifty links are kept and only expired ones are dropped. Test added |
| N-S3 | Medium | An engagement title typed as markdown became a real link in genuine platform mail, including OTP mail | **Fixed**: user text is escaped in notice and code mail. Test added |
| N-F7 | Low | The discussion tab showed the oldest 500 messages, never the newest | **Fixed**. Test added |
| N-O3 | Medium | A same-day fix deploy overwrote the only pre-deploy snapshot | **Fixed**: each snapshot carries its time. Test updated |
| N-O1, N-O2 | High | Backups paused by the cron order, SQLite file only, same host | **Owner**: decide the cron scope; run the InfoDot `backups.yml` for `engage` and add the signed-document folder and an off-host copy |
| N-S6 | Medium | Erase keeps audit rows and signature images; the policy says otherwise | **Owner (legal)**: change the policy wording or the retention rule |
| N-S4 | Medium | The seal key falls back to `APP_KEY` | **Owner**: set `ENGAGE_SEAL_SEED` (not before key versioning ships, per the earlier note) |
| N-F3 | Medium | Approvals skip approvers who have not joined, so an agreement can be recorded without them | **Owner/design**: should every approve-capable person be required |
| N-S1 | Medium | A manager can reassign a counterparty's signature to a host-side person, with no party check and no notice to the signer | **Owner/design** |
| N-S2 | Medium | CSP `script-src` allows `unsafe-inline` and `unsafe-eval` | Open: needs the inline scripts moved behind nonces |
| N-F4 | Medium | With `engage:meetings-clean` paused, a crashed meeting never ends | **Owner**: cron scope |
| N-F5, N-F6 | Medium | A ready-signer notice marked sent before dispatch; no notification after 12 failed finalise attempts | Open |
| N-U1 to N-U4, N-A1, N-A2 | Medium | Mobile header weight, sign-screen primary action, unlabeled desk bars, 11 native dialogs, 7-second toast as the only sign error | Open: design work through the design skills |
| N-A4 | Medium | CI's axe and keyboard walks cover `/signing` but not the `/sign` screen | Open: add `/sign` to the sweep |
| N-C1 to N-C3 | Medium | 67 baselined PHPStan entries; signature PNGs written inside the DB transaction; queries in views | Open |
| Low items | Low | Seeder not idempotent, invite race, notice token in queue payloads, SHA-pinning of actions, unrotated logs and the rest in the reviewers' reports | Open |

## 5. Regression check

None of the EA-8 changes opens a transaction or adds a write on a hot path. The expiry guard adds one indexed read before the existing
write. The join controller now calls the state machine's `sync()`, which already runs on the other participant paths. The link change replaces a
fixed delete with one that also drops expired rows. The full suite (917 tests), PHPStan against its baseline, Pint and the browser sweep pass.

## 6. What the owner needs to do

1. Decide the cron scope (backup, retention, audit verification, meeting clean-up) and run InfoDot `backups.yml` for `engage`, with the signed-document folder and an off-host copy (N-O1, N-O2).
2. Decide the erasure rule and the policy wording (N-S6).
3. Decide approvals and signature reassignment rules (N-F3, N-S1).
4. Set `ENGAGE_SEAL_SEED` when seal key versioning is ready, and decide on a timestamp authority (N-S4, N-S5).
5. Run a screen-reader pass on the signing screen and a real-device signing test on an iPhone.
6. Confirm the production `.env`: `APP_ENV`, `LOG_LEVEL`, `DOT_CRON_ESSENTIAL_ONLY`, `MAIL_MAILER`.
