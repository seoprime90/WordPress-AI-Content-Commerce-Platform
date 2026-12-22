# Product foundation

## Charter
One installable WordPress plugin that takes a site owner from research to writing, selling,
publishing and measuring, with AI help and human approval. The product is independent; its
name and brand are not yet chosen.

## Commercial model
Initially the plugin is sold directly, licensed GPL-2.0-or-later. A managed AI service may come later.

## Users (assumed)
Content teams, WooCommerce store owners and agencies working in Persian, English or both.

## Principles
- Installs and runs on ordinary WordPress hosting. No required external backend, Docker,
  PostgreSQL, Redis or Python.
- Provider-independent AI. Users bring their own keys; a managed AI service may come later.
- Consequential operations need human approval and are recorded.
- AI cost is visible. AI output is never treated as verified fact.
- Persian and English from the start; other languages can be added.
- Iran is a potential market. No feature depends on a restricted provider or payment service.

## In V1
- All eight studios, each with working features, delivered in stages.
- Single-site WordPress. WooCommerce as a first-class integration, required only for product features.
- Persian basics: Jalali calendar display and Persian/Arabic letter normalization.
- Keyword data from CSV files. AI never invents search volumes. Direct APIs of the user's own data-provider
  accounts are proposed and unsupported until a credential route is proven ([ADR-019](decisions.md)).

## Outside V1
- Hosted managed-AI billing service.
- Running or training AI models on the user's server.
- Server-side audio or video processing.
- Timeline-style media editor.
- Publishing or price/stock changes without approval.
- Social network posting.
- Our own translation management system (we work alongside WPML, Polylang and similar).
- A general workflow engine.
- Multisite network features.
