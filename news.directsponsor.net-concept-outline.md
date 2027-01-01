# news.directsponsor.net — Initial Concept Outline

**Status:** Conceptual outline for local agent use (e.g. Hermes).  
**Subdomain:** `news.directsponsor.net` (preferred; keeps `.org` for society info).  
**Style:** Distinct from the main sponsorship site (different look, clearly labeled as aggregated news).

## Purpose
Offer a useful, low-personal-bias news aggregation focused on charity/aid realities in exchange for attention that can lead people to discover directsponsor.net projects.

- Main goal: surface documented waste, incentive problems, scandals, and corruption in Big Charity *and* the surrounding political, governmental, academic, and media systems that fund and shape it.
- Secondary: occasional positive/effective individual or grassroots examples, and light contextual links to direct models when relevant.
- Not a heavily editorial personal blog (unlike the old WordPress site). Aggregation + loose rules, with minimal ongoing curation from the operator.

## Core Rules (Loose Guardrails)
- Do **not** promote Big Charity / intermediary models as solutions.
- Prefer primary sources, links, and short factual summaries over strong personal framing.
- Treat stories relatively evenly; do not bury documented problems.
- Screenshots or archived key elements are useful for posterity where practical.
- Fast, light, mostly static output (no heavy dynamic loading or ads).
- Operator’s personal biases stay low; refinements happen mainly via occasional examples and rule updates.

## Categories / Topics (Filterable)
Starting set (multi-tag per item; users or RSS can filter):
- Big Charity / Waste & Incentives / Scandals
- Political & Institutional Context (cross-fertilization with charity)
- Effective Alternatives / Grassroots / Individual Action
- Environment, Land Use, Water, Reforestation, Desertification
- Direct vs Intermediated Models
- Op-Ed / Analysis (light, selected)
- Tools & Tech for Direct Giving (optional)

Filters + per-topic RSS so people can hide what they don’t want.

## Technical Approach
- Prefer **flat/static files** (Markdown → HTML or direct HTML + RSS) over a full CMS for lower resource use.
- AI-driven aggregation pipeline (fetch from sources → summarize + tag according to rules → output static files).
- Sources start thin and grow over time (RSS feeds, specific sites, reports, relevant accounts). Old WordPress articles serve mainly as **style/criteria examples**, not live source lists.
- Subdomain styling deliberately different from the main site.
- Update cadence: periodic (hours or daily), regenerable.

## Exemplar Feedback Loop
Operator can point to articles (links or notes) that best match (or fail) the criteria.
- Agent extracts patterns and updates standing instructions, prompts, or a small examples file.
- Occasional “more like this / less like that” is the main curation mechanism.
- Keeps personal intervention low while still allowing steering.

## Agent Interface (Hermes on Orange Pi)
- Chat-style agent the operator can talk to for refinements, adding sources, running the aggregator, reviewing drafts, or adjusting rules.
- Hermes fits: long-running, memory + skills, tools (files, shell, web, cron), reachable via terminal/desktop/messaging.
- Typical flow: operator gives occasional direction → agent maintains source list, rules, examples, and generates static output.
- Most items publish with minimal review; spot-checks or edge cases as needed.

## Output & Delivery
- Static pages + RSS (overall + per-topic).
- Date archives and topic pages.
- Short summaries + primary source links (+ optional screenshots).
- Clear labeling that this is aggregated/curated information, not the sponsorship platform itself.
- Light cross-links to main site projects only when contextually relevant.

## Next Steps (When Ready)
1. Expand this into a more operational local-agent `.md` (prompt templates, file layout, Hermes skill ideas).
2. Define initial source list and exemplar set.
3. Sketch summarization/tagging prompt with the loose rules.
4. Decide static generator or simple script approach.
5. Set up subdomain and distinct styling.
6. Test pipeline with Hermes (or similar) on the Orange Pi.

## Notes
- Old WordPress content (directsponsor.wordpress.com, archived ~2016) is useful for examples of tone and focus but not as current sources.
- Sources can be added incrementally as they are noticed.
- Purpose is primarily attention via useful aggregation, with project promotion as a secondary, light outcome.

---
*Initial outline solidified from discussion. Refine as needed before implementation.*

https://grok.com/c/ff1a8f35-1d5e-49a2-b0a7-5f816d245e47?rid=48f16036-06fa-4df9-bab2-97ec1ec05b19
