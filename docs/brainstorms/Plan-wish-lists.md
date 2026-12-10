# Plan — lists (wish lists first)

*Draft plan, 10 December 2026, revised the same day after the owner's first answers. **Not approved. Nothing here is a decision yet.** It turns [the brainstorm's](Brainstorm-2026-12-boards-lists-journals.md) §3.2 (wish lists), §3.7 (room projects) and §5.2 (link unfurler) into a buildable plan, checks it against [SPEC](../SPEC.md), and ends with the questions still open. Once approved, the decisions move into a new SPEC section (§27), as Shipshape (§25) and Barometer (§26) did.*

## 0. Where this stands

**Round 1 (10 Dec):** the owner said yes to all 15 recommendations, then widened the brief:

- A list can be **your own**, **for someone in your People** (ideas for them), or **a crew's**.
- Lists can be **private**, **link only** or **public**. A crew list can be public (a club asking for donated kit, say) or private to the crew.
- "Wish list" is just the first use. The same thing should work for decorating supplies for the living room or dream goals for a new house. It's a shareable list where you type items or paste links that fill themselves in.
- If someone in your People has an account and a public list, show it on their person page. The same goes for crewmates.
- Public lists show under you. Link-only lists are separate ones for Secret Santa or a group of friends, where you choose who gets access by who you send the link to.
- **Task lists:** banned so far, but they're likely to be requested. Plan for adding them later, with a way to switch them off. The owner asked whether to build generic lists, with a list setting choosing between tasks and wanted items.

This revision answers that question (§2) and reworks scope, data model and sharing (§1, §4, §5). Answers that are now superseded:

- **Q3** (the "circle" audience) is replaced by private / link only / public.
- **Q4** (crew lists only for the crew) is replaced by crew lists being private or public.
- **Q1** (wording) and **Q15** (flag name) are reworded.

The rest stand. New questions are at the end.

---

## 1. Scope

**v1, behind the `lists` flag:**

- **One list engine** with presets for different uses (§2): wish list, gift ideas for someone, project or room, crew needs.
- **Who owns a list:** you, or a crew (everyone aboard edits, or captains only — the same switch as chore lists). Your own list can also be **for one of your People** ("Ideas for Mum").
- **Who sees it:** private, link only or public (§5).
- An **item** is a title, plus optionally a link, picture, price, quantity, notes and a "really want this" star. It needs a title or a link.
- **Auto-fill** of title, picture and price from links, best effort (§9).
- **Claiming**, with surprise hiding when the list is set up for it (§6).
- **Person pages and crew pages** show the lists you're allowed to see (§5).
- **Received / got it** archive, price totals, and bulk paste with Amazon titles taken from the URL (§7).
- MCP tools (§10) and a dashboard section (§11).

**Later:** the **tasks** list type (§2, behind its own flag and a spec change); a vision-board tile; "Refresh details"; chipping in together on one gift; a past-gifts log; a desktop bookmarklet and iOS Shortcut.

**Never:** rewriting a user's link with an affiliate tag; scraping Amazon list pages; taking money on a list. "Donations" means people claim items to give or bring, not payments.

## 2. Generic lists, typed — and where tasks fit

**Recommendation: yes, build one generic list engine, and give every list a fixed type.**

- **v1 ships one type: `items`**, meaning things you want, need or are collecting. That covers wish lists, decorating supplies, house dream goals and crew donations. The differences between those are **settings and presets**, not separate types:

  | Preset | Owner | Visibility | Claiming | Hide claims from |
  |---|---|---|---|---|
  | Wish list | you | public or link | on | you |
  | Gift ideas for… | you, for a person | private (or link, for siblings) | on | — |
  | Project / room ("Living room", "New house") | you or crew | private | off | — |
  | Crew needs / donations | crew | public | on | — |

  A preset just fills in the settings, and you can change any of them afterwards.
- **`tasks` comes later as a second type**, not as a setting on an items list. The two behave differently:
  - Task items get *done*. Items get *claimed* or *received*.
  - Task lists would never have prices, link previews or surprise hiding.

  Keeping the type fixed when a list is made means neither type's rules leak into the other. A list's type can't change once it has items.
- **"Able to turn them off":** three switches stacked on top of each other:
  1. A per-instance config (`OFFING_TASK_LISTS=false`, for self-hosters who want the original no-tasks Offing).
  2. Its own Pennant flag, `task-lists`, starting at Admins like everything else.
  3. A per-user "Show task lists" setting. When that's off, the "Tasks" option never appears in your "New list" menu.
- **This changes a hard rule.** CLAUDE.md and SPEC §1 call tasks a *permanent* non-goal ("calendar apps die of task creep"). Building generic lists now doesn't break that rule. *Adding* the tasks type does, so it needs its own spec decision later, when it's actually requested. This plan proposes softening the wording now from "permanent non-goal" to "not built; a possible future list type behind its own switch". That gets edited in the spec PR, not slipped in through the code.
- Suggested guard rails for tasks when the time comes, to limit the creep:
  - No due times, priorities, subtasks or projects, which is the same line Shipshape drew.
  - Recurring things still belong in Shipshape.
  - Task lists stay out of calendar feeds.

**Proposed §1 wording** (replaces round-1 Q1):

> **Lists** hold *items* — things someone wants, needs or is collecting, usually with a link and a price. Items are wanted, claimed, received or removed, never *done*. Task lists (things to do) are not built; if ever added, they're a separate list type behind their own switch, off for anyone who turns them off, and they never gain due times, priorities or subtasks. Shipshape stays the place for recurring chores.

## 3. How this relates to what's already planned

- **Gift claiming (§23 backlog):** this delivers it. Claims sit on list items, including "Ideas for Mum" lists shared by link with siblings, which is exactly the backlog's "I've got Sue's present".
- **`gift_links` (§23 stretch):** dropped, as agreed in round 1 (Q10). "Ideas for <person>" lists replace it, and an item can simply be a link to their own Amazon list.
- **Linked People:** when one of your People is linked to an account (§6, by consent only), their person page shows their public lists (§5).
- **Room projects (brainstorm §3.7):** a project or room list is just a list. A board embeds it later as a tile that points at the list (§11). No `project` or `room` table, and nothing to do with `places` or `addresses`.
- **Shipshape:** stays separate. Chores are recurring and have their own engine and log.

## 4. Data model

PHP reserves the word `list`, so there can't be a `List` class. Models are `ItemList` and `ListItem`; tables are `lists`, `list_items` and `list_claims`.

```
lists           id, owner(morph: user|crew), type(items; tasks later), name(60), emoji(null),
                for_person_id(null),                   ← user-owned only: "Ideas for Mum"
                visibility(private|link|public),
                editors(crew|captains),                ← §7 switch, as chore_lists
                claiming(bool), wisher_user_id(null),  ← whose surprise it is (null = nobody's)
                spoilers_revealed_at(null),
                link_token_hash(null), link_created_at(null), link_last_used_at(null),
                                                       ← one live link per list, hashed, ≥128-bit
                position, created_by_user_id, timestamps, deleted_at
list_link_saves list_id, user_id, saved_at             ← signed-in openers keep it in "Shared with me"
list_items      id, list_id, title(150), url(2048, null), notes(null),
                image_path(null), price_minor(null), currency(3, null), price_seen_at(null),
                site_name(null), quantity(default 1), starred(bool), position,
                status(wanted|received), received_at(null),
                fetch_status(none|pending|ok|blocked|failed), fetched_at(null),
                created_by_user_id, timestamps, deleted_at
list_claims     id, list_item_id, quantity(default 1),
                claimer_user_id(null), claimer_name(60, null), release_token_hash(null),
                note(null), bought_at(null), released_at(null), created_at
```

Notes:

- **Owner morph, as chore lists.** Extract `ChoreList`'s ownership logic into an `OwnedByUserOrCrew` trait so Shipshape and lists share one code path (brainstorm §5.4). Shipshape's tests stay untouched.
- **Who `wisher_user_id` is:**
  - Your own wish list: you.
  - A crew list "Sam's birthday": Sam, so the rest of the crew sees the claims.
  - Ideas lists, room lists and crew-needs lists: nobody, so everyone who can see the list sees claims.
- **Claims are only ever read through `ListItem::claimsVisibleTo(?User)`**, which is the one place that applies the surprise rules (§6). A test fails if anything else reads `list_claims` directly.
- **The link token is on the list row**, not in its own table, because there's only ever one live link. Regenerating it invalidates the old link and clears `list_link_saves`, so everyone the link was given to loses access at once.
- **A future `tasks` type** adds `done_at` and `done_by_user_id` to `list_items` in its own migration. Nothing in v1 assumes it.
- Prices, locally stored images, soft deletes and quantities work as in the round-1 plan.

## 5. Who sees what

There are two separate questions, the same split as SPEC §7.

**Who owns and edits:** you (just you), or a crew (everyone aboard, or captains only).

**Who else sees it** is the list's `visibility`:

| | Personal list | Crew list | Ideas for a person |
|---|---|---|---|
| **Private** | just you | just the crew | just you (default) |
| **Link only** | anyone you send the link to; not listed anywhere | anyone with the link | allowed: siblings coordinating Mum's present |
| **Public** | listed under you for **everyone connected to you**, and the link opens for anyone | listed on the crew for members, and the link opens for anyone (donations) | **not allowed**: it's about someone who didn't agree to it |

- **"Connected to you"**, for personal public lists, means three groups:
  1. Accounts that have you linked in their People (a link only happens by consent, §6).
  2. Your crewmates, in any crew.
  3. People you share your calendar with.

  They see your public lists **on your entry on their person page and on the crew page**. That's what the owner described: "if someone in your People has an account and a public list, show it there", and "the same for crewmates".
- **No Offing-wide directory, ever.** "Public" doesn't mean a guessable `/charlie` page or anything search engines index. A public URL like that would let anyone check who's on Offing, which §7 rules out. Every public or link-only list opens at an unguessable `/l/{token}` with `noindex` set. The only difference between public and link-only is whether the list is *listed* for your connections.
- **Link only covers Secret Santa and friends groups.** You choose who gets access by who you send the link to. A signed-in person who opens it can "save" it, after which it shows under your name on their person page for them. To cut everyone off, regenerate the link. There's no per-person allow list (§7, "no per-item share lists"). If you want access tied to named accounts, make the list a crew's: a "Secret Santa 2026" crew.
- **Claiming is responding, not editing** (§7). Anyone who can see a list with claiming on can claim. Without an account, they claim by name (round-1 Q11).
- **Passengers:** can't claim, and can't see lists for now.
- **AI connections:** the "Allow in AI connections" setting applies. Ideas lists only ever go to the owner's own connections.
- **Changes are audited:** moving a list to a crew (as chore lists do), changing visibility, and creating, regenerating or revoking a link.

## 6. Keeping the surprise

How other apps do it: Elfster hides claims from the list owner, and other viewers see an item as taken but not who took it. Anyone with an Elfster list link can mark items bought without an account. Giftster is reported (by a competitor's blog, unverified) to keep reservations hidden from the owner inside private family groups. Neither documents what happens when an owner edits or deletes a claimed item, so the rules below are ours:

- **The wisher's view never changes because of claims.** No counts, no badges, no reordering, no "claimed" status, and no error messages like "can't delete — someone's claimed this". Any of those leaks the surprise. Every list's `updated_at` ignores claim writes.
- **Wisher edits a claimed item** (new colour, new link): claimers see "Changed since you claimed it", with a before/after view of the title, link and price.
- **Wisher deletes a claimed item:** for claimers it moves to "Removed from the list — you'd claimed it" on their *My claims* page, so they can stop or return a purchase. The wisher sees the normal delete and undo.
- **Wisher marks "Got it":** claimers see "They've got this now". It might be their own gift arriving, and that's fine.
- **My claims page:** everything you've claimed across lists, with "bought" ticks (a claimer's own note, not a task) and release.
- **"Show me spoilers":** the wisher can reveal claims on a list ("after my birthday"). It's typed-confirm, permanent for that list, and audited. Claimers are told the list's spoilers were revealed.
- **Email nudges:** none to the wisher, ever. Claimers get an email (via the outbox) only when an item they claimed changes or is removed.

## 7. Amazon import: recommend **no-go**, bulk paste instead

- **No API.** Amazon's official wish-list access went with its Product Advertising API changes (around 2010, with what was left reported gone by 2018). Today's tools and commercial endpoints all scrape public list pages.
- **Terms:** Amazon's Conditions of Use prohibit "any use of data mining, robots, or similar data gathering and extraction tools". Fetching a list page and pulling every item out of it is exactly that.
- **It wouldn't work anyway:** Amazon runs AWS WAF Bot Control and widely serves datacenter IPs (which a 20i host is) a 503 or CAPTCHA, with Open Graph tags missing even on a 200. Discourse's link previews broke on Amazon for this reason.
- **What we do instead:**
  1. **Bulk paste:** paste up to 50 links, one per line, and each becomes an item.
  2. **Amazon titles without fetching:** Amazon product URLs usually carry the product name as a slug (`/Some-Product-Name/dp/B0…`), so the title can come from the URL itself, with no request to Amazon. Amazon items are link + title, with picture and price added by hand if wanted.
  3. **Your Amazon list as one item:** "My Amazon list" can simply be a link item.
- Not checked: one forum post claims Amazon has removed some list-sharing features. Bulk paste doesn't depend on that either way.
- **Phone sharing:** the "Share → Offing" sheet (Web Share Target) isn't supported for PWAs on iOS Safari, and the household is all iPhone (§14). So v1 is copy-and-paste. An iOS Shortcut ("Add to Offing wish list", which opens a prefilled URL) is a cheap later option.

## 8. Price tracking: recommend **not doing it**

- It means refetching every item on a schedule. That's automated, periodic collection: on robots.txt and retailers' terms it's much weaker ground than one fetch when a user pastes a link. Amazon, the shop people most want it for, blocks us anyway.
- Cost isn't the problem: 1,000 items × 1 fetch a week over the minute-by-minute scheduler is small. Politeness, legality and blocked shops are.
- v1 shows the price **with its date**. Later, a manual "Refresh details" button (one user-initiated fetch, rate-limited) covers most of the need.
- If tracking is ever wanted: weekly, non-Amazon only, robots.txt honoured, one request per host per few seconds, and only for items someone starred "tell me if it drops".

## 9. The link unfurler

This is brainstorm §5.2: shared groundwork that boards reuse later.

### Metadata, in order of preference

1. **schema.org `Product` / `Offer` JSON-LD** (`<script type="application/ld+json">`, including `@graph` and arrays; `offers.price` + `priceCurrency`, or `AggregateOffer.lowPrice`). This is the best source for price, because shops add it for Google merchant listings.
2. **Open Graph:** `og:title`, `og:image`, `og:site_name`, and price from `product:price:amount`/`:currency` or `og:price:*`.
3. **Twitter cards,** then **microdata** `itemprop="price"`.
4. `<title>` as a last resort.

oEmbed is skipped: it's for media embeds, not shops. Parsing uses PHP's built-in `DOMDocument` plus `json_decode`, so there's no new dependency.

### How UK shops will behave

This table is a prediction, not a measurement. PR 1 includes `artisan offing:unfurl-probe <url>` to measure it **from the 20i host**, because results depend on the IP doing the fetching.

| Shop | Expected | Why |
|---|---|---|
| Amazon UK | ❌ blocked: link + slug title | WAF Bot Control; OG often absent |
| IKEA | ✅ probably | OG + JSON-LD Product |
| John Lewis | 🟡 data present, bot wall possible | JSON-LD likely; heavy bot protection |
| Argos | 🟡 | bot protection likely |
| Etsy | 🟡 | OG + JSON-LD; CAPTCHAs reported for bots |
| Not On The High Street | ✅/🟡 | OG likely |
| Small shops (Shopify etc.) | ✅ | Shopify emits OG + `og:price:*` |

The UX copes with failure: if details can't be fetched, the item quietly stays a link. There's no error, just "add a picture" and "add a price".

### Security (SSRF), about 150 lines of our own over Laravel's HTTP client

- **Scheme and port:** `http`/`https` only, ports 80 and 443 only. URLs with userinfo (`user@host`) are refused. IDN hosts are converted to punycode before checking.
- **Resolve, then check every address** (A and AAAA). Refuse private, reserved, loopback, link-local and CGNAT addresses, including `169.254.169.254` metadata, `100.64/10`, `0/8`, `::1`, `fc00::/7`, `fe80::/10`, IPv4-mapped `::ffff:` addresses, NAT64 `64:ff9b::/96`, and multicast. Odd encodings (`0x7f.1`, `2130706433`) are dealt with by validating the *resolved* IP, never the string.
- **Pin the connection to the checked IP** with cURL `CURLOPT_RESOLVE` (through `Http::withOptions`). The address we checked is then the address we connect to, which blocks DNS rebinding. Gap: if an outbound HTTP proxy is ever configured, the proxy does the resolving and pinning stops working. The code refuses to run when a proxy env var is set, unless an instance owner explicitly allows it.
- **Redirects:** followed by hand, at most 3, with every hop checked and pinned again.
- **Limits:** connect timeout 3 s, total 6 s. The body is streamed and abandoned after 1.5 MB (JSON-LD can sit below the `<head>`). Only `text/html` and `application/xhtml+xml` are accepted.
- **Images:**
  - Same pipeline, with these differences: `image/jpeg|png|webp|gif` only, at most 5 MB, and **SVG refused**.
  - Every image is decoded and **re-encoded with GD** at a 600 px maximum. That strips EXIF and makes image/HTML polyglot files impossible.
  - Images are stored privately and served from our own origin.
- **Rate limits:** 30 unfurls per user per hour; at most one request to the same shop every 2 seconds across the instance.
- **Honest User-Agent:** `OffingBot/1.0 (+https://<host>/bot)` with a short page explaining it. There's no browser disguise: being honest about who's fetching is part of the "one fetch when a user pastes a link, like a chat app's link preview" defence.
- **Untrusted text:**
  - Fetched titles and site names are trimmed, stripped of control characters and capped in length.
  - They're always rendered as text.
  - They're labelled as coming from the page when handed to an AI connection (prompt-injection hygiene).
- **Audit:** `unfurl.blocked` records the host and reason, never the full URL, because URLs can hold private tokens.

### Synchronous or queued

The brief suggested queuing every fetch, but the scheduler drains the queue once a minute, so a preview could take up to 60 s to appear. Recommendation:

- Fetch the **page synchronously** when a link is pasted. Debounce it, put it behind one throttled endpoint, and cap it at 6 s. The user sees the title and price straight away.
- **Queue the image download and bulk paste** for the scheduler, with the item showing `fetch_status=pending` until they land.

On 20i this ties up a PHP process for up to 6 s per paste, which is fine at household scale. (Question 6.)

### Package or our own code

- `securized/laravel-ssrf`, `craftcms/url-validator`, `nette/http`'s validator and others do the IP checks and pinning.
- Recommendation: **our own code.** The logic is small and well understood, a package would still need our redirect, size and content-type handling around it, and CLAUDE.md says to keep the dependency list short.
- Fallback if review finds gaps: `craftcms/url-validator`, which is small and pins every redirect hop.

## 10. MCP tools (§12)

The aim is few, broad tools, all annotated with `title` and `readOnlyHint`/`destructiveHint`, all gated on the flag plus the grant level.

| Tool | Level | Notes |
|---|---|---|
| `get_briefing` (extended) | read | Your lists (names, ids, item counts) and lists shown to you, by person. No claims, no items. |
| `find` (extended) | read | `list_id` or a person returns the items. Claims follow the same `claimsVisibleTo` rule, so your own connection never sees claims on your own list. "Ideas for Sue" lists go only to the owner's connections. Fetched page text is labelled as untrusted. |
| `save_list_item` | write-new (add) / edit (change, remove, got it) | "Add this to my birthday list." Takes a URL and/or title; uses the same unfurler, so Claude can't fetch anything the app couldn't. `destructiveHint`. |
| `claim_list_item` | write-new | Claim or release on a list shown to you. Refused on lists you're the wisher of. `destructiveHint` (it changes what other people see). |

Server instructions add: an items list holds things to get, not things to do, so don't add tasks to it, and never tell a user what's been claimed on their own list. MCP prompts get "Gift ideas for someone's birthday", which combines the briefing's birthdays with their lists.

## 11. Dashboard and board hooks

- **Dashboard section "Gifts in the offing"**, shown when the flag is on, and later a widget (brainstorm §3.8):
  - Upcoming birthdays of people whose lists you can see ("Sue · 12 days · 3 items not yet claimed").
  - Your claims not yet marked bought.
  - Your starred items.
  - It never counts claims on your own lists.
- **Board tile:** boards will have `board_tiles(kind=list, ref_id)`, so a board points at a list and the list knows nothing about boards. A list can be on several boards, and deleting a board leaves the list alone. Nothing is built for this now beyond keeping list pages embeddable as a component.

## 12. Privacy, GDPR and audit

- **Third-party data:** "Ideas for Sue" lists and link claimers' names are data about people who may never have signed up (§22). Ideas lists are private by default, can go out by link only when the owner chooses (siblings coordinating a present), are never public, and never reach other people's AI connections. Claimer names are kept minimal (name only, no email) and are deleted with the list.
- **Account deletion:** your lists and their stored images are deleted. Your claims on other people's lists are kept but anonymised to "Someone", so the item doesn't suddenly look free and get bought twice.
- **Data export** includes your lists and items, and your claims; never claims on your own lists unless spoilers are revealed.
- **Viewer privacy:** images are served from our own origin, so shops never see who's viewing. No referrer goes out when an item link is opened.
- **Audit (`AuditLog::record`)** for everything about sharing:
  - `list.created`, `.deleted`, `.restored`
  - `.moved` (owner change), `.editors_changed`, `.audience_changed`
  - `.spoilers_revealed`
  - `list_link.created`, `.revoked`, `.claim` (with IP)
  - `list_claim.created`, `.released`
  - `unfurl.blocked`

  Item edits aren't audited, on the same reasoning as chore ticks: content, not sharing. The audit log is admin-only, so claim entries don't leak to the wisher.

## 13. Build order (PR-sized, each dark behind the flag)

Flag: **`lists`** (`App\Features\Lists`, `Rollout::Admins`), listed in `Features`. The unfurler has no flag of its own: nothing calls it until lists do. The tasks type, if it's ever approved, gets its own `task-lists` flag plus the instance and user switches (§2).

0. **Spec PR:** new SPEC §27, the §1 wording (§2 above, softening "permanent non-goal", with the matching CLAUDE.md hard-rule edit), §6 tables, §23 updates (gift claiming → §27; `gift_links` superseded; shared generic lists → "items" type approved). Docs only.
1. **Unfurler groundwork:** `App\Support\Links\SafeFetcher` (with a `Resolver` interface for tests), `PageMetadata` parser, `ImageStore` (GD re-encode, private disk, same-origin route), `offing:unfurl-probe`. Run the probe on staging and fill in the §9 table.
2. **`OwnedByUserOrCrew` trait** extracted from `ChoreList`, with no behaviour change; Shipshape tests untouched and green.
3. **Lists core (private, personal):** `type=items`, presets, lists and items CRUD, add-by-link with a live preview, Received, totals, soft delete and undo, bulk paste with Amazon slug titles.
4. **Crew lists and claims:** crew-owned lists, editors switch, `claiming`, `wisher_user_id`, `claimsVisibleTo`, My claims, change/removal notices, spoilers reveal.
5. **Link only and public:** the `/l/{token}` page, name claims plus undo, regenerate/revoke, saves into "Shared with me", rate limits, `noindex`. Public lists listed for connections on person pages (linked People) and crew pages.
6. **Ideas for a person** (`for_person_id`; private or link only, never public) on the person page; dashboard section.
7. **MCP:** briefing/find extensions, `save_list_item`, `claim_list_item`, instructions and prompt.
8. **Guide page** (`docs/guide/`), then promote the flag to Beta.

Later: board tile (with boards), "Refresh details", desktop bookmarklet and iOS Shortcut, past-gifts log.

## 14. Test plan

- **SSRF table tests** through a fake `Resolver`:
  - Loopback in every encoding, `[::1]`, `[::ffff:127.0.0.1]`, `169.254.169.254`, `localhost.`.
  - Private ranges, CGNAT, NAT64.
  - `file://`, `gopher://`, ports 22/6379, userinfo.
  - A public host that resolves to a private IP (rebinding).
  - A redirect to a private IP, and more than 3 redirects.
  - Wrong content type, oversized and slow bodies (fixture server), and a proxy env var present.
- **Parser tests** on small synthetic fixtures covering JSON-LD (`@graph`, arrays, AggregateOffer), OG and `product:price`, microdata, missing everything, and hostile titles (control characters, huge strings, HTML).
- **Image tests:** EXIF stripped, SVG refused, polyglot re-encoded, oversized refused.
- **Spoiler-leak suite:** for the wisher, render every page, Inertia prop set, MCP tool result, email and dashboard response, and assert that no claimer name, claim count or claim status appears anywhere in the payload (a helper scans the whole response). Includes the edge cases from §6: delete, got-it and edit of a claimed item; error messages; `updated_at`.
- **Permissions matrix:**
  - Owner, crew under each editors setting, captain, each kind of connection (linked person, crewmate, calendar share), an unconnected user, a link viewer before and after regeneration, and a passenger.
  - Each visibility (private, link, public) on personal, crew and ideas lists, with public refused on ideas lists.
  - Actions: view, edit, claim, release, reveal spoilers.
  - A private "Ideas for Sue" list is invisible to everyone else, including the owner's partner and AI connections on shares.
- **Account deletion:** lists and images gone; claims anonymised.
- **Real flow (CLAUDE.md):** boot the app, add an item by pasting a real link (allowed host in the probe), share it with a second user, claim it, and confirm in Playwright that the wisher's page is unchanged. Open the share link logged out and claim by name.

## 15. Risks

- **Task creep through the items type:** "can I put 'buy milk' on it?" Mitigation: the type is fixed when the list is made, items have no checkbox or dates, and tasks wait for their own decision behind three off switches (§2).
- **Public lists leaking more than intended:** connections now include every crewmate, so the D&D group sees your public birthday list. Mitigation: the visibility picker spells out who that is ("Your crews and the people you've connected with"), and link only stays a clear option.
- **Spoiler leaks through side channels:** counts, ordering, timestamps, error messages, emails, AI output. Mitigation: a single read path plus the leak suite.
- **Auto-fill feels broken:** Amazon is the shop people use most and it will mostly fail. Set the expectation in copy ("Amazon doesn't share details with us. Add a picture if you like.").
- **SSRF:** our biggest new attack surface. Mitigation: the design in §9, tests, and a security review on PR 1.
- **Disk quota:** stored images (§22 backups). At 600 px WebP, about 50 KB each, 1,000 items is about 50 MB. Watch it; per-user caps can come with uploads.
- **20i process limits** with synchronous fetches: capped at 6 s and throttled; fall back to queue-only if staging shows pressure.
- **Prompt injection** from page titles into AI connections: capped, sanitised and labelled.
- **Legal:** one user-initiated fetch per pasted link, honest User-Agent and no list scraping is the defensible line; price tracking would weaken it (§8).

---

## Questions for the owner

**Round 1 (answered 10 Dec): yes to all.** Q3 and Q4 are superseded by §5, and Q1 and Q15 are reworded (Q1 → round-2 Q2, Q15 → round-2 Q10). The rest stand: link optional (Q2), sync fetch (Q6), no Amazon import (Q7), no price tracking (Q8), our own SSRF guard (Q9), drop `gift_links` (Q10), name-only link claims (Q11), manual spoiler reveal (Q12), no affiliate links (Q13), start the groundwork early (Q14).

**Round 2.** Reply with something like "yes to all except 4". Each question has my recommended answer.

1. **Generic engine:** build one list engine where every list has a fixed **type**. v1 ships only `items` (wish lists, room and project lists, house dream goals, crew donations), with presets filling in the settings. *Recommended: yes.*
2. **Tasks:** don't build them now. In the spec PR, soften "permanent non-goal" to "not built; a possible future list type behind its own switch". If it's ever built: a separate `tasks` type, no due times, priorities or subtasks, and recurring things stay in Shipshape. *Recommended: yes.*
3. **Turning tasks off:** three switches — an instance setting (self-hosters can remove tasks entirely), its own `task-lists` flag, and a per-user "Show task lists" setting. *Recommended: yes.*
4. **Visibility:** each list is private, link only or public. Public means "listed for everyone connected to you, and the link opens for anyone". It's never a guessable `/name` page or search-indexed, so nobody can use it to check who's on Offing. *Recommended: yes.*
5. **Who counts as connected:** accounts that have you linked in their People, your crewmates (in every crew), and people you share your calendar with. They see your public lists on your entry on their person page and on crew pages. *Recommended: yes.*
6. **Link-only access:** you choose who by who you send the link to. Signed-in openers can save it, and regenerating the link cuts everyone off. No per-person allow lists; for named access, make a crew ("Secret Santa 2026"). *Recommended: yes.*
7. **Ideas for a person:** private by default, link only allowed (siblings coordinating a present), **never public**. *Recommended: yes.*
8. **Crew lists:** private to the crew, link only, or public. "Donations" means people claim items to give or bring; no money is ever taken through a list. *Recommended: yes.*
9. **Changing type:** a list's type is fixed once it has items, so a wish list can't quietly become a to-do list. *Recommended: yes.*
10. **Names:** the UI calls them "Lists" (a wish list is a preset); code uses `ItemList`/`ListItem`, because PHP reserves `list`; tables are `lists`/`list_items`/`list_claims`; the flag is `lists`. Or do you want a nautical name for the section? A "manifest" is a ship's cargo list, but it clashes with the PWA/Vite `manifest` in code. *Recommended: plain "Lists".*

---

## Sources

- Amazon wish-list API history: [SitePoint](https://www.sitepoint.com/community/t/amazon-api-user-wish-list-items/31070), [splitbrain.org (2010)](https://www.splitbrain.org/blog/2010-10/28-amazons_api_pisses_me_off_again), [SearchApi wishlist endpoint](https://www.searchapi.io/docs/amazon-wishlist-api), [Tom's Guide forum (unverified sharing change)](https://forums.tomsguide.com/threads/amazon-is-killing-one-of-its-most-underrated-features-%E2%80%94-this-sucks.514852)
- Amazon Conditions of Use clause: [ConductAtlas summary](https://conductatlas.com/platform/amazon/amazon-conditions-of-use/provision/CA-P-018441/prohibition-on-data-mining-and-scraping-tools/)
- Amazon blocking previews: [Discourse: Amazon onebox broken](https://meta.discourse.org/t/amazon-onebox-broken/199373?tl=en), [Discourse: Amazon links failing](https://meta.discourse.org/t/amazon-links-are-failing-to-onebox/181942?tl=en), [HackerNoon 2026](https://hackernoon.com/i-tried-every-way-to-scrape-amazon-in-2026-here-is-what-actually-works)
- Structured data: [Google merchant listing (Product, Offer)](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing), [schema.org/price](https://schema.org/price)
- SSRF packages: [securized/laravel-ssrf](https://packagist.org/packages/securized/laravel-ssrf), [craftcms/url-validator](https://root.packagist.org/packages/craftcms/url-validator), [Nette SSRF protection](https://doc.nette.org/en/http/ssrf)
- Claim hiding: [Elfster help: marking bought](https://help.elfster.com/knowledge/how-do-i-mark-an-item-as-purchased-on-someones-wish-list), [GiftList on Giftster (competitor blog)](https://giftlist.com/blog/elfster-alternatives)
- Affiliate labelling: [ASA affiliate marketing](https://www.asa.org.uk/advice-online/affiliate-marketing.html), [Amazon Associates UK disclosure](https://affiliate-program.amazon.co.uk/help/node/topic/GHQNZAU6669EZS98), [ASA ruling A25-1322117](https://www.asa.org.uk/rulings/guangzhoushi-yingyi-maoyi-youxiangongsi-a25-1322117-guangzhoushi-yingyi-maoyi-youxiangongsi.html)
