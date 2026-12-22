# Status

**22 December 2026:** the architecture is approved and published for review. Merging into
`main` awaits Product Owner approval. No code.

## Roadmap
1. Foundation (done)
2. Core, AI and Skills design (architecture approved; documents awaiting merge approval)
3. Core skeleton and one real AI request end to end (needs implementation approval)
4. AI Control Center and Skills Studio
5. Content and Keyword Studios
6. Product Studio
7. Media and Publishing Studios
8. Analytics Studio, hardening and release

Studios 5 to 8 are specified just before they are built. No dates yet.

## Risks
| Risk | Response |
|---|---|
| Eight studios is a large V1 | Hold each to its minimum |
| Core AI Client is young and may not expose enough usage or error detail | Prove it in stage 3 before building on it |
| Cost figures can drift from provider invoices | Label as estimates; keep prices updatable |
| Keys stored in the database are readable by other plugins | Recommend server-level keys |
| Broken or slow cron on shared hosting | Diagnostics and server cron guidance |
| Podcast audio joining without server processing is unproven | Early test in the Media stage |
| Provider availability varies by country; legal and payment questions for Iran | No hard dependency; take legal advice before selling there |

## Open questions
- Product name and brand.
- Retention periods in ADR-021.
- State names in ADR-011.

## Change log
- 2026-12-22: PROD-001 foundation; PROD-002 design draft; corrections after Product Owner review.
