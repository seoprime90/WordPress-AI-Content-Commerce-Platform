# Feature inventory and shared requirements

## Studios

| Studio | V1 minimum | Later | Needs |
|---|---|---|---|
| Content | Research brief with sources, outline, draft, rewrite, SEO checks, save as WordPress draft | Content refresh, internal linking at scale | AI Gateway; Skills optional |
| Keyword | Import keywords (CSV, or the user's own data-provider account), group by intent, content plan, send to Content | Rank tracking, competitor gaps | CSV; provider APIs need a proven credential route |
| Product | Generate product text; bulk import with mapping, duplicate detection, matching, dry run, approval, history, recovery | Scheduled supplier feeds | WooCommerce, background jobs; Skills optional |
| Media | Image generation, text-to-speech, simple podcast from a script, short video, save to Media Library | Multi-voice podcasts, templates | External media services through a supported provider |
| Publishing | Editorial calendar, statuses, review and approval, scheduled publishing | Social and newsletter distribution | WordPress scheduling |
| Skills | Markdown Skills with scopes, inheritance, versions, test runs | Sharing packs, scored comparisons | Core only |
| AI Control Center | Providers, model list, task policies, fallback, limits, usage log | Managed AI, automatic evaluation | Core AI Gateway |
| Analytics | Usage and cost, output volume, approval and edit rates, quality checks | Search Console and traffic insights | Events from all studios |

Each studio gets user journeys, acceptance criteria and tests in `docs/studios/` when specified.

## Shared requirements
- **F1** A studio with a missing requirement (for example WooCommerce) is shown as unavailable with the reason. It never breaks the site.
- **F2** Any studio except AI Control Center can be turned off without affecting the others. Turning it off keeps its data.
- **F3** Every action checks a permission. Publishing and product changes also need the matching WordPress permission.
- **F4** Changes to published content or product data are previewed and approved before they are applied.
- **F5** All AI use goes through the AI Gateway.
- **F6** Long work runs in the background and shows progress, failure and retry.
- **F7** Every screen works in English and Persian, left-to-right and right-to-left.
- **F8** The product match threshold (95%) is provisional. Conflicting identifiers always block an automatic update. Price, stock and SKU need an explicit update policy.
