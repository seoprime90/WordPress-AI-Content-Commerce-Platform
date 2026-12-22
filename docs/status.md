# Status

**22 December 2026:** the overall architecture is approved and published for review. ADR-011,
ADR-016, ADR-021 and the provider API part of ADR-019 remain Proposed. Merging into `main` awaits Product Owner approval. No code.

## Roadmap
1. Foundation (done)
2. Core, AI and Skills design (overall architecture approved; documents awaiting merge approval)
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
| No supported way to retrieve a key outside the AI Client | Direct keyed integrations stay unsupported; prove the AI Client provider route early |
| Broken or slow cron on shared hosting | Diagnostics and server cron guidance |
| Podcast audio joining without server processing is unproven | Early test in the Media stage |
| Provider availability varies by country; legal and payment questions for Iran | No hard dependency; take legal advice before selling there |

## Open questions
- Product name and brand.
- Retention periods in ADR-021.
- State names in ADR-011.
- Whether to adopt the OpenAI-compatible adapter (ADR-016).
- How credentialed services outside the AI Client will work. Until proven, keyed OpenAI-compatible
  endpoints, direct keyed media services and keyword data-provider APIs (ADR-019) are unsupported.
- Legal confirmation that anonymised audit and cost records may be kept after erasure.

## Change log
- 2026-12-22: PROD-001 foundation; PROD-002 design draft; corrections after Product Owner review; credential,
  budget, privacy and job permission corrections on the pull request.
