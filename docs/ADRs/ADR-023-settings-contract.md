# ADR-023: Settings contract

**Status:** Approved (Product Owner, 22 December 2026). Settles the settings part of risk R23. `Database\SchemaBuilder` stays open until AIW-401.

## Context
The blueprint fixes the `Settings` interface (`declare`, `get`, `update`) but not the shape of a
schema. Modules may depend only on contracts, so what they declare has to be a contract.

## Decision
- `Schema`, `SettingField` and `SettingType` are contracts, kept small.
- Types: text, integer, boolean, list of texts. Optional allowed values, number range and text length.
  No free-form maps and no secret type. Setting names that mark a secret are refused.
- Values are never converted or trimmed. A change is accepted whole or refused whole.
- One option per module, `aiw_<module>_settings`, through the options API. Values are checked again
  when read; an unusable one is logged and answered with the default. Undeclared stored keys are kept.
- A schema is guarded by `aiw_manage` or `aiw_manage_ai`, checked for the user id passed to `update`.
- `register_setting()` is not used: it would add a second write path that cannot refuse a change as
  a whole and, over REST, is guarded by `manage_options`. Future screens and routes call this service.
- Changes are audited once an `AuditLog` is bound (AIW-501). It is written first; if it fails,
  nothing is saved. Until then changes are not audited. This is accepted only while no user-facing settings write route or screen exists; audit must be available before the first one is added. This is accepted only while no user-facing
  settings write route or screen exists; audit must be available before the first one is added.

## Consequences
- A name guard cannot stop a secret typed into an ordinary text setting. Provider keys stay in
  WordPress Connectors (ADR-009).
- Two simultaneous saves to one module can lose one of them. Accepted for this foundation stage; concurrency control must be reconsidered before a user-facing settings editor is introduced. Accepted for this foundation stage;
  concurrency control must be reconsidered before a user-facing settings editor is introduced.
- Structured data such as price lists needs its own storage or a new type.
