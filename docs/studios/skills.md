# Skills Studio

A Skill is a Markdown file of writing instructions. It is data, never code.

## Format

```markdown
---
skill: 1                      # format version
id: laptop-descriptions
name: Laptop descriptions
type: product_category        # global | content_category | product_type | product_category | brand
targets: [laptops]            # category or brand slugs, or WooCommerce type ids; empty for global
language: fa                  # fa | en | any
tasks: [product.description]  # task ids, or product.* / content.*
priority: 50                  # 0-100, breaks ties at the same level
---
## Tone {#tone}
Plain and factual.

## Claims {#claims locked}
Never state battery life unless the input data gives it.
```

The header is a restricted YAML subset (keys, strings, numbers, lists), read by our own small
parser so no library is needed. The system, not the file, assigns version numbers.

## Validation
- Errors: missing or unknown type, bad id, unreadable header, duplicate section key, over the size limit.
- Warnings: unknown target or task (including a product type that is not currently registered), unknown header field, text that looks like a key or password.
- A Skill with errors can be saved as a draft but not activated.

Size limits are 32 KiB for one Skill file and 64 KiB for the composed instructions, in UTF-8 bytes.

## Scopes
| Type | Matches | Studio |
|---|---|---|
| `global` | Everything | Content, Product |
| `content_category` | WordPress post categories | Content |
| `product_type` | The WooCommerce product type: built-in (`simple`, `grouped`, `external`, `variable`) or added by another plugin | Product |
| `product_category` | WooCommerce product categories (classification, not type) | Product |
| `brand` | WooCommerce product brand; for content, a brand Skill the user picks | Content, Product |

Registered types are read from WooCommerce, not from a fixed list. A variation uses its parent's
type. "Virtual" and "downloadable" are options, not types. A Skill for a type whose plugin is
inactive is kept but matches nothing.

## Inheritance and precedence
Only Skills that are enabled, active and match the task, target and language take part.
They are applied from weakest to strongest:

| Content Studio | Product Studio |
|---|---|
| 1. Global | 1. Global |
| 2. Content category, shallow to deep | 2. Product type |
| 3. Brand | 3. Product category, shallow to deep |
| 4. Instructions for this request | 4. Brand |
| | 5. Instructions for this request |

- Categories include all parents of every assigned category. A deeper category beats a shallower
  one, even across different branches.
- Ties at the same level and depth are settled in this order: exact language beats `any`, then
  higher `priority`, then the `id` that sorts first alphabetically. The preview shows the conflict.
- Skills in another language are ignored.
- Sections are matched by their `{#key}`, which works in any language. A stronger Skill replaces a
  weaker section with the same key; other sections and unkeyed text are added.
- A `locked` section cannot be replaced by anything stronger, including another locked section or
  request instructions. A model may still ignore it, so it is not a guarantee.

The result is one composed text, the list of Skill versions used, a checksum and warnings.
It has a size limit; exceeding it is an error, not silent cutting.

### Precedence tests

| # | Setup (same section key) | Expected |
|---|---|---|
| P1 | Global, product type | Product type |
| P2 | Product type, parent category | Parent category |
| P3 | Parent category, child category | Child category |
| P4 | Depth-1 category in one branch, top category in another | Depth-1 category |
| P5 | Child category, brand | Brand |
| P6 | Brand, request instructions | Request instructions |
| P7 | Locked global, any stronger Skill or request | Locked global |
| P8 | Two categories, same depth: `fa` priority 10, `any` priority 90, Persian task | `fa` |
| P9 | Two categories, same depth and language, priorities 60 and 40 | 60 |
| P10 | As P9 with equal priority, ids `alpha` and `beta` | `alpha` |
| P11 | Custom product type with a matching Skill | Applied |
| P12 | Variation of a variable product | `variable` Skill applied |
| P13 | Type Skill whose plugin is inactive | Not applied, no error |
| P14 | Category named like a type (for example "simple") | No cross-matching |

## Versions and enable/disable
- Each save of an active Skill creates a new draft version; activating it makes it live. Versions are never edited.
- Rollback activates an older version.
- Generated drafts record the versions used.
- Disabling a Skill affects new requests at once. A queued batch keeps the versions it started with.
- Import and export are `.md` files. Imports arrive as drafts.

## Testing
| Step | Cost | What it shows |
|---|---|---|
| Validate | Free | Errors and warnings |
| Preview | Free | Composed text for a chosen category, product or language |
| Test run | Paid | Output for a saved sample, beside the active version's output |

Test cases can require or forbid phrases, set length bounds and check language and headings.
AI scoring of quality is later work. Test runs go through the AI Gateway and its budgets.

## Test data privacy and retention
| Data | Stored | Kept |
|---|---|---|
| Saved test cases (sample input and checks) | With the Skill, editable | Until the case or Skill is deleted |
| Test runs (input, output, check results) | `skill_test_runs` | 30 days (proposed, ADR-021), or deleted earlier by hand |

- Only users with `aiw_manage_skills` can see or delete them; running a test also needs `aiw_use_ai`.
- The screen warns not to use real customer data and names the provider that will receive the sample.
- Test cases and runs are not included in Skill export, logs or support files.
- Deleting a Skill deletes its cases and runs.
- Custom tables are not covered by WordPress automatically. The plugin registers its own export and
  erase callbacks ([Architecture: Personal data](../architecture.md#personal-data)).
- Those callbacks find records by user account. They cannot find other people's details typed inside
  sample text, which must be deleted by hand.

## Contract with Content and Product Studios

```php
interface SkillResolver {
    public function resolve(SkillContext $context): ResolvedSkills;
    // context: task id, language, content term ids, product type, product category ids, brand id
    // result:  instructions, [skill id => version], checksum, warnings
}
```

## Management API

Routes under `aiw/v1/skills`, all needing `aiw_manage_skills`: list, create, validate, preview (free;
`skill` and `version` preview a draft before activation), one Skill, its versions, save a version,
activate, switch on or off, delete. Import posts the file text as `source`; export reads a version's
`source`.

## Storage
Private post type `aiw_skill` for identity, enabled state, the active version and saved test cases. Type,
targets and the Skill id come from the active version's header; no two Skills may activate the same id. Bodies live in
`skill_versions`, so WordPress HTML filtering cannot alter the Markdown and history cannot be pruned.

## User journeys
1. Write a global Persian Skill, validate, preview, activate.
2. Add a category Skill that overrides tone, and compare previews for parent and child categories.
3. Edit an active Skill, test both versions on one sample, activate, then roll back.
4. Generate a product description and see which Skill versions shaped it.

## Acceptance criteria
- The same context and versions always give the same composed text.
- Precedence tests P1 to P14 pass.
- Expired test runs are removed, and users without the permission cannot read them.
- A file containing PHP, shortcodes or links is treated as plain text: nothing runs or is fetched.
- A user without `aiw_manage_skills` cannot create, activate or import.
- Content and Product Studios work with the Skills module turned off.
- Persian text round-trips through import, save and export unchanged.
