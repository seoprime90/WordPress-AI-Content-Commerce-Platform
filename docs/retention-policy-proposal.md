# Retention policy proposal

**Status: Proposed. Not approved, not active.** No automatic deletion runs until the Product Owner approves
periods (decision D5, ADR-021). Today every period is 0, meaning "keep".

## Proposed periods

| Records | Holds | Proposed | Why this long | Why not longer |
|---|---|---|---|---|
| `ai_requests` (usage and cost) | Ids, model, tokens, cost, user id; no prompt or output | 13 months | Compare a month with the same month a year before; answer billing disputes | User-linked activity |
| `ai_counters` | Budget and rate totals per period | 13 months | Matches usage | Small value after that |
| `jobs` | Status, progress, error, user id | 30 days after finishing | Show and retry recent work | Operational only |
| `diagnostic_log` | Redacted technical messages | 14 days | Debug a reported fault | Error text can carry unexpected data |
| `audit_log` | Who changed what | 12 months | Investigate configuration and spending changes | User-linked |
| `skill_test_runs` | **Sample input and model output**, checks, user id | 30 days, and deletable by hand at once | Compare versions while editing | Content may hold personal data typed by mistake |
| Saved test cases, `skill_versions` | Text written by users | Until deleted | They are the user's work | n/a |
| Troubleshooting capture (not built) | Prompts and outputs | 24 hours, window 1 hour | Only for an active fault | Most sensitive data |
| Warning acknowledgement (user meta) | Version accepted, per user | Until erasure or account deletion | Proof the warning was shown | Tied to the account |
| Credential records (vault) | Encrypted secret, origin | Until deleted or the provider is removed | Needed to work | Removed with the provider |
| Credential metadata | Reference, origin, key id, who and when; never the secret | With the audit log, 12 months | Trace a change | Same as audit |

## Rules that hold whatever the periods

- An open reservation or a blocking or unresolved attempt is never deleted, whatever its age (already
  implemented).
- Erasure requests work independently of these periods (already implemented for existing tables).
- Deleting data is irreversible: turning a period on needs the Product Owner's approval, and later an
  explicit administrator action on each site.

## Considerations

- **Storage.** Assumption, not measured: under 1 KB per usage row. 1,000 requests a day is then under
  400 MB over 13 months. Test runs hold full text and are the table that grows fastest.
- **Privacy.** Shorter is safer. Only test runs, test cases and capture hold content.
- **Debugging.** 14 days of diagnostics assumes faults are reported within two weeks.
- **Legal.** This is not legal advice. Whether anonymised audit and cost records may be kept after erasure
  is open (D9), and accounting rules in the seller's or buyer's country may require longer cost records.

## Decision needed

Approve the periods above, or give others. Recommended: approve as proposed, with D9 confirmed by a
lawyer before any release.
